<?php

/**
 * Tests for VerifiedCredentialMinter: mint, verify by resolving back, and revoke.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-21-brp-connection-monitor-from-pipelinq/specs/source-credential-custody/spec.md#requirement-a-connection-handed-over-by-another-app-keeps-its-secrets-in-keepiq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\InlineSecretMigrationExecutor;
use OCA\Integriq\Service\Security\VerifiedCredentialMinter;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Service\Credential\CredentialMint;
use OCA\OpenRegister\Service\Credential\CredentialMintOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

/**
 * Minting an organisation-scoped credential, verifying it, and cleaning up after a failed verify.
 */
#[CoversClass(VerifiedCredentialMinter::class)]
class VerifiedCredentialMinterTest extends TestCase {

	/**
	 * The mint fields used throughout.
	 *
	 * @var array<string, string>
	 */
	private const MINT = [
		'label' => 'BRP client secret',
		'provider' => 'generic-oauth2',
		'owner' => 'admin',
		'organisation' => 'org-1',
		'part' => 'clientSecret',
		'secret' => 's3cret',
	];

	/**
	 * Object service mock.
	 *
	 * @var OrObjectService&MockObject
	 */
	private OrObjectService&MockObject $objectService;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Set up the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(originalClassName: OrObjectService::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);

	}//end setUp()

	/**
	 * A minter whose container yields the given broker, or throws when it is a Throwable.
	 *
	 * @param mixed $broker The container entry.
	 *
	 * @return VerifiedCredentialMinter
	 */
	private function minter(mixed $broker): VerifiedCredentialMinter {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$get = $container->method('get')->with(InlineSecretMigrationExecutor::BROKER_CLASS);
		if ($broker instanceof \Throwable) {
			$get->willThrowException($broker);
		} else {
			$get->willReturn($broker);
		}

		return new VerifiedCredentialMinter(objectService: $this->objectService, container: $container, logger: $this->logger);

	}//end minter()

	/**
	 * An entity with the given uuid.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(string $uuid): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);

		return $entity;

	}//end entity()

	/**
	 * A positional broker: mint answers $minted, resolveInjectable answers $resolved (or throws it).
	 *
	 * @param mixed $minted   What mint returns, or a Throwable to throw.
	 * @param mixed $resolved What resolveInjectable returns, or a Throwable to throw.
	 *
	 * @return object
	 */
	private static function positionalBroker(mixed $minted, mixed $resolved): object {
		return new class ($minted, $resolved) {

			/**
			 * The mint arguments received.
			 *
			 * @var array<int, mixed>
			 */
			public array $mintArgs = [];

			/**
			 * The resolve arguments received.
			 *
			 * @var array<int, mixed>
			 */
			public array $resolveArgs = [];

			/**
			 * Constructor.
			 *
			 * @param mixed $minted   What mint returns.
			 * @param mixed $resolved What resolveInjectable returns.
			 */
			public function __construct(private readonly mixed $minted, private readonly mixed $resolved) {

			}//end __construct()

			/**
			 * Positional mint.
			 *
			 * @param mixed ...$args The arguments.
			 *
			 * @return mixed
			 */
			public function mint(mixed ...$args): mixed {
				$this->mintArgs = $args;
				if ($this->minted instanceof \Throwable) {
					throw $this->minted;
				}

				return $this->minted;

			}//end mint()

			/**
			 * Resolve a credential back.
			 *
			 * @param mixed ...$args The arguments.
			 *
			 * @return mixed
			 */
			public function resolveInjectable(mixed ...$args): mixed {
				$this->resolveArgs = $args;
				if ($this->resolved instanceof \Throwable) {
					throw $this->resolved;
				}

				return $this->resolved;

			}//end resolveInjectable()
		};

	}//end positionalBroker()

	/**
	 * Expect exactly one warning with the given step (and an errorClass when given).
	 *
	 * @param string      $step       The step.
	 * @param string|null $errorClass The expected error class, or null for none.
	 *
	 * @return void
	 */
	private function expectWarning(string $step, ?string $errorClass=null): void {
		$expected = ['step' => $step, 'part' => 'clientSecret'];
		if ($errorClass !== null) {
			$expected['errorClass'] = $errorClass;
		}

		$this->logger->expects(self::once())
			->method('warning')
			->with('[integriq] connection handover: part not taken', $expected);

	}//end expectWarning()

	/**
	 * Expect the credential to be removed from the broker register.
	 *
	 * @param string $uuid The credential id.
	 *
	 * @return void
	 */
	private function expectRevoke(string $uuid): void {
		$this->objectService->expects(self::once())
			->method('deleteObject')
			->with(
				self::callback(
					callback: static fn (ObjectDeletion $d): bool => $d->uuid === $uuid
						&& $d->target->register === 'credential-broker'
						&& $d->target->schema === 'brokeredcredential'
				),
				false,
				false
			)
			->willReturn(true);

	}//end expectRevoke()

	/**
	 * A positional mint that resolves back to the same secret yields the credential id.
	 *
	 * @return void
	 */
	public function testAPositionalMintThatVerifiesYieldsTheId(): void {
		$broker = self::positionalBroker(minted: self::entity(uuid: 'cred-1'), resolved: 's3cret');
		$this->logger->expects(self::never())->method('warning');
		$this->objectService->expects(self::never())->method('deleteObject');

		self::assertSame(expected: 'cred-1', actual: $this->minter(broker: $broker)->mint(self::MINT));
		self::assertSame(
			expected: ['BRP client secret', 'generic-oauth2', 'admin', ['openconnector'], 's3cret', 'organisation', 'org-1'],
			actual: $broker->mintArgs
		);
		self::assertSame(expected: ['cred-1', 'openconnector', null, 'org-1'], actual: $broker->resolveArgs);

	}//end testAPositionalMintThatVerifiesYieldsTheId()

	/**
	 * A value-API broker gets value objects, and a verified mint yields the id.
	 *
	 * @return void
	 */
	public function testAValueApiMintThatVerifiesYieldsTheId(): void {
		$broker = new class (self::entity(uuid: 'cred-2')) {

			/**
			 * The mint arguments received.
			 *
			 * @var array<int, mixed>
			 */
			public array $args = [];

			/**
			 * Constructor.
			 *
			 * @param ObjectEntity $minted What the mint returns.
			 */
			public function __construct(private readonly ObjectEntity $minted) {

			}//end __construct()

			/**
			 * Value-object mint.
			 *
			 * @param CredentialMint        $mint    The credential.
			 * @param CredentialMintOptions $options The options.
			 *
			 * @return ObjectEntity
			 */
			public function mintCredential(CredentialMint $mint, CredentialMintOptions $options): ObjectEntity {
				$this->args = [$mint, $options];
				return $this->minted;

			}//end mintCredential()

			/**
			 * Resolve a credential back.
			 *
			 * @param mixed ...$args The arguments.
			 *
			 * @return string
			 */
			public function resolveInjectable(mixed ...$args): string {
				return 's3cret';

			}//end resolveInjectable()
		};

		self::assertSame(expected: 'cred-2', actual: $this->minter(broker: $broker)->mint(self::MINT));
		[$mint, $options] = $broker->args;
		self::assertSame(expected: ['BRP client secret', 'generic-oauth2', 'admin'], actual: [$mint->name, $mint->provider, $mint->owner]);
		self::assertSame(expected: ['openconnector'], actual: $options->allowedApps);
		self::assertSame(expected: 's3cret', actual: $options->secret());
		self::assertSame(expected: 'organisation', actual: $options->scope);
		self::assertSame(expected: 'org-1', actual: $options->organisation);

	}//end testAValueApiMintThatVerifiesYieldsTheId()

	/**
	 * Without an organisation nothing is minted.
	 *
	 * @return void
	 */
	public function testNoOrganisationMintsNothing(): void {
		$broker = self::positionalBroker(minted: self::entity(uuid: 'cred-1'), resolved: 's3cret');
		$this->expectWarning(step: 'no-organisation-or-broker');

		self::assertNull(actual: $this->minter(broker: $broker)->mint(['organisation' => ''] + self::MINT));
		self::assertSame(expected: [], actual: $broker->mintArgs);

	}//end testNoOrganisationMintsNothing()

	/**
	 * A broker the container cannot give mints nothing.
	 *
	 * @return void
	 */
	public function testAMissingBrokerMintsNothing(): void {
		$this->expectWarning(step: 'no-organisation-or-broker');

		self::assertNull(actual: $this->minter(broker: new RuntimeException('not installed'))->mint(self::MINT));

	}//end testAMissingBrokerMintsNothing()

	/**
	 * A container entry that cannot mint and verify is no broker.
	 *
	 * @return void
	 */
	public function testABrokerThatCannotMintAndVerifyMintsNothing(): void {
		$this->expectWarning(step: 'no-organisation-or-broker');

		self::assertNull(actual: $this->minter(broker: new stdClass())->mint(self::MINT));

	}//end testABrokerThatCannotMintAndVerifyMintsNothing()

	/**
	 * A mint that throws is logged by class only, and yields null.
	 *
	 * @return void
	 */
	public function testAThrowingMintYieldsNull(): void {
		$broker = self::positionalBroker(minted: new RuntimeException('s3cret leaked'), resolved: 's3cret');
		$this->expectWarning(step: 'mint', errorClass: RuntimeException::class);
		$this->objectService->expects(self::never())->method('deleteObject');

		self::assertNull(actual: $this->minter(broker: $broker)->mint(self::MINT));
		self::assertSame(expected: [], actual: $broker->resolveArgs);

	}//end testAThrowingMintYieldsNull()

	/**
	 * A mint that returns no entity yields null and verifies nothing.
	 *
	 * @return void
	 */
	public function testAMintWithoutAnEntityYieldsNull(): void {
		$broker = self::positionalBroker(minted: null, resolved: 's3cret');
		$this->expectWarning(step: 'mint-no-uuid');

		self::assertNull(actual: $this->minter(broker: $broker)->mint(self::MINT));
		self::assertSame(expected: [], actual: $broker->resolveArgs);

	}//end testAMintWithoutAnEntityYieldsNull()

	/**
	 * A verify that throws removes the minted credential.
	 *
	 * @return void
	 */
	public function testAThrowingVerifyRevokesTheCredential(): void {
		$broker = self::positionalBroker(minted: self::entity(uuid: 'cred-3'), resolved: new RuntimeException('nope'));
		$this->expectWarning(step: 'verify', errorClass: RuntimeException::class);
		$this->expectRevoke(uuid: 'cred-3');

		self::assertNull(actual: $this->minter(broker: $broker)->mint(self::MINT));

	}//end testAThrowingVerifyRevokesTheCredential()

	/**
	 * A verify that resolves another value removes the minted credential.
	 *
	 * @return void
	 */
	public function testAMismatchedVerifyRevokesTheCredential(): void {
		$broker = self::positionalBroker(minted: self::entity(uuid: 'cred-4'), resolved: 'other');
		$this->expectWarning(step: 'verify-mismatch');
		$this->expectRevoke(uuid: 'cred-4');

		self::assertNull(actual: $this->minter(broker: $broker)->mint(self::MINT));

	}//end testAMismatchedVerifyRevokesTheCredential()

	/**
	 * A verify that resolves a non-string counts as a mismatch.
	 *
	 * @return void
	 */
	public function testANonStringVerifyIsAMismatch(): void {
		$broker = self::positionalBroker(minted: self::entity(uuid: 'cred-5'), resolved: ['s3cret']);
		$this->expectWarning(step: 'verify-mismatch');
		$this->expectRevoke(uuid: 'cred-5');

		self::assertNull(actual: $this->minter(broker: $broker)->mint(self::MINT));

	}//end testANonStringVerifyIsAMismatch()

	/**
	 * A revoke that fails is logged by class only and does not throw.
	 *
	 * @return void
	 */
	public function testAFailingRevokeIsLoggedNotThrown(): void {
		$this->objectService->expects(self::once())
			->method('deleteObject')
			->willThrowException(new RuntimeException('db down'));
		$this->expectWarning(step: 'revoke', errorClass: RuntimeException::class);

		$this->minter(broker: new stdClass())->revoke(credentialId: 'cred-6', part: 'clientSecret');

	}//end testAFailingRevokeIsLoggedNotThrown()
}//end class

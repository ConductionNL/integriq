<?php

/**
 * Tests for BrokerMintCall: which mint it calls, with what, and what it returns.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\BrokerMintCall;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Credential\CredentialMint;
use OCA\OpenRegister\Service\Credential\CredentialMintOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * One organisation-scoped mint, in the value-object and the positional call shape.
 */
#[CoversClass(BrokerMintCall::class)]
class BrokerMintCallTest extends TestCase {

	/**
	 * The mint fields used throughout.
	 *
	 * @var array<string, string>
	 */
	private const MINT = [
		'label' => 'BRP client secret',
		'provider' => 'generic-oauth2',
		'owner' => 'admin',
		'secret' => 's3cret',
		'organisation' => 'org-1',
	];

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
	 * A value-API broker receives the credential and its options as value objects.
	 *
	 * @return void
	 */
	public function testAValueApiBrokerIsCalledWithValueObjects(): void {
		$broker = new class (self::entity(uuid: 'cred-1')) {

			/**
			 * The arguments received.
			 *
			 * @var array<int, mixed>
			 */
			public array $args = [];

			/**
			 * Constructor.
			 *
			 * @param mixed $answer What the mint returns.
			 */
			public function __construct(private readonly mixed $answer) {

			}//end __construct()

			/**
			 * Value-object mint.
			 *
			 * @param CredentialMint        $mint    The credential.
			 * @param CredentialMintOptions $options The options.
			 *
			 * @return mixed
			 */
			public function mintCredential(CredentialMint $mint, CredentialMintOptions $options): mixed {
				$this->args = [$mint, $options];
				return $this->answer;

			}//end mintCredential()
		};

		$call = new BrokerMintCall();

		self::assertTrue(condition: $call->isValueApi(broker: $broker));
		self::assertTrue(condition: $call->canMint(broker: $broker));
		self::assertSame(expected: 'cred-1', actual: $call->mint(broker: $broker, mint: self::MINT));

		[$mint, $options] = $broker->args;
		self::assertSame(expected: ['BRP client secret', 'generic-oauth2', 'admin'], actual: [$mint->name, $mint->provider, $mint->owner]);
		self::assertSame(expected: ['openconnector'], actual: $options->allowedApps);
		self::assertSame(expected: 's3cret', actual: $options->secret());
		self::assertSame(expected: 'organisation', actual: $options->scope);
		self::assertSame(expected: 'org-1', actual: $options->organisation);

	}//end testAValueApiBrokerIsCalledWithValueObjects()

	/**
	 * A positional broker receives the fields in its own argument order.
	 *
	 * @return void
	 */
	public function testAPositionalBrokerIsCalledPositionally(): void {
		$broker = new class (self::entity(uuid: 'cred-2')) {

			/**
			 * The arguments received.
			 *
			 * @var array<int, mixed>
			 */
			public array $args = [];

			/**
			 * Constructor.
			 *
			 * @param mixed $answer What the mint returns.
			 */
			public function __construct(private readonly mixed $answer) {

			}//end __construct()

			/**
			 * Positional mint.
			 *
			 * @param mixed ...$args The arguments.
			 *
			 * @return mixed
			 */
			public function mint(mixed ...$args): mixed {
				$this->args = $args;
				return $this->answer;

			}//end mint()
		};

		$call = new BrokerMintCall();

		self::assertFalse(condition: $call->isValueApi(broker: $broker));
		self::assertTrue(condition: $call->canMint(broker: $broker));
		self::assertSame(expected: 'cred-2', actual: $call->mint(broker: $broker, mint: self::MINT));
		self::assertSame(
			expected: ['BRP client secret', 'generic-oauth2', 'admin', ['openconnector'], 's3cret', 'organisation', 'org-1'],
			actual: $broker->args
		);

	}//end testAPositionalBrokerIsCalledPositionally()

	/**
	 * A mint that returns no entity yields an empty id, on either call shape.
	 *
	 * @return void
	 */
	public function testAMintWithoutAnEntityYieldsAnEmptyId(): void {
		$value = new class {

			/**
			 * Value-object mint returning nothing useful.
			 *
			 * @param CredentialMint        $mint    The credential.
			 * @param CredentialMintOptions $options The options.
			 *
			 * @return mixed
			 */
			public function mintCredential(CredentialMint $mint, CredentialMintOptions $options): mixed {
				return ['uuid' => 'not-an-entity'];

			}//end mintCredential()
		};
		$positional = new class {

			/**
			 * Positional mint returning nothing.
			 *
			 * @param mixed ...$args The arguments.
			 *
			 * @return mixed
			 */
			public function mint(mixed ...$args): mixed {
				return null;

			}//end mint()
		};

		self::assertSame(expected: '', actual: (new BrokerMintCall())->mint(broker: $value, mint: self::MINT));
		self::assertSame(expected: '', actual: (new BrokerMintCall())->mint(broker: $positional, mint: self::MINT));

	}//end testAMintWithoutAnEntityYieldsAnEmptyId()

	/**
	 * An object without any mint cannot mint.
	 *
	 * @return void
	 */
	public function testAnObjectWithoutAMintCannotMint(): void {
		$call = new BrokerMintCall();

		self::assertFalse(condition: $call->canMint(broker: new stdClass()));
		self::assertFalse(condition: $call->isValueApi(broker: new stdClass()));

	}//end testAnObjectWithoutAMintCannotMint()
}//end class

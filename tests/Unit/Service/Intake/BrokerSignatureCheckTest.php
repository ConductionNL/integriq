<?php

/**
 * Unit tests for BrokerSignatureCheck.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Intake;

use OCA\Integriq\Service\CredentialOwner;
use OCA\Integriq\Service\Intake\BrokerSignatureCheck;
use OCA\OpenRegister\Kernel\Contracts\Integrations\HmacCheck;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The broker is asked only without a session and with the contract, as the credential's owner.
 *
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-background-jobs-and-the-webhook-use-the-app-credential-without-a-session-req-gha-008
 */
#[CoversClass(\OCA\Integriq\Service\Intake\BrokerSignatureCheck::class)]
final class BrokerSignatureCheckTest extends TestCase {

	/**
	 * The broker checks the broker receives, as [credentialId, actingUser, selector].
	 *
	 * @var list<array{0: string, 1: string, 2: string}>
	 */
	private array $asked = [];

	/**
	 * Without a session and with the contract, the broker is asked as the owner and its answer counts.
	 *
	 * @return void
	 */
	public function testTheBrokerDecidesAsTheCredentialsOwner(): void {
		$check = new BrokerSignatureCheck(
			container: $this->container(user: null, verdict: true, owner: $this->owner(owner: 'owner-1'))
		);

		$this->assertNull(actual: $check->unavailableReason());
		$this->assertTrue(condition: $check->matches(credentialId: 'cred-1', delivery: self::delivery()));
		$this->assertSame(expected: ['cred-1', 'owner-1', 'jsonMember:webhookSecret'], actual: $this->asked[0]);
	}//end testTheBrokerDecidesAsTheCredentialsOwner()

	/**
	 * A signature the broker rejects for every selector is refused.
	 *
	 * @return void
	 */
	public function testARejectedSignatureIsRefusedAfterEverySelector(): void {
		$check = new BrokerSignatureCheck(
			container: $this->container(user: null, verdict: false, owner: $this->owner(owner: 'owner-1'))
		);

		$this->assertFalse(condition: $check->matches(credentialId: 'cred-1', delivery: self::delivery()));
		$this->assertCount(expectedCount: 2, haystack: $this->asked);
	}//end testARejectedSignatureIsRefusedAfterEverySelector()

	/**
	 * A session, or no container at all, never asks the broker.
	 *
	 * @return void
	 */
	public function testASessionNeverAsksTheBroker(): void {
		$signedIn = new BrokerSignatureCheck(
			container: $this->container(user: $this->createMock(originalClassName: IUser::class), verdict: true, owner: $this->owner(owner: 'owner-1'))
		);
		$this->assertSame(expected: BrokerSignatureCheck::SESSION, actual: $signedIn->unavailableReason());
		$this->assertFalse(condition: $signedIn->matches(credentialId: 'cred-1', delivery: self::delivery()));

		$none = new BrokerSignatureCheck(container: null);
		$this->assertSame(expected: BrokerSignatureCheck::SESSION, actual: $none->unavailableReason());
		$this->assertFalse(condition: $none->matches(credentialId: 'cred-1', delivery: self::delivery()));

		$this->assertSame(expected: [], actual: $this->asked);
	}//end testASessionNeverAsksTheBroker()

	/**
	 * Without the contract, or without an owner, the delivery is refused without asking.
	 *
	 * @return void
	 */
	public function testNoContractOrNoOwnerRefuses(): void {
		$noContract = new BrokerSignatureCheck(
			container: $this->container(user: null, verdict: true, owner: $this->owner(owner: 'owner-1')),
			hmacContract: 'OCA\\OpenRegister\\Kernel\\Contracts\\Integrations\\NoSuchContract'
		);
		$this->assertSame(expected: BrokerSignatureCheck::NO_API, actual: $noContract->unavailableReason());
		$this->assertFalse(condition: $noContract->matches(credentialId: 'cred-1', delivery: self::delivery()));

		$noOwner = new BrokerSignatureCheck(container: $this->container(user: null, verdict: true, owner: $this->owner(owner: null)));
		$this->assertFalse(condition: $noOwner->matches(credentialId: 'cred-1', delivery: self::delivery()));

		$this->assertSame(expected: [], actual: $this->asked);
	}//end testNoContractOrNoOwnerRefuses()

	/**
	 * Record one broker check.
	 *
	 * @param HmacCheck $check The check.
	 *
	 * @return void
	 */
	public function record(HmacCheck $check): void {
		$this->asked[] = [$check->credentialId, $check->actingUserId, $check->signature->scheme->secretSelector];
	}//end record()

	/**
	 * A signed GitHub delivery.
	 *
	 * @return array{scheme: string, body: string, headers: array<string, string>}
	 */
	private static function delivery(): array {
		return ['scheme' => 'github', 'body' => '{"a":1}', 'headers' => ['X-Hub-Signature-256' => 'sha256=abc']];
	}//end delivery()

	/**
	 * A credential owner that answers the given owner.
	 *
	 * @param string|null $owner The owner, or null for none.
	 *
	 * @return CredentialOwner
	 */
	private function owner(?string $owner): CredentialOwner {
		$credentialOwner = $this->createMock(originalClassName: CredentialOwner::class);
		$credentialOwner->method('ownerOf')->willReturn($owner);

		return $credentialOwner;
	}//end owner()

	/**
	 * A container with a session (or none) and a broker that answers the given verdict.
	 *
	 * @param IUser|null $user    The signed-in user, or null for none.
	 * @param bool       $verdict What the broker answers.
	 * @param CredentialOwner|null $owner The credential-owner reader the container serves.
	 *
	 * @return ContainerInterface
	 */
	private function container(?IUser $user, bool $verdict, ?CredentialOwner $owner=null): ContainerInterface {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$test   = $this;
		$broker = new class($test, $verdict) {
			/**
			 * @param BrokerSignatureCheckTest $test    Records the checks.
			 * @param bool                     $verdict What to answer.
			 */
			public function __construct(private readonly BrokerSignatureCheckTest $test, private readonly bool $verdict) {
			}

			/**
			 * @param HmacCheck $check The check.
			 *
			 * @return bool
			 */
			public function verifyHmac(HmacCheck $check): bool {
				$this->test->record(check: $check);

				return $this->verdict;
			}
		};
		$map = [IUserSession::class => $session, BrokerSignatureCheck::HMAC_CONTRACT => $broker, CredentialOwner::class => $owner];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => $map[$id] ?? throw new RuntimeException('no '.$id));

		return $container;
	}//end container()
}//end class

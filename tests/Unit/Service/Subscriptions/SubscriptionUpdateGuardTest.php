<?php

/**
 * Unit tests for SubscriptionUpdateGuard: who may change a stored subscription, and when a broker move needs a credential.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Subscriptions
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Subscriptions;

use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\Subscriptions\SubscriptionUpdateGuard;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

/**
 * The guard's two refusals and the cases it lets through.
 */
class SubscriptionUpdateGuardTest extends TestCase {

	/**
	 * Build a guard whose action check answers $canOthers.
	 *
	 * @param bool $canOthers Whether the user holds the run-as-others action.
	 *
	 * @return SubscriptionUpdateGuard The guard.
	 */
	private function guard(bool $canOthers=false): SubscriptionUpdateGuard {
		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->method('can')->willReturnCallback(
			static fn ($user, string $action): bool => ($action === SubscriptionUpdateGuard::OTHERS_ACTION && $canOthers)
		);
		return new SubscriptionUpdateGuard(actionAuth: $auth);

	}//end guard()

	/**
	 * A user with the given uid.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser The user.
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;

	}//end user()

	/**
	 * A stored subscription.
	 *
	 * @param string|null         $owner  Its owner.
	 * @param array<string,mixed> $object Its data.
	 *
	 * @return ObjectEntity The stored object.
	 */
	private function stored(?string $owner, array $object=[]): ObjectEntity {
		$entity = new ObjectEntity();
		if ($owner !== null) {
			$entity->setOwner($owner);
		}

		$entity->setObject($object);
		return $entity;

	}//end stored()

	/**
	 * A broker block with a destination and an optional password.
	 *
	 * @param string      $host     The broker host.
	 * @param string|null $password The password, null for none.
	 *
	 * @return array<string,mixed> The subscription data.
	 */
	private static function broker(string $host, ?string $password=null): array {
		$broker = ['host' => $host];
		if ($password !== null) {
			$broker['password'] = $password;
		}

		return ['protocolSettings' => ['broker' => $broker]];

	}//end broker()

	public function testOwnerMayUpdateOwnSubscription(): void {
		$this->assertNull($this->guard()->refusal($this->user('alice'), $this->stored('alice'), []));

	}//end testOwnerMayUpdateOwnSubscription()

	public function testUnownedSubscriptionIsNotForeign(): void {
		$this->assertNull($this->guard()->refusal($this->user('alice'), $this->stored(null), []));

	}//end testUnownedSubscriptionIsNotForeign()

	public function testSomeoneElsesSubscriptionIsRefusedWithoutTheAction(): void {
		$this->assertSame(
			SubscriptionUpdateGuard::FOREIGN,
			$this->guard(canOthers: false)->refusal($this->user('bob'), $this->stored('alice'), [])
		);

	}//end testSomeoneElsesSubscriptionIsRefusedWithoutTheAction()

	public function testSomeoneElsesSubscriptionIsAllowedWithTheAction(): void {
		$this->assertNull($this->guard(canOthers: true)->refusal($this->user('bob'), $this->stored('alice'), []));

	}//end testSomeoneElsesSubscriptionIsAllowedWithTheAction()

	public function testMovingBrokerAwayFromItsCredentialNeedsANewOne(): void {
		$stored = $this->stored('alice', self::broker('old.example', 'secret'));
		$this->assertSame(
			SubscriptionUpdateGuard::CREDENTIAL_NEEDED,
			$this->guard()->refusal($this->user('alice'), $stored, self::broker('evil.example'))
		);

	}//end testMovingBrokerAwayFromItsCredentialNeedsANewOne()

	public function testMovingBrokerWithANewCredentialIsAllowed(): void {
		$stored = $this->stored('alice', self::broker('old.example', 'secret'));
		$this->assertNull($this->guard()->refusal($this->user('alice'), $stored, self::broker('new.example', 'new-secret')));

	}//end testMovingBrokerWithANewCredentialIsAllowed()

	public function testACredentialRefCountsAsACredential(): void {
		$stored = $this->stored('alice', ['protocolSettings' => ['broker' => ['url' => 'a', 'credentialRef' => ['id' => 'k1']]]]);
		$this->assertSame(
			SubscriptionUpdateGuard::CREDENTIAL_NEEDED,
			$this->guard()->refusal($this->user('alice'), $stored, ['protocolSettings' => ['broker' => ['url' => 'b']]])
		);

	}//end testACredentialRefCountsAsACredential()

	public function testABlankPasswordIsNoCredential(): void {
		$stored = $this->stored('alice', self::broker('old.example', 'secret'));
		$this->assertSame(
			SubscriptionUpdateGuard::CREDENTIAL_NEEDED,
			$this->guard()->refusal($this->user('alice'), $stored, self::broker('new.example', '   '))
		);

	}//end testABlankPasswordIsNoCredential()

	public function testKeepingTheDestinationNeedsNoCredential(): void {
		$stored = $this->stored('alice', self::broker('same.example', 'secret'));
		$this->assertNull($this->guard()->refusal($this->user('alice'), $stored, self::broker('same.example')));

	}//end testKeepingTheDestinationNeedsNoCredential()

	public function testAStoredBrokerWithoutCredentialMayMoveFreely(): void {
		$stored = $this->stored('alice', self::broker('old.example'));
		$this->assertNull($this->guard()->refusal($this->user('alice'), $stored, self::broker('new.example')));

	}//end testAStoredBrokerWithoutCredentialMayMoveFreely()

	public function testAnUpdateWithoutABrokerBlockIsNotAMove(): void {
		$stored = $this->stored('alice', self::broker('old.example', 'secret'));
		$this->assertNull($this->guard()->refusal($this->user('alice'), $stored, ['name' => 'renamed']));

	}//end testAnUpdateWithoutABrokerBlockIsNotAMove()

	public function testForeignIsCheckedBeforeTheCredential(): void {
		$stored = $this->stored('alice', self::broker('old.example', 'secret'));
		$this->assertSame(
			SubscriptionUpdateGuard::FOREIGN,
			$this->guard()->refusal($this->user('bob'), $stored, self::broker('evil.example'))
		);

	}//end testForeignIsCheckedBeforeTheCredential()
}//end class

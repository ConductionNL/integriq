<?php

/**
 * Tests for CredentialOwner.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CredentialOwner;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The acting user of a sessionless use is the credential object's enabled owner.
 *
 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
 */
class CredentialOwnerTest extends TestCase {
	/**
	 * An enabled owner is the acting user.
	 *
	 * @return void
	 */
	public function testAnEnabledOwnerActs(): void {
		self::assertSame(expected: 'alice', actual: $this->owner(owner: 'alice', user: $this->user(enabled: true))->ownerOf(credentialId: 'cred-1'));
	}//end testAnEnabledOwnerActs()

	/**
	 * No owner, a deleted owner, a disabled owner and a missing credential all refuse.
	 *
	 * @return void
	 */
	public function testAnUnusableOwnerRefuses(): void {
		self::assertNull(actual: $this->owner(owner: null, user: $this->user(enabled: true))->ownerOf(credentialId: 'cred-1'));
		self::assertNull(actual: $this->owner(owner: 'gone', user: null)->ownerOf(credentialId: 'cred-1'));
		self::assertNull(actual: $this->owner(owner: 'bob', user: $this->user(enabled: false))->ownerOf(credentialId: 'cred-1'));

		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willThrowException(new RuntimeException('not found'));
		self::assertNull(actual: (new CredentialOwner(container: $this->container(objects: $objects, user: null)))->ownerOf(credentialId: 'cred-9'));
	}//end testAnUnusableOwnerRefuses()

	/**
	 * A reader over one credential object with the given owner.
	 *
	 * @param string|null $owner The recorded owner.
	 * @param IUser|null  $user  The user the owner resolves to.
	 *
	 * @return CredentialOwner
	 */
	private function owner(?string $owner, ?IUser $user): CredentialOwner {
		$credential = new ObjectEntity();
		$credential->setOwner($owner);
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturn($credential);

		return new CredentialOwner(container: $this->container(objects: $objects, user: $user));
	}//end owner()

	/**
	 * A user double.
	 *
	 * @param bool $enabled Whether the account is enabled.
	 *
	 * @return IUser
	 */
	private function user(bool $enabled): IUser {
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('isEnabled')->willReturn($enabled);

		return $user;
	}//end user()

	/**
	 * A container serving the object service and a user manager.
	 *
	 * @param ObjectService $objects The object service.
	 * @param IUser|null    $user    What the user manager answers.
	 *
	 * @return ContainerInterface
	 */
	private function container(ObjectService $objects, ?IUser $user): ContainerInterface {
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('get')->willReturn($user);
		$map       = [ObjectService::class => $objects, IUserManager::class => $users];
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): mixed => $map[$id]);

		return $container;
	}//end container()
}//end class

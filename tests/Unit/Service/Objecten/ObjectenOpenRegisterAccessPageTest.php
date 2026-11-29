<?php

/**
 * Tests for ObjectenOpenRegisterAccess::readObjectsPage.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\ObjectenOpenRegisterAccess;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The paged read pushes the window into OpenRegister and counts in the same principal context.
 *
 * @spec openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-the-objecten-api-reads-objects-in-the-standards-shape-req-oaf-003
 */
class ObjectenOpenRegisterAccessPageTest extends TestCase {

	/**
	 * An object service that records every call and who made it.
	 *
	 * @param IUserSession $session The session the calls read the user from.
	 *
	 * @return object
	 */
	private function service(IUserSession $session): object {
		return new class($session) {
			/**
			 * @var array<int, array<int, mixed>>
			 */
			public array $calls = [];

			public function __construct(private IUserSession $session) {
			}

			/**
			 * @param array<string,mixed> $config The query.
			 */
			public function findAll(array $config, bool $rbac = true, bool $multi = true): array {
				$this->calls[] = ['findAll', $config, $rbac, $multi, $this->session->getUser()];
				return [new class {
					/**
					 * @return array<string,mixed>
					 */
					public function jsonSerialize(): array {
						return ['@self' => ['id' => 'o-21'], 'naam' => 'Eik'];
					}
				}, 'not a row'];
			}

			public function setRegister(string $register): static {
				$this->calls[] = ['setRegister', $register];
				return $this;
			}

			public function setSchema(string $schema): static {
				$this->calls[] = ['setSchema', $schema];
				return $this;
			}

			/**
			 * @param array<string,mixed> $config The query.
			 */
			public function count(array $config = []): int {
				$this->calls[] = ['count', $config, $this->session->getUser()];
				return 4013;
			}
		};
	}//end service()

	/**
	 * The access under test, with a session whose current user follows setVolatileActiveUser.
	 *
	 * @param array<string, object> $services The registered services.
	 * @param IUser                 $alice    The principal.
	 * @param IUser|null            $prior    The user before the call.
	 * @param IUserSession|null     $session  The session.
	 *
	 * @return ObjectenOpenRegisterAccess
	 */
	private function access(array $services, IUser $alice, ?IUser $prior, IUserSession $session): ObjectenOpenRegisterAccess {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $id) => $services[$id] ?? null);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(fn (string $uid) => ($uid === 'alice') ? $alice : null);

		return new ObjectenOpenRegisterAccess($container, $users, $session, $this->createMock(LoggerInterface::class));
	}//end access()

	/**
	 * A session that remembers the volatile user it is given.
	 *
	 * @param IUser|null $prior The user before the call.
	 *
	 * @return IUserSession
	 */
	private function session(?IUser $prior): IUserSession {
		$current = $prior;
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(function () use (&$current): ?IUser {
			return $current;
		});
		$session->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user) use (&$current): void {
			$current = $user;
		});

		return $session;
	}//end session()

	public function testThePageAndTheTotalAreReadAsThePrincipalInTheNamedScope(): void {
		$alice = $this->createMock(IUser::class);
		$prior = $this->createMock(IUser::class);
		$session = $this->session($prior);
		$service = $this->service($session);
		$access = $this->access([ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], $alice, $prior, $session);

		$read = $access->readObjectsPage('reg', 'boom', 'alice', ['limit' => 20, 'offset' => 40]);

		$this->assertSame(['objects' => [['@self' => ['id' => 'o-21'], 'naam' => 'Eik']], 'total' => 4013], $read);
		$this->assertSame(
			[
				['findAll', ['filters' => ['register' => 'reg', 'schema' => 'boom'], 'limit' => 20, 'offset' => 40], true, true, $alice],
				['setRegister', 'reg'],
				['setSchema', 'boom'],
				['count', [], $alice],
			],
			$service->calls
		);
		$this->assertSame($prior, $session->getUser());
	}//end testThePageAndTheTotalAreReadAsThePrincipalInTheNamedScope()

	public function testAPrincipalThatIsNoUserReadsNothing(): void {
		$alice = $this->createMock(IUser::class);
		$session = $this->session(null);
		$service = $this->service($session);
		$access = $this->access([ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], $alice, null, $session);

		try {
			$access->readObjectsPage('reg', 'boom', 'mallory', ['limit' => 20, 'offset' => 0]);
			$this->fail('A principal that is no user must not read.');
		} catch (RuntimeException $e) {
			$this->assertSame([], $service->calls);
		}
	}//end testAPrincipalThatIsNoUserReadsNothing()
}//end class

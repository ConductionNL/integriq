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
 * @spec openspec/specs/objecten-api-facade/spec.md#requirement-the-objecten-api-reads-objects-in-the-standards-shape-req-oaf-003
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

			/**
			 * Constructor.
			 *
			 * @param IUserSession $session The session the calls read the user from.
			 */
			public function __construct(private IUserSession $session) {
			}

			/**
			 * One page: a row and an entry that is not one.
			 *
			 * @param array<string,mixed> $config The query.
			 * @param bool                $rbac   Whether RBAC applies.
			 * @param bool                $multi  Whether multitenancy applies.
			 *
			 * @return array<int, mixed>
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

			/**
			 * Scope to a register.
			 *
			 * @param string $register The register.
			 *
			 * @return static
			 */
			public function setRegister(string $register): static {
				$this->calls[] = ['setRegister', $register];
				return $this;
			}

			/**
			 * Scope to a schema.
			 *
			 * @param string $schema The schema.
			 *
			 * @return static
			 */
			public function setSchema(string $schema): static {
				$this->calls[] = ['setSchema', $schema];
				return $this;
			}

			/**
			 * The total in the scope.
			 *
			 * @param array<string,mixed> $config The query.
			 *
			 * @return int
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
	 * @param IUserSession          $session  The session.
	 *
	 * @return ObjectenOpenRegisterAccess
	 */
	private function access(array $services, IUser $alice, IUserSession $session): ObjectenOpenRegisterAccess {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $id) => $services[$id] ?? null);
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('get')->willReturnCallback(fn (string $uid): ?IUser => [ 'alice' => $alice ][$uid] ?? null);

		return new ObjectenOpenRegisterAccess(
			container: $container,
			userManager: $users,
			userSession: $session,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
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
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturnCallback(function () use (&$current): ?IUser {
			return $current;
		});
		$session->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user) use (&$current): void {
			$current = $user;
		});

		return $session;
	}//end session()

	/**
	 * The page and the total are read as the principal, in the scope the call names.
	 *
	 * @return void
	 */
	public function testThePageAndTheTotalAreReadAsThePrincipalInTheNamedScope(): void {
		$alice = $this->createMock(originalClassName: IUser::class);
		$prior = $this->createMock(originalClassName: IUser::class);
		$session = $this->session(prior: $prior);
		$service = $this->service(session: $session);
		$access = $this->access(services: [ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], alice: $alice, session: $session);

		$read = $access->readObjectsPage(register: 'reg', schema: 'boom', principal: 'alice', window: ['limit' => 20, 'offset' => 40]);

		$this->assertSame(expected: ['objects' => [['@self' => ['id' => 'o-21'], 'naam' => 'Eik']], 'total' => 4013], actual: $read);
		$this->assertSame(expected: [
				['findAll', ['filters' => ['register' => 'reg', 'schema' => 'boom'], 'limit' => 20, 'offset' => 40], true, true, $alice],
				['setRegister', 'reg'],
				['setSchema', 'boom'],
				['count', [], $alice],
			], actual: $service->calls);
		$this->assertSame(expected: $prior, actual: $session->getUser());
	}//end testThePageAndTheTotalAreReadAsThePrincipalInTheNamedScope()

	/**
	 * The full read asks for every object of the register and schema as the
	 * principal, renders the rows and drops what is not one.
	 *
	 * @return void
	 */
	public function testTheFullReadIsMadeAsThePrincipal(): void {
		$alice = $this->createMock(originalClassName: IUser::class);
		$session = $this->session(prior: null);
		$service = $this->service(session: $session);
		$access = $this->access(services: [ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], alice: $alice, session: $session);

		$read = $access->readObjects(register: 'reg', schema: 'boom', principal: 'alice');

		$this->assertSame(expected: [['@self' => ['id' => 'o-21'], 'naam' => 'Eik']], actual: $read);
		$this->assertSame(
			expected: [['findAll', ['filters' => ['register' => 'reg', 'schema' => 'boom']], true, true, $alice]],
			actual: $service->calls
		);
		$this->assertNull(actual: $session->getUser());
	}//end testTheFullReadIsMadeAsThePrincipal()

	/**
	 * An ordered page asks OpenRegister for the sort; the total is counted without it.
	 *
	 * @return void
	 */
	public function testAnOrderedPageAsksOpenRegisterForTheSort(): void {
		$alice = $this->createMock(originalClassName: IUser::class);
		$session = $this->session(prior: null);
		$service = $this->service(session: $session);
		$access = $this->access(services: [ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], alice: $alice, session: $session);

		$window = ['limit' => 20, 'offset' => 0, 'sort' => ['soort' => 'DESC']];
		$access->readObjectsPage(register: 'reg', schema: 'boom', principal: 'alice', window: $window);

		$this->assertSame(
			expected: ['filters' => ['register' => 'reg', 'schema' => 'boom'], 'limit' => 20, 'offset' => 0, 'sort' => ['soort' => 'DESC']],
			actual: $service->calls[0][1]
		);
		$this->assertSame(expected: ['count', [], $alice], actual: $service->calls[3]);
	}//end testAnOrderedPageAsksOpenRegisterForTheSort()

	/**
	 * A principal that is no user reads nothing.
	 *
	 * @return void
	 */
	public function testAPrincipalThatIsNoUserReadsNothing(): void {
		$alice = $this->createMock(originalClassName: IUser::class);
		$session = $this->session(prior: null);
		$service = $this->service(session: $session);
		$access = $this->access(services: [ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], alice: $alice, session: $session);

		try {
			$access->readObjectsPage(register: 'reg', schema: 'boom', principal: 'mallory', window: ['limit' => 20, 'offset' => 0]);
			$this->fail(message: 'A principal that is no user must not read.');
		} catch (RuntimeException $e) {
			$this->assertSame(expected: [], actual: $service->calls);
		}
	}//end testAPrincipalThatIsNoUserReadsNothing()

	/**
	 * One object is read by its id, as the principal, in the register and schema named.
	 *
	 * @return void
	 */
	public function testOneObjectIsReadByItsIdAsThePrincipal(): void {
		$alice = $this->createMock(originalClassName: IUser::class);
		$prior = $this->createMock(originalClassName: IUser::class);
		$session = $this->session(prior: $prior);
		$service = $this->service(session: $session);
		$access = $this->access(services: [ObjectenOpenRegisterAccess::OBJECT_SERVICE => $service], alice: $alice, session: $session);

		$read = $access->readObjectById(register: 'reg', schema: 'boom', uuid: 'o-21', principal: 'alice');

		$this->assertSame(expected: [['@self' => ['id' => 'o-21'], 'naam' => 'Eik']], actual: $read);
		$this->assertSame(
			expected: [['findAll', ['filters' => ['register' => 'reg', 'schema' => 'boom'], 'ids' => ['o-21']], true, true, $alice]],
			actual: $service->calls
		);
		$this->assertSame(expected: $prior, actual: $session->getUser());
	}//end testOneObjectIsReadByItsIdAsThePrincipal()
}//end class

<?php

/**
 * A registered app's credential belongs to an organisation, and the sync service
 * account is a member of it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\AppRegistration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use OCA\Integriq\Service\AppRegistration\AppCredentialOwner;
use OCA\Integriq\Service\AppRegistration\AppRegistrationOrganisation;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for AppRegistrationOrganisation::ownerFor().
 */
final class AppRegistrationOrganisationTest extends TestCase {
	/**
	 * The resolver over an organisation service double.
	 *
	 * @param object|null $service  The organisation service, null when OpenRegister has none.
	 * @param bool        $syncUser Whether the sync service account exists.
	 *
	 * @return AppRegistrationOrganisation
	 */
	private function resolver(?object $service, bool $syncUser=true): AppRegistrationOrganisation {
		$container = $this->createMock(ContainerInterface::class);
		if ($service === null) {
			$container->method('get')->willThrowException(new RuntimeException('none'));
		} else {
			$container->method('get')->with('OCA\OpenRegister\Service\OrganisationService')->willReturn($service);
		}

		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->with('integriq-sync')->willReturn($syncUser);

		return new AppRegistrationOrganisation(container: $container, users: $users, logger: $this->createMock(LoggerInterface::class));
	}//end resolver()

	/**
	 * An organisation service double that records who joined.
	 *
	 * @param string $active The active organisation's uuid, '' for none.
	 *
	 * @return object
	 */
	private static function organisations(string $active): object {
		return new class($active) {
			/** @var list<array{0: string, 1: string}> */
			public array $joined = [];

			public function __construct(private readonly string $active) {
			}

			public function getActiveOrganisation(): ?object {
				if ($this->active === '') {
					return null;
				}

				return new class($this->active) {
					public function __construct(private readonly string $uuid) {
					}

					public function getUuid(): string {
						return $this->uuid;
					}
				};
			}

			public function joinOrganisation(string $organisation, string $userId): bool {
				$this->joined[] = [$organisation, $userId];
				return true;
			}
		};
	}//end organisations()

	/**
	 * A source, with or without an organisation.
	 *
	 * @param string|null $organisation The source's organisation.
	 *
	 * @return ObjectEntity
	 */
	private static function source(?string $organisation): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('src-1');
		$source->setOrganisation($organisation);

		return $source;
	}//end source()

	public function testTheSourcesOwnOrganisationWinsAndTheSyncAccountJoinsIt(): void {
		$organisations = self::organisations(active: 'org-active');

		$owner = $this->resolver(service: $organisations)->ownerFor(source: self::source(organisation: 'org-source'), userId: 'admin');

		self::assertEquals(new AppCredentialOwner(userId: 'admin', organisation: 'org-source'), $owner);
		self::assertSame([['org-source', 'integriq-sync']], $organisations->joined);
	}//end testTheSourcesOwnOrganisationWinsAndTheSyncAccountJoinsIt()

	public function testASourceWithoutOrganisationUsesTheAdministratorsActiveOne(): void {
		$organisations = self::organisations(active: 'org-active');

		$owner = $this->resolver(service: $organisations)->ownerFor(source: self::source(organisation: null), userId: 'admin');

		self::assertSame('org-active', $owner->organisation);
		self::assertSame([['org-active', 'integriq-sync']], $organisations->joined);
	}//end testASourceWithoutOrganisationUsesTheAdministratorsActiveOne()

	public function testWithoutTheSyncAccountNobodyJoins(): void {
		$organisations = self::organisations(active: '');

		$owner = $this->resolver(service: $organisations, syncUser: false)->ownerFor(source: self::source(organisation: 'org-source'), userId: 'admin');

		self::assertSame('org-source', $owner->organisation);
		self::assertSame([], $organisations->joined);
	}//end testWithoutTheSyncAccountNobodyJoins()

	public function testAFailedEnrolmentIsLoggedAndTheOwnerStands(): void {
		$refusing = new class {
			public function getActiveOrganisation(): ?object {
				return null;
			}

			public function joinOrganisation(string $organisation, string $userId): bool {
				throw new RuntimeException('Organisation not found');
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($refusing);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning');

		$owner = (new AppRegistrationOrganisation(container: $container, users: $users, logger: $logger))
			->ownerFor(source: self::source(organisation: 'org-source'), userId: 'admin');

		self::assertSame('org-source', $owner->organisation);
	}//end testAFailedEnrolmentIsLoggedAndTheOwnerStands()

	public function testWithoutAnyOrganisationTheRegistrationIsRefused(): void {
		$this->expectExceptionMessage('choose an active organisation in OpenRegister first');

		$this->resolver(service: self::organisations(active: ''))->ownerFor(source: self::source(organisation: null), userId: 'admin');
	}//end testWithoutAnyOrganisationTheRegistrationIsRefused()

	public function testWithoutOpenRegistersOrganisationsOnlyTheSourceOrganisationCounts(): void {
		$owner = $this->resolver(service: null)->ownerFor(source: self::source(organisation: 'org-source'), userId: 'admin');
		self::assertSame('org-source', $owner->organisation);

		$this->expectException(RuntimeException::class);
		$this->resolver(service: null)->ownerFor(source: self::source(organisation: null), userId: 'admin');
	}//end testWithoutOpenRegistersOrganisationsOnlyTheSourceOrganisationCounts()
}//end class

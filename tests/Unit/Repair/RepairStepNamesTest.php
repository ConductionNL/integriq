<?php

/**
 * The names the repair steps print in `occ` output during install and upgrade.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\FlagSourceSecretsWriteOnly;
use OCA\Integriq\Repair\MigrateDsoStamConnection;
use OCA\Integriq\Repair\MigrateStoredJobClasses;
use OCA\Integriq\Repair\ProvisionIntakeGroups;
use OCA\Integriq\Repair\SyncConnectionDeclarations;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\SignedPayloadVerifierInterface;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Each repair step names itself, so an admin reading `occ upgrade` output knows what ran.
 */
#[CoversClass(MigrateStoredJobClasses::class)]
#[CoversClass(FlagSourceSecretsWriteOnly::class)]
#[CoversClass(SyncConnectionDeclarations::class)]
#[CoversClass(ProvisionIntakeGroups::class)]
#[CoversClass(MigrateDsoStamConnection::class)]
final class RepairStepNamesTest extends TestCase {

	/**
	 * Every step returns its own fixed name.
	 *
	 * @return void
	 */
	public function testEachStepNamesWhatItDoes(): void {
		$container = $this->createMock(ContainerInterface::class);
		$logger = new NullLogger();

		$this->assertSame(
			'Rewrite stored Integriq jobClass values from the openconnector namespace',
			(new MigrateStoredJobClasses(container: $container, logger: $logger))->getName()
		);
		$this->assertSame(
			'Flag the Integriq source schema credential fields as write-only',
			(new FlagSourceSecretsWriteOnly(container: $container, logger: $logger))->getName()
		);
		$this->assertSame(
			'Sync connection declarations into Integriq connection rows (connection-registry)',
			(new SyncConnectionDeclarations(container: $container, logger: $logger))->getName()
		);
		$this->assertSame(
			'Create the intake and handler groups for DSO verzoeken, Open Formulieren submissions, intake messages and verdicts, and the digital post group',
			(new ProvisionIntakeGroups(
				groups: $this->createMock(IntakeGroupsInterface::class),
				container: $container,
				webhookProfiles: $this->createMock(WebhookProfilesInterface::class)
			))->getName()
		);
		$this->assertSame(
			'Move the DSO STAM signature configuration into a dso-stam consumer',
			(new MigrateDsoStamConnection(
				appConfig: $this->createMock(IAppConfig::class),
				signatureVerifier: $this->createMock(SignedPayloadVerifierInterface::class),
				container: $container
			))->getName()
		);
	}//end testEachStepNamesWhatItDoes()
}//end class

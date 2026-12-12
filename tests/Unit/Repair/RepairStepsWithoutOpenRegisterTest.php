<?php

/**
 * Every repair step that needs OpenRegister stops, with one info line, when OpenRegister's classes are absent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\Repair\AllowIntegriqOnBrokeredCredentials;
use OCA\Integriq\Repair\ApplyMailHandlerAccess;
use OCA\Integriq\Repair\ApplyObjectRights;
use OCA\Integriq\Repair\DisableOriRuledEndpoints;
use OCA\Integriq\Repair\FlagSourceSecretsWriteOnly;
use OCA\Integriq\Repair\HashConsumerApiKeys;
use OCA\Integriq\Repair\MaterializeCatalogItems;
use OCA\Integriq\Repair\MigrateStoredJobClasses;
use OCA\Integriq\Repair\RecordInlineSecretMigrationStatus;
use OCA\Integriq\Repair\RemoveMigratedSourceSecretFields;
use OCA\Integriq\Repair\SyncConnectionDeclarations;
use OCA\Integriq\Repair\SyncFeedDeclarations;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Without OpenRegister (its classes are not loaded) each step reports why it did nothing and touches no collaborator.
 */
#[CoversClass(AllowIntegriqOnBrokeredCredentials::class)]
#[CoversClass(ApplyMailHandlerAccess::class)]
#[CoversClass(ApplyObjectRights::class)]
#[CoversClass(DisableOriRuledEndpoints::class)]
#[CoversClass(FlagSourceSecretsWriteOnly::class)]
#[CoversClass(HashConsumerApiKeys::class)]
#[CoversClass(MaterializeCatalogItems::class)]
#[CoversClass(MigrateStoredJobClasses::class)]
#[CoversClass(RecordInlineSecretMigrationStatus::class)]
#[CoversClass(RemoveMigratedSourceSecretFields::class)]
#[CoversClass(SyncConnectionDeclarations::class)]
#[CoversClass(SyncFeedDeclarations::class)]
final class RepairStepsWithoutOpenRegisterTest extends TestCase {

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Each step with the info line it writes when OpenRegister is absent.
	 *
	 * @return array<string, array{0: class-string, 1: string}>
	 */
	public static function steps(): array {
		return [
			'brokered credentials' => [AllowIntegriqOnBrokeredCredentials::class, 'Integriq: OpenRegister not available; brokered credentials left for the next upgrade.'],
			'mail handler access'  => [ApplyMailHandlerAccess::class, 'Integriq: OpenRegister not available; mailbox handler groups not applied.'],
			'object rights'        => [ApplyObjectRights::class, 'Integriq: OpenRegister not available; object rights not applied.'],
			'ruled ORI endpoints'  => [DisableOriRuledEndpoints::class, 'Integriq: OpenRegister not available; ruled ORI endpoints left for the next upgrade.'],
			'write-only secrets'   => [FlagSourceSecretsWriteOnly::class, 'Integriq: OpenRegister not available; skipping source-secret write-only flagging.'],
			'consumer key hashing' => [HashConsumerApiKeys::class, 'Integriq: OpenRegister not available; skipping consumer key hashing.'],
			'catalog items'        => [MaterializeCatalogItems::class, 'Integriq: OpenRegister IntegrationRegistry not available, skipping catalog materialization'],
			'stored job classes'   => [MigrateStoredJobClasses::class, 'Integriq: OpenRegister ObjectService not available, skipping stored jobClass migration.'],
			'inline secrets'       => [RecordInlineSecretMigrationStatus::class, 'Integriq: OpenRegister not available; skipping inline-secret migration and status check.'],
			'secret fields'        => [RemoveMigratedSourceSecretFields::class, 'Integriq: OpenRegister not available; skipping source-secret field removal.'],
			'connections'          => [SyncConnectionDeclarations::class, 'Integriq: OpenRegister is not available, skipping the connection declaration sync'],
			'feeds'                => [SyncFeedDeclarations::class, 'Integriq: OpenRegister is not available, skipping the feed declaration sync'],
		];
	}//end steps()

	/**
	 * The step writes exactly its info line and returns.
	 *
	 * @param class-string $class   The repair step.
	 * @param string       $message The info line.
	 *
	 * @return void
	 */
	#[DataProvider('steps')]
	public function testAStepWithoutOpenRegisterSaysSoAndStops(string $class, string $message): void {
		FunctionShadow::override(
			'class_exists',
			static fn (array $args, callable $real): bool => str_starts_with(ltrim((string)$args[0], '\\'), 'OCA\\OpenRegister\\') ? false : $real(...$args)
		);
		// No constructor: a step that went past its guard would hit an uninitialised collaborator and fail.
		$step = (new ReflectionClass($class))->newInstanceWithoutConstructor();
		if ($step instanceof DisableOriRuledEndpoints) {
			$appConfig = $this->createMock(IAppConfig::class);
			$appConfig->method('getValueBool')->willReturn(false);
			(new ReflectionProperty($step, 'appConfig'))->setValue($step, $appConfig);
		}

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($message);
		$output->expects($this->never())->method('warning');

		$step->run($output);
	}//end testAStepWithoutOpenRegisterSaysSoAndStops()
}//end class

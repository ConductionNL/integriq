<?php

/**
 * Engine-config lockdown regression test (security review #3043, iq-a-f1 and iq-b-f2).
 *
 * The engine-config schemas shipped with no `authorization` block, which
 * OpenRegister reads as default-open, so any signed-in account could write an
 * endpoint, mapping, job, synchronization, event subscription or LTI identity
 * link through the generic object API. 99-engine-config-lockdown.json makes
 * every write admin-only and lists read explicitly.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Repair\InitializeRegister;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Merges the register descriptor exactly as InitializeRegister does and checks
 * every schema that stores executable configuration, credentials or identity links.
 */
final class EngineConfigLockdownTest extends TestCase {

	/**
	 * The schemas the fragment locks, with the read rule each keeps.
	 *
	 * The identity, credential and token schemas are admin-only to read as well;
	 * the engine-config schemas stay readable by every signed-in account.
	 *
	 * @return array<string, array{0: string, 1: array<int, string>}>
	 */
	public static function lockedSchemas(): array {
		return [
			'endpoint' => ['endpoint', ['authenticated']],
			'mapping' => ['mapping', ['authenticated']],
			'job' => ['job', ['authenticated']],
			'synchronization' => ['synchronization', ['authenticated']],
			'synchronization_contract' => ['synchronization_contract', ['authenticated']],
			'event_subscription' => ['event_subscription', ['authenticated']],
			'notificaties_abonnement' => ['notificaties_abonnement', ['authenticated']],
			'environment' => ['environment', ['authenticated']],
			'lti_deployment' => ['lti_deployment', ['authenticated']],
			'lti_identity_link' => ['lti_identity_link', ['admin']],
			'eudi_credential_offer' => ['eudi_credential_offer', ['admin']],
			'eudi_issuance_session' => ['eudi_issuance_session', ['admin']],
			'eudi_status_list' => ['eudi_status_list', ['admin']],
		];
	}//end lockedSchemas()

	/**
	 * The merged descriptor: base file plus every register.d fragment, sorted.
	 *
	 * @return array<mixed>
	 */
	private function mergedDescriptor(): array {
		$settings   = dirname(__DIR__, 3) . '/lib/Settings';
		$descriptor = json_decode((string)file_get_contents($settings . '/integriq_register.json'), true);
		$merge      = new ReflectionMethod(InitializeRegister::class, 'deepMergeConfig');

		$fragments = glob($settings . '/register.d/*.json');
		sort($fragments);
		foreach ($fragments as $fragment) {
			$data = json_decode((string)file_get_contents($fragment), true);
			$this->assertIsArray($data, basename($fragment) . ' must be valid JSON');
			$descriptor = $merge->invoke(null, $descriptor, $data);
		}

		return $descriptor;
	}//end mergedDescriptor()

	/**
	 * Every locked schema exists, writes admin-only and declares its read.
	 *
	 * @param string             $schema The schema slug.
	 * @param array<int, string> $read   The read rule it keeps.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
	 * @spec openspec/specs/action-authorization/spec.md#scenario-a-signed-in-account-cannot-write-engine-configuration
	 */
	#[DataProvider('lockedSchemas')]
	public function testSchemaWriteIsAdminOnly(string $schema, array $read): void {
		$schemas = $this->mergedDescriptor()['components']['schemas'];
		$this->assertArrayHasKey($schema, $schemas, $schema . ' is locked but not declared; a lockdown on a schema that is gone protects nothing.');
		$this->assertArrayHasKey('properties', $schemas[$schema], $schema . ' carries only the lockdown, no definition.');

		$authorization = ($schemas[$schema]['authorization'] ?? null);
		$this->assertIsArray($authorization, $schema . ' has no authorization block');
		$this->assertNotSame([], $authorization, $schema . ' has an empty (default-open) authorization block');
		foreach (['create', 'update', 'delete'] as $action) {
			$this->assertSame(['admin'], ($authorization[$action] ?? null), $schema . '.' . $action . ' must be admin-only');
		}

		$this->assertSame($read, ($authorization['read'] ?? null), $schema . ' must declare its read rule explicitly');
		$this->assertArrayNotHasKey('destroy', $authorization, 'OpenRegister 2.1.33 and older reject a schema that declares destroy');
	}//end testSchemaWriteIsAdminOnly()

	/**
	 * No locked schema is readable without a session.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/action-authorization/spec.md#requirement-configuration-objects-are-written-by-administrators-unless-delegated-req-arc-005
	 */
	public function testNoLockedSchemaIsPublic(): void {
		$schemas = $this->mergedDescriptor()['components']['schemas'];
		foreach (array_keys(self::lockedSchemas()) as $schema) {
			$this->assertStringNotContainsString('"public"', (string)json_encode($schemas[$schema]['authorization']), $schema);
		}
	}//end testNoLockedSchemaIsPublic()
}//end class

<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * CI guard for chain A (openconnector-register-schema-declaration) — REQ-A-002.
 *
 * Asserts structural integrity of lib/Settings/integriq_register.json.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/openconnector-register-schema/spec.md#requirement-all-21-schemas-must-be-declared-req-a-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validates the integriq_register.json descriptor structure.
 *
 * Checks:
 * - All schema slugs in SCHEMA_SLUGS are declared in the register
 * - All schemas in SCHEMA_SLUGS are defined in components.schemas
 * - Log schemas carry appendOnly/immutable/archival markers
 * - Mutable schemas do NOT carry appendOnly/immutable
 * - FK relations carry $ref and x-openregister-onDelete
 * - sourceId/targetId on synchronization are plain string (no $ref)
 *
 * NOTE: The original REQ-A-002 test used Reflection on OCA\Integriq\Db\*
 * entity classes to verify schema completeness. Those entity classes were
 * deleted in chain C (all state now lives in OpenRegister). The Reflection
 * assertions have been removed; the structural JSON checks below remain.
 */
class RegisterDescriptorTest extends TestCase {

	/**
	 * The 25 schema slugs that MUST be declared in the register.
	 * Keys are the former entity FQCN (kept for diagnostic messages); values are schema slugs.
	 *
	 * Was 16 (verified stale — `peppol_transmission` had been added to
	 * `components.schemas` since, but never to this list, a pre-existing
	 * drift bug fixed alongside lti-13-platform, see
	 * openspec/changes/lti-13-platform/proposal.md's "Impact" section and
	 * lib/Settings/integriq_register.json's `x-openregister.description`).
	 *
	 * Was 20 — `lti_identity_link` added by
	 * openspec/changes/archive/2026-07-15-lti-tool-provider-role (REQ-LTI-012); count
	 * re-verified at HEAD per that change's tasks.md §1.6.
	 *
	 * Was 24 — `payment_intent` added by openspec/changes/archive/2026-07-13-live-payment-providers.
	 *
	 * Was 25 — `kiss_klantcontact` added by openspec/changes/archive/2026-07-14-kiss-kcc-bridge.
	 *
	 * Was 26 — `openformulieren_form_mapping` and `openformulieren_submission`
	 * added by openspec/changes/archive/2026-07-14-open-formulieren-intake.
	 *
	 * Was 28 — `iwmo_ijw_message` added by openspec/changes/archive/2026-07-14-iwmo-ijw-adapter.
	 *
	 * Was 29 — `fsc_service` and `fsc_call` added by
	 * openspec/changes/archive/2026-07-15-fsc-connectivity.
	 *
	 * Was 31 (count re-verified at HEAD, prior "30" annotations in this
	 * history had drifted from the true count — a pre-existing, harmless
	 * comment inaccuracy fixed alongside this entry, not a structural bug:
	 * the assertions below always iterate SCHEMA_SLUGS itself, never a
	 * hardcoded literal) — `zgw_version_translation_log` added by
	 * openspec/changes/archive/2026-07-15-zgw-version-translation, bringing the count to 32.
	 *
	 * Was 32 — `dso_verzoek` and `dso_message` added by
	 * openspec/changes/archive/2026-07-15-dso-connector-adapter, bringing the count to 34.
	 *
	 * Was 34 — `notificaties_abonnement` added by
	 * openspec/changes/archive/2026-07-15-notificaties-api-subscriber, bringing the count to 35.
	 *
	 * Was 35 — `stuf_message` added by openspec/changes/archive/2026-07-16-stuf-zkn-bridge,
	 * bringing the count to 36.
	 *
	 * Was 49 — `rod_message` added by openspec/changes/archive/2026-09-29-integriq-adapter-rod,
	 * bringing the count to 50.
	 *
	 * Was 50 — `verzuim_message` added by openspec/changes/archive/2026-09-28-integriq-adapter-verzuimloket,
	 * bringing the count to 51.
	 *
	 * Was 51 — `oso_message` added by openspec/changes/archive/2026-09-29-integriq-adapter-oso,
	 * bringing the count to 52.
	 *
	 * Was 52 — `uwlr_eduv_message` added by openspec/changes/archive/2026-09-29-integriq-adapter-uwlr-eduv,
	 * bringing the count to 53.
	 *
	 * Was 53: `column_mapping` added by migration-source-adapters (the stored
	 * mapping a delivered file is read through), bringing the count to 54.
	 *
	 * @var array<string, string>
	 */
	private const SCHEMA_SLUGS = [
		'Source' => 'source',
		'Consumer' => 'consumer',
		'Endpoint' => 'endpoint',
		'Event' => 'event',
		'EventMessage' => 'event_message',
		'EventSubscription' => 'event_subscription',
		'Job' => 'job',
		'Mapping' => 'mapping',
		'ColumnMapping' => 'column_mapping',
		'Message' => 'mail_message',
		'IntakeMessage' => 'intake_message',
		'IntakeRoutingRule' => 'intake_routing_rule',
		'OutboundMessage' => 'outbound_message',
		'OutboundDenylistEntry' => 'outbound_denylist_entry',
		'SenderIdentity' => 'sender_identity',
		'RecipientKey' => 'recipient_key',
		'MappingVersion' => 'mapping_version',
		'Verdict' => 'verdict',
		'Rule' => 'rule',
		'Synchronization' => 'synchronization',
		'SynchronizationContract' => 'synchronization_contract',
		'CallLog' => 'call_log',
		'JobLog' => 'job_log',
		'SynchronizationLog' => 'synchronization_log',
		'SynchronizationContractLog' => 'synchronization_contract_log',
		// RIS connector sync record — added by ibabs-notubiz-connector spec.
		'RISSyncRecord' => 'ris_sync_record',
		// Peppol Access Point connector — added by peppol-access-point-connector spec.
		'PeppolInboundDocument' => 'peppol_inbound_document',
		'PeppolTransmission' => 'peppol_transmission',
		// PSD2 AIS bank-feed connector — added by psd2-ais-bank-feed-connector spec.
		// Was declared in components.schemas but missing from the register's
		// schemas list until fixed alongside notifynl-sms-channel (see that
		// change's proposal.md "Impact").
		'BankfeedConnection' => 'bankfeed_connection',
		'BankfeedBatch' => 'bankfeed_batch',
		// Corporate card-feed connector — added by corporate-card-feed spec.
		'CardfeedAccount' => 'cardfeed_account',
		'CardfeedBatch' => 'cardfeed_batch',
		// LTI 1.3 / LTI Advantage adapter — added by lti-13-platform.
		'LtiPlatform' => 'lti_platform',
		'LtiTool' => 'lti_tool',
		'LtiDeployment' => 'lti_deployment',
		// Identity-linking primitive — added by lti-tool-provider-role.
		'LtiIdentityLink' => 'lti_identity_link',
		// NotifyNL SMS channel connector — added by notifynl-sms-channel spec.
		'SmsMessage' => 'sms_message',
		// Live payment providers connector — added by live-payment-providers spec.
		'PaymentIntent' => 'payment_intent',
		// Provider payouts — added by messaging-payment-command-settlements-and-point-of-sale.
		'PaymentSettlement' => 'payment_settlement',
		// KISS (Klantinteractie Servicesysteem) KCC bridge — added by kiss-kcc-bridge spec.
		'KissKlantcontact' => 'kiss_klantcontact',
		// Open Formulieren intake bridge — added by open-formulieren-intake spec.
		'OpenFormulierenFormMapping' => 'openformulieren_form_mapping',
		// iWMO/iJW (StUF iStandaarden Wmo/Jeugdwet) bridge — added by iwmo-ijw-adapter spec.
		'IwmoIjwMessage' => 'iwmo_ijw_message',
		// DUO ROD (Register Onderwijsdeelnemers) adapter — added by integriq-adapter-rod spec.
		'RodMessage' => 'rod_message',
		// DUO Verzuimloket (VSV-M2M) adapter — added by integriq-adapter-verzuimloket spec.
		'VerzuimMessage' => 'verzuim_message',
		// OSO (Overstapservice Onderwijs) adapter — added by integriq-adapter-oso spec.
		'OsoMessage' => 'oso_message',
		// FSC (Federatieve Service Connectiviteit) connectivity — added by fsc-connectivity spec.
		'FscService' => 'fsc_service',
		'FscCall' => 'fsc_call',
		// ZGW version-translation shim — added by zgw-version-translation spec.
		'ZgwVersionTranslationLog' => 'zgw_version_translation_log',
		// DSO (Digitaal Stelsel Omgevingswet) connector adapter — added by dso-connector-adapter spec.
		'DsoVerzoek' => 'dso_verzoek',
		'DsoMessage' => 'dso_message',
		// ZGW Notificaties API subscriber/publisher — added by notificaties-api-subscriber spec.
		'NotificatiesAbonnement' => 'notificaties_abonnement',
		// StUF-ZKN (StUF-ZKN 3.10) bridge — added by stuf-zkn-bridge spec.
		'StufMessage' => 'stuf_message',
		// Per-item synchronization dead-letter — added by the retry/circuit-breaker
		// change (#170). It was declared in components.schemas but never listed
		// here nor in register.openconnector.schemas[], so the schema existed on
		// the instance while every read and write through
		// /api/objects/integriq/sync_item_dead_letter answered
		// "Schema not found" — declaring a schema is not attaching it.
		// SyncItemDeadLetterService and SyncDeadLetterController both address it
		// by that slug, so the capture path was inert in production.
		'SyncItemDeadLetter' => 'sync_item_dead_letter',
		// 🔴 AND AGAIN, WITH THE DIGITAL POST RECORD. `digitalPostMessage`
		// shipped in components.schemas and in neither this list nor
		// register.openconnector.schemas[], the same shape as the dead letter
		// above. DigitalPostService::SCHEMA addresses it by that slug and its
		// write is wrapped in a catch that logs a warning, so every record of
		// what was posted was dropped without anything erroring.
		'DigitalPostMessage' => 'digitalPostMessage',
		// UWLR/Edu-V/Basispoort/Entree-content adapter — added by
		// integriq-adapter-uwlr-eduv spec.
		'UwlrEduVMessage' => 'uwlr_eduv_message',
	];

	/**
	 * Parsed descriptor array loaded once per test.
	 *
	 * @var array<string, mixed>
	 */
	private array $descriptor;

	/**
	 * Loads and validates the integriq_register.json before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$path = dirname(path: __DIR__, levels: 3) . '/lib/Settings/integriq_register.json';
		$this->assertFileExists(
			filename: $path,
			message:  'integriq_register.json MUST exist at lib/Settings/'
		);

		$raw = file_get_contents(filename: $path);
		$this->assertNotFalse(
			condition: $raw,
			message:   'integriq_register.json MUST be readable'
		);

		$parsed = json_decode(json: $raw, associative: true);
		$this->assertIsArray(
			actual:  $parsed,
			message: 'integriq_register.json MUST parse as valid JSON'
		);
		$this->assertSame(
			expected: JSON_ERROR_NONE,
			actual:   json_last_error(),
			message:  'JSON parse error: ' . json_last_error_msg()
		);

		$this->descriptor = $parsed;

	}//end setUp()

	/**
	 * Asserts the register declares all schema slugs (15 base + 1 RIS connector = 16).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#scenario-the-register-descriptor-declares-stuf-message-consistently
	 */
	public function testRegisterDeclaresAllSchemaSlugs(): void {
		$expected = array_values(self::SCHEMA_SLUGS);
		$actual = $this->descriptor['components']['registers']['integriq']['schemas'] ?? [];

		sort(array: $expected);
		sort(array: $actual);

		$this->assertSame(
			expected: $expected,
			actual:   $actual,
			message:  'register.openconnector.schemas[] MUST list exactly the declared schema slugs'
		);

	}//end testRegisterDeclaresAllSchemaSlugs()

	/**
	 * Asserts all schemas are defined in components.schemas.
	 *
	 * @return void
	 */
	public function testAllSchemasAreDefined(): void {
		$schemas = $this->descriptor['components']['schemas'] ?? [];

		foreach (self::SCHEMA_SLUGS as $label => $schemaSlug) {
			$this->assertArrayHasKey(
				key:   $schemaSlug,
				array: $schemas,
				message: sprintf(
					'Schema "%s" (formerly entity %s) MUST be declared in components.schemas',
					$schemaSlug,
					$label
				)
			);
		}

	}//end testAllSchemasAreDefined()

	/**
	 * Asserts components.schemas declares NOTHING beyond SCHEMA_SLUGS.
	 *
	 * testAllSchemasAreDefined() only walks SCHEMA_SLUGS -> components.schemas, so a
	 * schema added to components.schemas and forgotten in SCHEMA_SLUGS is invisible
	 * to it, and it is then equally invisible to testRegisterDeclaresAllSchemaSlugs()
	 * for as long as it is ALSO missing from register.openconnector.schemas[]. Both
	 * guards stay green while the schema is unreachable through
	 * /api/objects/integriq/{slug}. That is not hypothetical: sync_item_dead_letter
	 * shipped in that state and the dead-letter capture path was inert. This closes
	 * the direction the other two do not cover.
	 *
	 * @return void
	 */
	public function testNoSchemaIsDeclaredOutsideTheSlugList(): void {
		$declared = array_keys($this->descriptor['components']['schemas'] ?? []);
		$known = array_values(self::SCHEMA_SLUGS);

		sort(array: $declared);
		sort(array: $known);

		$this->assertSame(
			expected: $known,
			actual:   $declared,
			message:  'components.schemas MUST declare exactly the slugs in SCHEMA_SLUGS — '
				. 'a schema present here but absent there is unattached and unreachable'
		);

	}//end testNoSchemaIsDeclaredOutsideTheSlugList()

	/**
	 * Asserts each schema declares a non-empty properties block.
	 *
	 * @param string $schemaSlug The schema slug to test.
	 *
	 * @return void
	 */
	#[DataProvider('schemaSlugProvider')]
	public function testEachSchemaDeclaresSomeProperties(string $schemaSlug): void {
		$schemas = $this->descriptor['components']['schemas'] ?? [];
		$schema = $schemas[$schemaSlug] ?? null;
		$this->assertIsArray(
			actual:  $schema,
			message: sprintf('Schema "%s" MUST be defined', $schemaSlug)
		);

		$properties = $schema['properties'] ?? [];
		$this->assertIsArray(
			actual:  $properties,
			message: sprintf('Schema "%s" MUST declare a properties block', $schemaSlug)
		);
		$this->assertNotEmpty(
			actual:  $properties,
			message: sprintf('Schema "%s" properties block MUST NOT be empty', $schemaSlug)
		);

	}//end testEachSchemaDeclaresSomeProperties()

	/**
	 * Asserts 4 log schemas have appendOnly=true, immutable=true, and archival annotation.
	 *
	 * @return void
	 */
	public function testLogSchemasAreAppendOnlyAndImmutable(): void {
		$logSchemas = ['call_log', 'job_log', 'synchronization_log', 'synchronization_contract_log'];
		$schemas = $this->descriptor['components']['schemas'] ?? [];

		foreach ($logSchemas as $slug) {
			$schema = $schemas[$slug] ?? null;
			$this->assertNotNull(
				actual:  $schema,
				message: sprintf('Log schema "%s" MUST exist', $slug)
			);
			$this->assertTrue(
				condition: $schema['appendOnly'] ?? false,
				message:   sprintf('Log schema "%s" MUST set appendOnly: true', $slug)
			);
			$this->assertTrue(
				condition: $schema['immutable'] ?? false,
				message:   sprintf('Log schema "%s" MUST set immutable: true', $slug)
			);
			$this->assertArrayHasKey(
				key:     'x-openregister-archival',
				array:   $schema,
				message: sprintf(
					'Log schema "%s" MUST carry x-openregister-archival annotation (REQ-A-004)',
					$slug
				)
			);
		}//end foreach

	}//end testLogSchemasAreAppendOnlyAndImmutable()

	/**
	 * Asserts all 11 mutable schemas do NOT have appendOnly or immutable set.
	 *
	 * @return void
	 */
	public function testMutableSchemasAreNotAppendOnly(): void {
		$logSchemas = ['call_log', 'job_log', 'synchronization_log', 'synchronization_contract_log'];
		$schemas = $this->descriptor['components']['schemas'] ?? [];

		foreach ($schemas as $slug => $schema) {
			if (in_array(needle: $slug, haystack: $logSchemas, strict: true) === true) {
				continue;
			}

			$this->assertFalse(
				condition: $schema['appendOnly'] ?? false,
				message:   sprintf('Mutable schema "%s" MUST NOT set appendOnly: true', $slug)
			);
			$this->assertFalse(
				condition: $schema['immutable'] ?? false,
				message:   sprintf('Mutable schema "%s" MUST NOT set immutable: true', $slug)
			);
		}

	}//end testMutableSchemasAreNotAppendOnly()

	/**
	 * Asserts all 6 integer-FK relations carry $ref and x-openregister-onDelete.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openconnector-register-schema/spec.md#requirement-integer-foreign-key-columns-must-be-relation-annotated-req-a-005
	 */
	public function testFkRelationsCarryRefAndOnDelete(): void {
		$schemas = $this->descriptor['components']['schemas'] ?? [];

		$expectedRelations = [
			[
				'schema' => 'call_log',
				'property' => 'source',
				'target' => 'source',
				'onDelete' => 'SET NULL',
			],
			[
				'schema' => 'call_log',
				'property' => 'synchronization',
				'target' => 'synchronization',
				'onDelete' => 'SET NULL',
			],
			[
				'schema' => 'event_message',
				'property' => 'event',
				'target' => 'event',
				'onDelete' => 'CASCADE',
			],
			[
				'schema' => 'event_message',
				'property' => 'consumer',
				'target' => 'consumer',
				'onDelete' => 'SET NULL',
			],
			[
				'schema' => 'event_message',
				'property' => 'subscription',
				'target' => 'event_subscription',
				'onDelete' => 'CASCADE',
			],
			[
				'schema' => 'synchronization_contract_log',
				'property' => 'synchronization_contract',
				'target' => 'synchronization_contract',
				'onDelete' => 'CASCADE',
			],
		];

		foreach ($expectedRelations as $rel) {
			$prop = $schemas[$rel['schema']]['properties'][$rel['property']] ?? null;
			$this->assertIsArray(
				actual:  $prop,
				message: sprintf('Relation %s.%s MUST be declared', $rel['schema'], $rel['property'])
			);
			$this->assertSame(
				expected: '#/components/schemas/' . $rel['target'],
				actual:   $prop['$ref'] ?? null,
				message:  sprintf(
					'Relation %s.%s MUST $ref %s',
					$rel['schema'],
					$rel['property'],
					$rel['target']
				)
			);
			$this->assertSame(
				expected: $rel['onDelete'],
				actual:   $prop['x-openregister-onDelete'] ?? null,
				message:  sprintf(
					'Relation %s.%s MUST set x-openregister-onDelete=%s',
					$rel['schema'],
					$rel['property'],
					$rel['onDelete']
				)
			);
		}//end foreach

	}//end testFkRelationsCarryRefAndOnDelete()

	/**
	 * Asserts synchronization.sourceId and targetId are string-typed with no $ref.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openconnector-register-schema/spec.md#requirement-synchronization-sourceid-targetid-must-remain-string-typed-with-overload-documented-req-a-006
	 */
	public function testSynchronizationSourceIdAndTargetIdAreStringWithoutRef(): void {
		$schema = $this->descriptor['components']['schemas']['synchronization'] ?? [];
		$sourceId = $schema['properties']['sourceId'] ?? null;
		$targetId = $schema['properties']['targetId'] ?? null;

		$this->assertIsArray(
			actual:  $sourceId,
			message: 'synchronization.sourceId MUST be declared'
		);
		$this->assertSame(
			expected: 'string',
			actual:   $sourceId['type'] ?? null,
			message:  'synchronization.sourceId MUST be type:string (REQ-A-006)'
		);
		$this->assertArrayNotHasKey(
			key:     '$ref',
			array:   $sourceId,
			message: 'synchronization.sourceId MUST NOT carry $ref — overloaded format'
		);

		$this->assertIsArray(
			actual:  $targetId,
			message: 'synchronization.targetId MUST be declared'
		);
		$this->assertSame(
			expected: 'string',
			actual:   $targetId['type'] ?? null,
			message:  'synchronization.targetId MUST be type:string (REQ-A-006)'
		);
		$this->assertArrayNotHasKey(
			key:     '$ref',
			array:   $targetId,
			message: 'synchronization.targetId MUST NOT carry $ref — overloaded format'
		);

	}//end testSynchronizationSourceIdAndTargetIdAreStringWithoutRef()

	/**
	 * Provides all 15 schema slug strings as data-provider entries.
	 *
	 * @return array<string, array<string>>
	 */
	public static function schemaSlugProvider(): array {
		$cases = [];
		foreach (self::SCHEMA_SLUGS as $label => $schemaSlug) {
			$cases[$schemaSlug] = [$schemaSlug];
		}

		return $cases;
	}//end schemaSlugProvider()
}//end class

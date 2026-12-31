<?php

/**
 * A ratchet on schema-level authorization coverage.
 *
 * Of the 67 schemas in the effective register, 16 declare a non-empty
 * `authorization` block and 51 do not (integriq#2104 review 5264751700). In
 * OpenRegister an absent block is not deny: `PermissionHandler` treats it as
 * default-OPEN for reads, because `read` is absent from
 * DEFAULT_CLOSED_WRITE_ACTIONS. So each of those 51 is readable by every
 * authenticated account on the instance.
 *
 * Closing them is not this test's job and cannot be done blind — who should read
 * `iwmo_ijw_message` is a functional decision,
 * tracked from ConductionNL/integriq#2105. What this test does is stop the
 * number going the wrong way: a NEW schema that ships without a block fails
 * here, and a schema that LOSES its block fails here. Both are one-line changes
 * to the lists below, which is the point — closing a schema, or knowingly
 * shipping an open one, becomes a deliberate edit with a reviewer rather than an
 * omission nobody sees.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

class SchemaAuthorizationRatchetTest extends TestCase {

	/**
	 * Schemas that DO declare a non-empty `authorization` block.
	 *
	 * Removing one from this list is removing an access control. Do not edit it
	 * to make a failing build green.
	 *
	 * @var array<int,string>
	 */
	private const CLOSED = [
		'addresses',
		'agent_action',
		'api_product_subscription',
		'app_connection',
		'bankfeed_batch',
		'bankfeed_connection',
		'call_log',
		'cardfeed_account',
		'cardfeed_batch',
		'column_mapping',
		'connection_alert',
		'consumer',
		'digitalPostMessage',
		'documentGenerationJob',
		'dso_message',
		'dso_verzoek',
		'endpoint',
		'environment',
		'eudi_credential_offer',
		'eudi_issuance_session',
		'eudi_status_list',
		'event',
		'event_message',
		'event_subscription',
		'execution_trace',
		'flow_run',
		'flow_run_log',
		'fsc_call',
		'fsc_service',
		'intake_message',
		'intake_routing_rule',
		'iwmo_ijw_message',
		'job',
		'job_log',
		'lti_deployment',
		'lti_identity_link',
		'lti_platform',
		'lti_tool',
		'mail_message',
		'mapping',
		'mapping_version',
		'message_schema',
		'notificaties_abonnement',
		'objecten_token',
		'objecttype',
		'openformulieren_form_mapping',
		'oso_message',
		'outbound_message',
		'payment_intent',
		'peppol_inbound_document',
		'promotion_audit',
		'recipient_key',
		'rod_message',
		'rule',
		'sender_identity',
		'sms_message',
		'source',
		'stuf_message',
		'sync_item_dead_letter',
		'synchronization',
		'synchronization_contract',
		'synchronization_contract_log',
		'synchronization_log',
		'synchronization_run',
		'uwlr_eduv_message',
		'verdict',
		'verzuim_message',
		'zgw_version_translation_log',
	];

	/**
	 * The schemas whose block denies by EMPTY RULE LISTS, not by existing.
	 *
	 * This is the distinction the lockdown fragments are built on and the one
	 * `CLOSED` alone cannot see: `"authorization": {}` is an empty BLOCK and
	 * closes nothing — it takes the same default-OPEN branch as no block at all —
	 * while a non-empty block whose rule lists are empty reads as "grant to
	 * nobody". A schema here could have `"read": []` changed to
	 * `"read": [{"groups":["everyone"]}]` and stay in `CLOSED`, so presence was
	 * one assertion short of guarding what the PR documents (integriq#2104 review
	 * 5266971176).
	 *
	 * The closed schemas NOT listed here (app_connection, consumer, event,
	 * lti_platform, lti_tool, rule, source, and the intake records dso_verzoek,
	 * intake_message and verdict) grant deliberately
	 * and are covered by `CLOSED` only.
	 *
	 * @var array<int,string>
	 */
	private const DENY_ALL = [
		'intake_routing_rule',
		'mail_message',
		'mapping_version',
		'payment_intent',
		'recipient_key',
		'sender_identity',
	];

	/**
	 * Schemas known to ship WITHOUT an authorization block, i.e. readable by
	 * every authenticated account.
	 *
	 * This list may only ever get SHORTER. Adding to it is declaring a new
	 * open schema and needs a reason in the pull request.
	 *
	 * @var array<int,string>
	 */
	private const KNOWN_OPEN = [
		// Object rights are set on the action-rights screen (ObjectRightsService::SCHEMAS, seed rows
		// object.api_product.*), which writes the block at runtime; the register ships none (#2145).
		'api_product',
		// No writer inside integriq (RISPollJob only reads it): waits for the RIS writer to name its
		// principal before it gets a block (NOTE to the RIS/decidiq owner, #2145).
		'ris_sync_record',
	];

	/**
	 * The effective register: base descriptor deep-merged with register.d.
	 *
	 * @return array<string,mixed> The schemas.
	 */
	private function schemas(): array {
		$root = dirname(__DIR__, 3);
		$descriptor = json_decode((string)file_get_contents($root . '/lib/Settings/integriq_register.json'), true);

		$fragments = glob($root . '/lib/Settings/register.d/*.json');
		sort($fragments);
		foreach ($fragments as $fragmentPath) {
			$fragment = json_decode((string)file_get_contents($fragmentPath), true);
			if (is_array($fragment) === true) {
				$descriptor = $this->deepMerge($descriptor, $fragment);
			}
		}

		return $descriptor['components']['schemas'];

	}//end schemas()

	/**
	 * Recursive deep merge — mirrors InitializeRegister::deepMergeConfig().
	 *
	 * @param array<mixed> $base The base.
	 * @param array<mixed> $overlay The overlay.
	 *
	 * @return array<mixed> The merged result.
	 */
	private function deepMerge(array $base, array $overlay): array {
		foreach ($overlay as $key => $value) {
			if (is_array($value) === true && isset($base[$key]) === true && is_array($base[$key]) === true) {
				$baseIsList = ($base[$key] === [] || array_keys($base[$key]) === range(0, (count($base[$key]) - 1)));
				$overlayIsList = ($value === [] || array_keys($value) === range(0, (count($value) - 1)));
				if ($baseIsList === true && $overlayIsList === true) {
					$base[$key] = array_merge($base[$key], $value);
				} else {
					$base[$key] = $this->deepMerge($base[$key], $value);
				}
			} else {
				$base[$key] = $value;
			}
		}

		return $base;

	}//end deepMerge()

	/**
	 * Split the effective register into closed and open schema names.
	 *
	 * @return array{closed: array<int,string>, open: array<int,string>} The split.
	 */
	private function split(): array {
		$closed = [];
		$open = [];
		foreach ($this->schemas() as $name => $schema) {
			$block = [];
			if (is_array($schema) === true) {
				$block = (array)($schema['authorization'] ?? []);
			}

			if ($block === []) {
				$open[] = (string)$name;
				continue;
			}

			$closed[] = (string)$name;
		}

		sort($closed);
		sort($open);

		return ['closed' => $closed, 'open' => $open];

	}//end split()

	/**
	 * No schema silently loses its authorization block.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-message-is-not-readable-by-everyone-who-can-log-in-req-mail-010
	 */
	public function testNoSchemaLosesItsAuthorizationBlock(): void {
		$closed = $this->split()['closed'];

		$lost = array_values(array_diff(self::CLOSED, $closed));

		$this->assertSame(
			[],
			$lost,
			'These schemas lost their authorization block, which makes them readable by every '
			. 'authenticated account: ' . implode(', ', $lost)
		);

	}//end testNoSchemaLosesItsAuthorizationBlock()

	/**
	 * No NEW schema ships without an authorization block.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-message-is-not-readable-by-everyone-who-can-log-in-req-mail-010
	 * @spec openspec/specs/mail-intake/spec.md#scenario-a-schema-added-later-is-not-silently-open
	 */
	public function testNoNewSchemaShipsWorldReadable(): void {
		$open = $this->split()['open'];

		$unacknowledged = array_values(array_diff($open, self::KNOWN_OPEN));

		$this->assertSame(
			[],
			$unacknowledged,
			'These schemas ship with no authorization block, so every authenticated account can '
			. 'read every object of them. Give them a block, or add them to KNOWN_OPEN with a '
			. 'reason in the pull request: ' . implode(', ', $unacknowledged)
		);

	}//end testNoNewSchemaShipsWorldReadable()

	/**
	 * The acknowledged-open list does not rot.
	 *
	 * A name left behind after its schema is closed or removed would quietly
	 * license the next schema that reuses it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-message-is-not-readable-by-everyone-who-can-log-in-req-mail-010
	 */
	public function testTheAcknowledgedOpenListIsNotStale(): void {
		$open = $this->split()['open'];

		$stale = array_values(array_diff(self::KNOWN_OPEN, $open));

		$this->assertSame(
			[],
			$stale,
			'These are listed as known-open but are not: remove them from KNOWN_OPEN. '
			. implode(', ', $stale)
		);

	}//end testTheAcknowledgedOpenListIsNotStale()

	/**
	 * The locked-down schemas still deny by EMPTY rule lists.
	 *
	 * Guards the direction `CLOSED` cannot: a block that stays present while its
	 * lists start granting. Every declared action must be an empty array.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-message-is-not-readable-by-everyone-who-can-log-in-req-mail-010
	 */
	public function testTheLockedDownSchemasStillDenyToEveryone(): void {
		$schemas = $this->schemas();
		$granting = [];

		foreach (self::DENY_ALL as $name) {
			$block = (array)(($schemas[$name]['authorization'] ?? []));
			$this->assertNotSame([], $block, "`$name` lost its authorization block entirely.");

			foreach ($block as $action => $rules) {
				if ($rules === []) {
					continue;
				}

				$granting[] = $name . '.' . $action;
			}
		}

		$this->assertSame(
			[],
			$granting,
			'These locked-down rule lists are no longer empty, so they now GRANT rather than deny: '
			. implode(', ', $granting)
		);

	}//end testTheLockedDownSchemasStillDenyToEveryone()

	/**
	 * Only administrators may create an `event` through the object API.
	 *
	 * A created `nl.conduction.peppol.outbound.requested` event makes integriq
	 * read the file its `payloadFileUri` names and send it to an access point,
	 * so whoever may create an event may make integriq send any user's file
	 * (integriq#2224). `create` is an empty list, which grants nobody but the
	 * `admin` group (the owner bypass does not apply to a create). Reading,
	 * updating and deleting stay open to signed-in accounts, as they were.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-peppol-readable-payloads-and-scoped-consumer/specs/peppol-access-point-connector/spec.md#requirement-the-access-point-receives-the-ubl-document-itself-req-008
	 */
	public function testOnlyAdministratorsMayCreateAnEvent(): void {
		$block = (array)($this->schemas()['event']['authorization'] ?? []);

		$this->assertArrayHasKey('create', $block, 'The event schema must declare who may create an event.');
		$this->assertSame([], $block['create'], 'Only administrators may create an event through the object API.');
		foreach (['read', 'update', 'delete'] as $action) {
			$this->assertSame(['authenticated'], ($block[$action] ?? null), "`event.$action` must stay open to signed-in accounts.");
		}

	}//end testOnlyAdministratorsMayCreateAnEvent()
	/**
	 * Run records are written by the engine only.
	 *
	 * `job_log`, `synchronization_run`, `execution_trace`, `flow_run` and
	 * `flow_run_log` are what an operator reads to learn what a job, a
	 * synchronization, a flow or an endpoint call did. Through the generic
	 * object API any signed-in account could create, edit or delete them
	 * (integriq#2145). Writes are admin-only now; the
	 * engine writes with `_rbac: false`. Read stays open to signed-in accounts,
	 * because the log, progress and trace screens read through it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function testRunRecordsAreWrittenByTheEngineOnly(): void {
		$schemas = $this->schemas();

		$runRecords = [
			'job_log',
			'synchronization_run',
			'synchronization_log',
			'synchronization_contract_log',
			'execution_trace',
			'flow_run',
			'flow_run_log',
		];
		foreach ($runRecords as $name) {
			$block = (array)($schemas[$name]['authorization'] ?? []);
			foreach (['create', 'update', 'delete'] as $action) {
				$this->assertSame(expected: ['admin'], actual: ($block[$action] ?? null), message: "`$name.$action` must be admin-only.");
			}

			$this->assertSame(expected: ['authenticated'], actual: ($block['read'] ?? null), message: "`$name.read` must stay open to signed-in accounts.");
		}

	}//end testRunRecordsAreWrittenByTheEngineOnly()

	/**
	 * Audit records are written by the engine only.
	 *
	 * `sync_item_dead_letter`, `fsc_call`, `promotion_audit` and
	 * `zgw_version_translation_log` record what went wrong or what was done:
	 * a failed synchronization item, a call over FSC, a configuration
	 * promotion, a ZGW version translation. Through the generic object API any
	 * signed-in account could create, edit or delete them (integriq#2145).
	 * Writes are admin-only now; the engine writes with `_rbac: false`. Read
	 * stays open to signed-in accounts, as for the run records.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-audited-manual-replay-of-a-dead-lettered-sync-item-req-dlr-009
	 */
	public function testAuditRecordsAreWrittenByTheEngineOnly(): void {
		$schemas = $this->schemas();

		foreach (['sync_item_dead_letter', 'fsc_call', 'promotion_audit', 'zgw_version_translation_log'] as $name) {
			$block = (array)($schemas[$name]['authorization'] ?? []);
			foreach (['create', 'update', 'delete'] as $action) {
				$this->assertSame(expected: ['admin'], actual: ($block[$action] ?? null), message: "`$name.$action` must be admin-only.");
			}

			$this->assertSame(expected: ['authenticated'], actual: ($block['read'] ?? null), message: "`$name.read` must stay open to signed-in accounts.");
		}

	}//end testAuditRecordsAreWrittenByTheEngineOnly()
	/**
	 * The exchange message logs are written by the engine only.
	 *
	 * `dso_message`, `iwmo_ijw_message`, `oso_message`, `rod_message`,
	 * `uwlr_eduv_message` and `verzuim_message` record each message integriq
	 * exchanged with an outside party. Through the generic object API any
	 * signed-in account could create, edit or delete them (integriq#2145).
	 * Writes are admin-only now; the adapters write with `_rbac: false`, so the
	 * inbound connection accounts need no right on them. Read stays open to
	 * signed-in accounts, as for the other audit records.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-message-is-not-readable-by-everyone-who-can-log-in-req-mail-010
	 */
	public function testExchangeMessageLogsAreWrittenByTheEngineOnly(): void {
		$schemas = $this->schemas();

		foreach (['dso_message', 'iwmo_ijw_message', 'oso_message', 'rod_message', 'uwlr_eduv_message', 'verzuim_message'] as $name) {
			$block = (array)($schemas[$name]['authorization'] ?? []);
			foreach (['create', 'update', 'delete'] as $action) {
				$this->assertSame(expected: ['admin'], actual: ($block[$action] ?? null), message: "`$name.$action` must be admin-only.");
			}

			$this->assertSame(expected: ['authenticated'], actual: ($block['read'] ?? null), message: "`$name.read` must stay open to signed-in accounts.");
		}

	}//end testExchangeMessageLogsAreWrittenByTheEngineOnly()
	/**
	 * Document generation is for administrators and the document generation group.
	 *
	 * Ruben's decision on integriq#2126: a `documentGenerationJob` carries the
	 * template, the requester and the document reference, so only the
	 * `documentgeneratie` group creates, reads and updates jobs, delete is
	 * admin-only, and the status sweep reads as the engine.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-message-is-not-readable-by-everyone-who-can-log-in-req-mail-010
	 * @spec openspec/specs/document-generation-vendor-adapter/spec.md#scenario-an-account-outside-the-group-cannot-read-a-job
	 */
	public function testDocumentGenerationIsForTheGroupOnly(): void {
		$block = (array)($this->schemas()['documentGenerationJob']['authorization'] ?? []);

		foreach (['create', 'read', 'update'] as $action) {
			$this->assertSame(expected: ['documentgeneratie'], actual: ($block[$action] ?? null), message: "`documentGenerationJob.$action` is the group's.");
		}

		$this->assertSame(expected: [], actual: ($block['delete'] ?? null), message: '`documentGenerationJob.delete` is admin-only.');
		$this->assertContains(needle: 'documentgeneratie', haystack: \OCA\Integriq\Service\Intake\IntakeGroupsInterface::ALL, message: 'the repair step creates the group');

	}//end testDocumentGenerationIsForTheGroupOnly()
}//end class

<?php

/**
 * Integriq RedactStoredCallLogHeaders repair step.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Throwable;

/**
 * Redacts the secret response headers of call records written before #2786.
 *
 * Since #2786 a call record stores its response with `Set-Cookie`,
 * `Authorization` and every token-, key- or session-named header masked, and
 * with the tokens an upstream issued in a JSON body masked. Records written
 * before that still hold the raw values, and a record kept with retention 0
 * never expires (#2844). Ruben decided on 8 Dec 2026: redact, do not purge.
 *
 * `call_log` is append-only, so OpenRegister's object API refuses the update.
 * This step rewrites the `response` column of the schema's shard table
 * directly, with the same masking the engine applies on write, and only for a
 * row whose masked response differs. Nothing else in the row changes.
 *
 * It runs once: a marker in IAppConfig is set when every row was read. A
 * failure leaves the marker unset, so the next upgrade continues; a row that
 * is already masked is left alone. Never throws.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
 */
class RedactStoredCallLogHeaders implements IRepairStep {

	/**
	 * Set when every stored call record has been read and masked.
	 */
	public const MARKER_KEY = 'call_log_headers_redacted';

	/**
	 * The register and schema slug of the call records.
	 */
	private const REGISTER_SLUG = 'integriq';

	private const SCHEMA_SLUG = 'call_log';

	/**
	 * Rows read per query.
	 */
	private const PAGE_SIZE = 500;

	/**
	 * Constructor.
	 *
	 * @param IDBConnection          $db        The database.
	 * @param IAppConfig             $appConfig Holds the run-once marker.
	 * @param SensitiveFieldRegistry $registry  The masking the engine applies on write.
	 */
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IAppConfig $appConfig,
		private readonly SensitiveFieldRegistry $registry,
	) {
	}//end __construct()

	/**
	 * Repair-step name.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function getName(): string {
		return 'Redact secret response headers in call records written before they were masked';
	}//end getName()

	/**
	 * Mask the stored responses, once.
	 *
	 * @param IOutput $output Repair output channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(AppIdentity::APP_ID, self::MARKER_KEY, false) === true) {
			return;
		}

		try {
			$table = $this->callLogTable();
			if ($table === null) {
				$output->info('Integriq: no call record table yet; nothing to redact.');
				$this->appConfig->setValueBool(AppIdentity::APP_ID, self::MARKER_KEY, true);
				return;
			}

			$redacted = $this->redactTable(table: $table);
		} catch (Throwable $e) {
			$output->warning('Integriq: could not redact stored call record headers: ' . get_class($e));
			return;
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, self::MARKER_KEY, true);
		$output->info(sprintf('Integriq: redacted the response of %d stored call record(s).', $redacted));
	}//end run()

	/**
	 * The unprefixed shard table of the call_log schema, or null when it does not exist.
	 *
	 * @return string|null
	 */
	private function callLogTable(): ?string {
		$row = $this->db->executeQuery(
			'SELECT r.id AS register_id, s.id AS schema_id'
			. ' FROM `*PREFIX*openregister_registers` r, `*PREFIX*openregister_schemas` s'
			. ' WHERE r.slug = ? AND s.slug = ? AND s.application = ?',
			[self::REGISTER_SLUG, self::SCHEMA_SLUG, self::REGISTER_SLUG]
		)->fetch();
		if (is_array($row) === false) {
			return null;
		}

		$table = 'openregister_table_' . (int)($row['register_id'] ?? 0) . '_' . (int)($row['schema_id'] ?? 0);
		if (preg_match('/^openregister_table_[1-9][0-9]*_[1-9][0-9]*$/', $table) !== 1) {
			return null;
		}

		if ($this->db->tableExists($table) === false) {
			return null;
		}

		return $table;
	}//end callLogTable()

	/**
	 * Walk the table by `_id` and rewrite every response the masking changes.
	 *
	 * @param string $table The unprefixed shard table.
	 *
	 * @return int How many rows were rewritten.
	 */
	private function redactTable(string $table): int {
		$redacted = 0;
		$lastId = 0;
		do {
			$rows = $this->db->executeQuery(
				'SELECT `_id`, `response` FROM `*PREFIX*' . $table . '` WHERE `_id` > ? ORDER BY `_id` ASC LIMIT ' . self::PAGE_SIZE,
				[(string)$lastId],
				[IQueryBuilder::PARAM_INT]
			)->fetchAll();

			foreach ($rows as $row) {
				$lastId = max($lastId, (int)($row['_id'] ?? 0));
				$masked = $this->maskedResponse(stored: ($row['response'] ?? null));
				if ($masked === null) {
					continue;
				}

				$this->db->executeStatement(
					'UPDATE `*PREFIX*' . $table . '` SET `response` = ? WHERE `_id` = ?',
					[$masked, (string)$row['_id']],
					[IQueryBuilder::PARAM_STR, IQueryBuilder::PARAM_INT]
				);
				$redacted++;
			}
			$fullPage = (count($rows) === self::PAGE_SIZE);
		} while ($fullPage === true);

		return $redacted;
	}//end redactTable()

	/**
	 * The stored response masked as the engine masks it on write, or null when nothing changes.
	 *
	 * @param mixed $stored The `response` column as stored (JSON text).
	 *
	 * @return string|null The masked response as JSON, or null to leave the row alone.
	 */
	private function maskedResponse(mixed $stored): ?string {
		if (is_string($stored) === false || $stored === '') {
			return null;
		}

		$response = json_decode($stored, true);
		if (is_array($response) === false) {
			return null;
		}

		$masked = $this->maskedParts(response: $response);
		if ($masked === $response) {
			return null;
		}

		$encoded = json_encode($masked);
		if ($encoded === false) {
			return null;
		}

		return $encoded;
	}//end maskedResponse()

	/**
	 * A decoded response with its headers and, when UTF-8, its body masked.
	 *
	 * @param array<string, mixed> $response The decoded response.
	 *
	 * @return array<string, mixed>
	 */
	private function maskedParts(array $response): array {
		$masked = $response;
		if (is_array($masked['headers'] ?? null) === true) {
			$masked['headers'] = $this->registry->redactHeaders(headers: $masked['headers']);
		}

		if (is_string($masked['body'] ?? null) === true && ($masked['encoding'] ?? 'UTF-8') === 'UTF-8') {
			$masked['body'] = $this->registry->redactIssuedTokensInJson(body: $masked['body']);
		}

		return $masked;
	}//end maskedParts()
}//end class

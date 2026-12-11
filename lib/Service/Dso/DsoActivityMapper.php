<?php

/**
 * Integriq DSO Activity Mapper.
 *
 * Maps the activiteiten of one DSO verzoek to case types and decides the
 * samenloop strategy (REQ-DSO-010, REQ-DSO-011). The table is the
 * `dso_activity_mapping` rows an administrator keeps in OpenRegister, read
 * once per verzoek through {@see DsoActivityTable} (change
 * dso-activity-mapping-table). There is no built-in table: no public static
 * list of DSO activity identifiers exists to ship one (design.md, Research).
 *
 * Intake calls {@see self::mapRequest()} from
 * {@see \OCA\Integriq\Service\DsoIngestService::ingest()}, so every
 * `dso_verzoek` records its case types and samenloop strategy.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Dso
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
 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/specs/dso-omgevingsloket/spec.md#requirement-activiteiten-to-zaaktype-mapping-req-dso-010
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Dso;

/**
 * Maps DSO activiteiten to case types and decides the samenloop strategy.
 *
 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/specs/dso-omgevingsloket/spec.md#requirement-activiteiten-to-zaaktype-mapping-req-dso-010
 */
class DsoActivityMapper {

	/**
	 * The identifiers tried per activiteit, most specific first (design D2).
	 *
	 * Each entry is [where the identifier sits, the identifier, the index it is looked up in].
	 *
	 * @var array<int, array{0: string|null, 1: string, 2: string}>
	 */
	private const MATCH_ORDER = [
		['underlying', 'imowId', 'imowId'],
		['underlying', 'activityId', 'activityId'],
		[null, 'imowId', 'imowId'],
		[null, 'activityId', 'activityId'],
	];

	/**
	 * Decides the samenloop strategy of a verzoek.
	 *
	 * @var DsoSamenloop
	 */
	private readonly DsoSamenloop $samenloop;

	/**
	 * Constructor.
	 *
	 * @param DsoActivityTable $table Reads the administrator's mapping rows.
	 */
	public function __construct(
		private readonly DsoActivityTable $table,
	) {
		$this->samenloop = new DsoSamenloop();

	}//end __construct()

	/**
	 * Map one parsed verzoek's activiteiten into the fields intake stores on
	 * the `dso_verzoek` object.
	 *
	 * The active rows are read once. Each activiteit keeps its STAM
	 * identifiers. A mapped one gains its case types, each with its
	 * department, the samenloop strategy of its row, the row's uuid and the
	 * identifier it matched on. `mappedCaseTypes` lists each case type
	 * reference once. `samenloopStrategy` is set only when at least one
	 * activiteit is mapped. `activityUnmapped` flags the verzoek for triage.
	 *
	 * @param array $activiteiten The parsed activiteiten ({@see \OCA\Integriq\Service\DSOParserService::parseRequest()}).
	 *
	 * @return array<string, mixed> The `mappedActivities`, `mappedCaseTypes`, `activityUnmapped`
	 *                              and, when anything is mapped, `samenloopStrategy` fields.
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-3.1
	 */
	public function mapRequest(array $activiteiten): array {
		$index = $this->index(rows: $this->table->activeRows());

		$entries     = [];
		$matchedRows = [];
		foreach ($activiteiten as $activity) {
			if (is_array($activity) === false) {
				continue;
			}

			$mapped    = $this->mappedEntry(activity: $activity, index: $index);
			$entries[] = $mapped['entry'];
			if ($mapped['row'] !== null) {
				$matchedRows[] = $mapped['row'];
			}
		}

		$fields = [
			'mappedActivities' => $entries,
			'mappedCaseTypes' => self::caseTypeReferences(entries: $entries),
			'activityUnmapped' => self::anyUnmapped(entries: $entries),
		];
		if (count($matchedRows) > 0) {
			$fields['samenloopStrategy'] = $this->samenloop->decide(rows: $matchedRows);
		}

		return $fields;

	}//end mapRequest()

	/**
	 * One activiteit's entry: its identifiers and, when a row matches, its mapping.
	 *
	 * @param array<string, mixed>                               $activity The activiteit.
	 * @param array<string, array<string, array<string, mixed>>> $index    The rows by key.
	 *
	 * @return array{entry: array<string, mixed>, row: array<string, mixed>|null} The entry and the matched row.
	 */
	private function mappedEntry(array $activity, array $index): array {
		$entry = $this->identifiers(activity: $activity);
		$match = $this->match(activity: $activity, index: $index);
		if ($match === null) {
			$entry['mapped'] = false;
			return ['entry' => $entry, 'row' => null];
		}

		[$row, $matchedOn] = $match;
		$entry['mapped']            = true;
		$entry['matchedOn']         = $matchedOn;
		$entry['mappingRow']        = (string)$row['id'];
		$entry['caseTypes']         = $this->caseTypes(row: $row);
		$entry['samenloopStrategy'] = $this->samenloop->rowStrategy(row: $row);

		return ['entry' => $entry, 'row' => $row];

	}//end mappedEntry()

	/**
	 * Every case type reference of the mapped entries, once, in first-seen order.
	 *
	 * @param array<int, array<string, mixed>> $entries The entries.
	 *
	 * @return array<int, string> The references.
	 */
	private static function caseTypeReferences(array $entries): array {
		$caseTypes = [];
		foreach ($entries as $entry) {
			foreach (($entry['caseTypes'] ?? []) as $caseType) {
				$caseTypes[$caseType['reference']] = true;
			}
		}

		return array_map('strval', array_keys($caseTypes));

	}//end caseTypeReferences()

	/**
	 * Whether any activiteit stayed unmapped.
	 *
	 * @param array<int, array<string, mixed>> $entries The entries.
	 *
	 * @return bool True when one is unmapped.
	 */
	private static function anyUnmapped(array $entries): bool {
		foreach ($entries as $entry) {
			if ($entry['mapped'] === false) {
				return true;
			}
		}

		return false;

	}//end anyUnmapped()

	/**
	 * Whether an activiteit, in the parser's shape, matches one of the active rows.
	 *
	 * Used by the unmapped list to drop activities a row was added for after
	 * the verzoek arrived.
	 *
	 * @param array<string, mixed>                    $activity The activiteit.
	 * @param array<string, array<string, mixed>>|null $index   A prepared {@see self::index()}, or null to read the table.
	 *
	 * @return bool True when a row matches.
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/specs/dso-omgevingsloket/spec.md#requirement-administrators-maintain-the-activity-table-on-the-admin-settings-page-req-dso-012
	 */
	public function isMapped(array $activity, ?array $index = null): bool {
		if ($index === null) {
			$index = $this->index(rows: $this->table->activeRows());
		}

		return $this->match(activity: $activity, index: $index) !== null;

	}//end isMapped()

	/**
	 * Index the active rows by imowId and by activityId. The first row wins.
	 *
	 * @param array<int, array<string, mixed>> $rows The active rows.
	 *
	 * @return array<string, array<string, array<string, mixed>>> The rows under `imowId` and `activityId`.
	 *
	 * @spec openspec/changes/archive/2026-12-07-dso-activity-mapping-table/tasks.md#task-3.1
	 */
	public function index(array $rows): array {
		$index = ['imowId' => [], 'activityId' => []];
		foreach ($rows as $row) {
			foreach (['imowId', 'activityId'] as $key) {
				$value = trim((string)($row[$key] ?? ''));
				if ($value !== '' && isset($index[$key][$value]) === false) {
					$index[$key][$value] = $row;
				}
			}
		}

		return $index;

	}//end index()

	/**
	 * The first row that matches, in the order of design D2, with what it matched on.
	 *
	 * @param array<string, mixed>                               $activity The activiteit.
	 * @param array<string, array<string, array<string, mixed>>> $index    The rows by key.
	 *
	 * @return array{0: array<string, mixed>, 1: string}|null The row and the identifier path, or null.
	 */
	private function match(array $activity, array $index): ?array {
		foreach (self::MATCH_ORDER as [$where, $key, $indexKey]) {
			$source = $activity;
			if ($where !== null) {
				$source = $activity[$where] ?? null;
			}

			if (is_array($source) === false) {
				continue;
			}

			$value = trim((string)($source[$key] ?? ''));
			if ($value !== '' && isset($index[$indexKey][$value]) === true) {
				$path = $key;
				if ($where !== null) {
					$path = $where . '.' . $key;
				}

				return [$index[$indexKey][$value], $path];
			}
		}

		return null;

	}//end match()

	/**
	 * The STAM identifiers of an activiteit, without the empty ones.
	 *
	 * @param array<string, mixed> $activity The activiteit.
	 *
	 * @return array<string, mixed> `imowId`, `activityId`, `activityName`, `volgnr` and `underlying`, when set.
	 */
	private function identifiers(array $activity): array {
		$entry = $this->identifierFields(source: $activity, keys: ['imowId', 'activityId', 'activityName', 'volgnr']);
		if (is_array($activity['underlying'] ?? null) === true) {
			$underlying = $this->identifierFields(
				source: $activity['underlying'],
				keys: ['imowId', 'activityId', 'activityName']
			);
			if ($underlying !== []) {
				$entry['underlying'] = $underlying;
			}
		}

		return $entry;

	}//end identifiers()

	/**
	 * The named scalar fields of a source, as strings, without the empty ones.
	 *
	 * @param array<string, mixed> $source The source.
	 * @param array<int, string>   $keys   The fields.
	 *
	 * @return array<string, string> The fields that are set.
	 */
	private function identifierFields(array $source, array $keys): array {
		$fields = [];
		foreach ($keys as $key) {
			$value = ($source[$key] ?? null);
			if (is_scalar($value) === true && trim((string)$value) !== '') {
				$fields[$key] = trim((string)$value);
			}
		}

		return $fields;

	}//end identifierFields()

	/**
	 * The case types of a row, each with a reference and, when set, a title and department.
	 *
	 * @param array<string, mixed> $row The row.
	 *
	 * @return array<int, array{reference: string, title?: string, department?: string}> The case types.
	 */
	private function caseTypes(array $row): array {
		$caseTypes = [];
		foreach ((array)($row['caseTypes'] ?? []) as $caseType) {
			if (is_array($caseType) === false || trim((string)($caseType['reference'] ?? '')) === '') {
				continue;
			}

			$caseTypes[] = (['reference' => trim((string)$caseType['reference'])] + $this->identifierFields(
				source: $caseType,
				keys: ['title', 'department', 'variant']
			));
		}

		return $caseTypes;

	}//end caseTypes()
}//end class

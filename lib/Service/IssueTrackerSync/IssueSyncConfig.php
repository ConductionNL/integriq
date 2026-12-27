<?php

/**
 * The issue-tracker sync configuration: scope, case types, users and dry run.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * The administrator's `issueTrackerSync` configuration (REQ-ITS-001), read from one JSON
 * app-config value. Everything that decides whether and where an issue lands lives here, so the
 * inbound and outbound legs share one reading of it.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
 */
final class IssueSyncConfig {

	/**
	 * The app-config key holding the JSON configuration.
	 */
	public const APP_CONFIG_KEY = 'issue_tracker_sync';

	/**
	 * The register the cases live in.
	 */
	public const DEFAULT_REGISTER = 'dossiq';

	/**
	 * The schema of a case.
	 */
	public const DEFAULT_SCHEMA = 'case';

	/**
	 * The keys fromArray() passes to the constructor as given.
	 *
	 * @var array<int, string>
	 */
	private const AS_GIVEN = ['defaultCaseType', 'dryRun', 'credentialId', 'backfillClosed', 'statusMap', 'privateOwner', 'inboundStatusMap'];

	/**
	 * The adapter id, `github`.
	 *
	 * @var string
	 */
	public readonly string $adapter;

	/**
	 * The repositories in scope, `owner/name`, lower case.
	 *
	 * @var list<string>
	 */
	public readonly array $repositories;

	/**
	 * labelCaseTypes.
	 *
	 * @var array
	 */
	public readonly array $labelCaseTypes;

	/**
	 * The case type for an issue no label maps, null to skip it.
	 *
	 * @var string|null
	 */
	public readonly ?string $defaultCaseType;

	/**
	 * userMap.
	 *
	 * @var array
	 */
	public readonly array $userMap;

	/**
	 * True to plan writes without making them.
	 *
	 * @var bool
	 */
	public readonly bool $dryRun;

	/**
	 * The register the cases live in.
	 *
	 * @var string
	 */
	public readonly string $register;

	/**
	 * The schema of a case.
	 *
	 * @var string
	 */
	public readonly string $schema;

	/**
	 * propertyDefinitions.
	 *
	 * @var array
	 */
	public readonly array $propertyDefinitions;

	/**
	 * The credential broker id of the GitHub App credential, null when none is set.
	 *
	 * @var string|null
	 */
	public readonly ?string $credentialId;

	/**
	 * True to backfill closed issues as well on a repository's first poll.
	 *
	 * @var bool
	 */
	public readonly bool $backfillClosed;

	/**
	 * Case status to issue state: `state` (open or closed) and, for closed, `state_reason`.
	 *
	 * @var array<string, array{state: string, state_reason?: string}>
	 */
	public readonly array $statusMap;

	/**
	 * The owner of the private repositories a `private:<repo>` publish target names, null when none is set.
	 *
	 * @var string|null
	 */
	public readonly ?string $privateOwner;

	/**
	 * Inbound: per case type uuid, an issue label (lower case) or state (`open`, `closed`) to a case status name.
	 *
	 * @var array<string, array<string, string>>
	 */
	public readonly array $inboundStatusMap;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $values The fields, keyed by property name; a missing one takes its default.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function __construct(array $values) {
		$this->adapter             = (string) ($values['adapter'] ?? '');
		$this->repositories        = (array) ($values['repositories'] ?? []);
		$this->labelCaseTypes      = (array) ($values['labelCaseTypes'] ?? []);
		$this->defaultCaseType     = self::text(value: ($values['defaultCaseType'] ?? null));
		$this->userMap             = (array) ($values['userMap'] ?? []);
		$this->dryRun              = (($values['dryRun'] ?? false) === true);
		$this->register            = (string) ($values['register'] ?? self::DEFAULT_REGISTER);
		$this->schema              = (string) ($values['schema'] ?? self::DEFAULT_SCHEMA);
		$this->propertyDefinitions = (array) ($values['propertyDefinitions'] ?? []);
		$this->credentialId        = self::text(value: ($values['credentialId'] ?? null));
		$this->backfillClosed      = (($values['backfillClosed'] ?? false) === true);
		$this->privateOwner        = self::text(value: ($values['privateOwner'] ?? null));
		$this->initialiseStatusMaps(values: $values);
	}//end __construct()

	/**
	 * Set both status maps: outbound (case status to issue state) and inbound (issue to case status).
	 *
	 * @param array<string, mixed> $values The constructor's fields.
	 *
	 * @return void
	 */
	private function initialiseStatusMaps(array $values): void {
		$this->statusMap        = self::states(value: ($values['statusMap'] ?? []));
		$this->inboundStatusMap = self::inboundStates(value: ($values['inboundStatusMap'] ?? []));
	}//end initialiseStatusMaps()

	/**
	 * Read the configuration from its stored JSON. A missing or broken value is an empty scope,
	 * so nothing syncs until an administrator says what may.
	 *
	 * @param string $json The stored JSON.
	 *
	 * @return self
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public static function fromJson(string $json): self {
		$data = json_decode($json, true);
		if (is_array($data) === false) {
			$data = [];
		}

		return self::fromArray(data: $data);
	}//end fromJson()

	/**
	 * Read the configuration from its decoded form.
	 *
	 * @param array<string, mixed> $data The decoded configuration.
	 *
	 * @return self
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public static function fromArray(array $data): self {
		$asGiven = array_intersect_key($data, array_flip(self::AS_GIVEN));

		return new self(
			values: $asGiven + [
				'adapter' => (self::text(value: ($data['adapter'] ?? null)) ?? 'github'),
				'repositories' => array_values(self::lowerKeys(map: array_flip(self::strings(value: ($data['repositories'] ?? []))))),
				'labelCaseTypes' => self::lowerMap(value: ($data['labelCaseTypes'] ?? [])),
				'userMap' => self::lowerMap(value: ($data['userMap'] ?? [])),
				'register' => (self::text(value: ($data['register'] ?? null)) ?? self::DEFAULT_REGISTER),
				'schema' => (self::text(value: ($data['schema'] ?? null)) ?? self::DEFAULT_SCHEMA),
				'propertyDefinitions' => self::stringMap(value: ($data['propertyDefinitions'] ?? [])),
			]
		);
	}//end fromArray()

	/**
	 * The issue state for a case status, or null when the status has no mapping (REQ-ITS-005).
	 *
	 * @param string $status The case status.
	 *
	 * @return array{state: string, state_reason?: string}|null The state, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function stateFor(string $status): ?array {
		return ($this->statusMap[$status] ?? null);
	}//end stateFor()

	/**
	 * Keep the status map entries with a valid state: open, or closed with an optional reason.
	 *
	 * @param mixed $value The configured map.
	 *
	 * @return array<string, array{state: string, state_reason?: string}> The map.
	 */
	private static function states(mixed $value): array {
		$result = [];
		foreach ((array) $value as $status => $target) {
			$state = self::text(value: (((array) $target)['state'] ?? null));
			if (is_string($status) === true && in_array($state, ['open', 'closed'], true) === true) {
				$result[$status] = self::withReason(state: (string) $state, target: (array) $target);
			}
		}

		return $result;
	}//end states()

	/**
	 * A state with its reason when one is configured; GitHub takes completed, not_planned or reopened.
	 *
	 * @param string       $state  The state.
	 * @param array<mixed> $target The configured entry.
	 *
	 * @return array{state: string, state_reason?: string} The state.
	 */
	private static function withReason(string $state, array $target): array {
		$reason = self::text(value: ($target['state_reason'] ?? null));
		if (in_array($reason, ['completed', 'not_planned', 'reopened'], true) === false) {
			return ['state' => $state];
		}

		return ['state' => $state, 'state_reason' => (string) $reason];
	}//end withReason()

	/**
	 * The case status an issue lands in: the first of its labels the case type maps, else its state, else null.
	 *
	 * @param string                                             $caseType The case type uuid.
	 * @param array{labels?: array<int, string>, state?: string} $issue    The issue's labels and state (`open`, `closed`).
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
	 */
	public function statusFor(string $caseType, array $issue): ?string {
		$map = ($this->inboundStatusMap[$caseType] ?? []);
		foreach ((array) ($issue['labels'] ?? []) as $label) {
			if (isset($map['label:'.strtolower((string) $label)]) === true) {
				return $map['label:'.strtolower((string) $label)];
			}
		}

		return ($map['state:'.strtolower((string) ($issue['state'] ?? ''))] ?? null);
	}//end statusFor()

	/**
	 * The inbound status map: per case type, `label:<name>` and `state:<open|closed>` keys onto a status name.
	 *
	 * @param mixed $value The configured map.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function inboundStates(mixed $value): array {
		$result = [];
		foreach ((array) $value as $caseType => $map) {
			$entries = self::inboundEntries(map: $map);
			if (is_string($caseType) === true && $caseType !== '' && $entries !== []) {
				$result[$caseType] = $entries;
			}
		}

		return $result;
	}//end inboundStates()

	/**
	 * The valid entries of one case type's inbound map, keys in lower case and statuses trimmed.
	 *
	 * @param mixed $map The case type's configured map.
	 *
	 * @return array<string, string>
	 */
	private static function inboundEntries(mixed $map): array {
		$entries = [];
		foreach ((array) $map as $key => $status) {
			$key = strtolower((string) $key);
			if (self::isInboundKey(key: $key) === true && is_string($status) === true && trim($status) !== '') {
				$entries[$key] = trim($status);
			}
		}

		return $entries;
	}//end inboundEntries()

	/**
	 * Whether a key of the inbound map names a label or one of the two issue states.
	 *
	 * @param string $key The lower-cased key.
	 *
	 * @return boolean
	 */
	private static function isInboundKey(string $key): bool {
		return str_starts_with($key, 'label:') === true || in_array($key, ['state:open', 'state:closed'], true) === true;
	}//end isInboundKey()

	/**
	 * Whether a repository is in scope. Matching ignores case, as GitHub does.
	 *
	 * @param string $repository The repository, `owner/name`.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function inScope(string $repository): bool {
		return in_array(strtolower($repository), $this->repositories, true);
	}//end inScope()

	/**
	 * The case type for an issue's labels: the first label with a mapping, else the default.
	 *
	 * @param list<string> $labels The issue's labels.
	 *
	 * @return string|null The case type identifier, or null when the issue is skipped.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function caseTypeFor(array $labels): ?string {
		foreach ($labels as $label) {
			$key = strtolower((string) $label);
			if (isset($this->labelCaseTypes[$key]) === true) {
				return $this->labelCaseTypes[$key];
			}
		}

		return $this->defaultCaseType;
	}//end caseTypeFor()

	/**
	 * The Nextcloud user for a GitHub login or e-mail address.
	 *
	 * @param string $login The login or e-mail address.
	 *
	 * @return string|null The user id, or null when the login is unmapped.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function userFor(string $login): ?string {
		return ($this->userMap[strtolower($login)] ?? null);
	}//end userFor()

	/**
	 * A trimmed, non-empty string, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null
	 */
	private static function text(mixed $value): ?string {
		if (is_string($value) === false || trim($value) === '') {
			return null;
		}

		return trim($value);
	}//end text()

	/**
	 * The non-empty strings of a list.
	 *
	 * @param mixed $value The list.
	 *
	 * @return list<string>
	 */
	private static function strings(mixed $value): array {
		if (is_array($value) === false) {
			return [];
		}

		$result = [];
		foreach ($value as $item) {
			$text = self::text(value: $item);
			if ($text !== null) {
				$result[] = $text;
			}
		}

		return $result;
	}//end strings()

	/**
	 * A map's keys in lower case, as the values of a list.
	 *
	 * @param array<string, int> $map The map.
	 *
	 * @return array<string, string>
	 */
	private static function lowerKeys(array $map): array {
		$result = [];
		foreach (array_keys($map) as $key) {
			$result[strtolower((string) $key)] = strtolower((string) $key);
		}

		return $result;
	}//end lowerKeys()

	/**
	 * A string-to-string map with lower-case keys; other entries are dropped.
	 *
	 * @param mixed $value The map.
	 *
	 * @return array<string, string>
	 */
	private static function lowerMap(mixed $value): array {
		return self::pairs(value: $value, lower: true);
	}//end lowerMap()

	/**
	 * A string-to-string map with its keys as given; other entries are dropped.
	 *
	 * @param mixed $value The map.
	 *
	 * @return array<string, string>
	 */
	private static function stringMap(mixed $value): array {
		return self::pairs(value: $value, lower: false);
	}//end stringMap()

	/**
	 * The string-to-string entries of a map, keys trimmed and lower-cased when asked.
	 *
	 * @param mixed $value The map.
	 * @param bool  $lower True to trim and lower-case the keys.
	 *
	 * @return array<string, string>
	 */
	private static function pairs(mixed $value, bool $lower): array {
		$result = [];
		foreach ((array) $value as $key => $target) {
			$name = self::mapKey(key: $key, lower: $lower);
			$text = self::text(value: $target);
			if ($name !== null && $text !== null) {
				$result[$name] = $text;
			}
		}

		return $result;
	}//end pairs()

	/**
	 * A usable map key, or null.
	 *
	 * @param mixed $key   The key.
	 * @param bool  $lower True to trim and lower-case it.
	 *
	 * @return string|null
	 */
	private static function mapKey(mixed $key, bool $lower): ?string {
		if (is_string($key) === false) {
			return null;
		}

		if ($lower === true) {
			$key = strtolower(trim($key));
		}

		if ($key === '') {
			return null;
		}

		return $key;
	}//end mapKey()
}//end class

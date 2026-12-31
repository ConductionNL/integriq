<?php

/**
 * The fields a synchronization contract records besides its identity and hashes.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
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

namespace OCA\Integriq\Flow;

use OCP\IL10N;

/**
 * Used by contract-commit: the `lastError` and `lastErrorAt` of an item an
 * earlier step failed on or refused (`_rejected`), and the `note` and `fieldHashes` of a written one,
 * whose error it clears.
 *
 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate reads the configured paths, as in the other contract steps
 */
final class ContractRecordFields {

	/**
	 * The longest `lastError` a contract stores; a longer message is cut.
	 *
	 * @var int
	 */
	private const MAX_ERROR_LENGTH = 1000;

	/**
	 * The outcomes whose item was meant to be written.
	 *
	 * @var list<string>
	 */
	private const WRITE_OUTCOMES = ['create', 'update'];

	/**
	 * Where contract-merge leaves the field hashes both sides agreed on.
	 *
	 * @var string
	 */
	private const MERGE_FIELD_HASHES = '_merge.fieldHashes';

	/**
	 * The contract fields that link to the origin record, each with the setting naming its dot-path.
	 *
	 * @var array<string, string>
	 */
	public const ORIGIN_LINK_POSITIONS = ['originKey' => 'originKeyPosition', 'originUrl' => 'originUrlPosition'];

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Translates the fallback error message.
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The contract update that records an item's upstream failure, or null when there is none to record.
	 *
	 * Only the identity and the error are written: no origin or target hash,
	 * so the next run never mistakes the failed record for an unchanged one.
	 *
	 * @param array<string, mixed> $decision The item's decision block.
	 * @param array<string, mixed> $json     The item.
	 * @param string               $outcome  The decided outcome.
	 * @param array<string, mixed> $settings The page settings (`reference`, `now`).
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	public function errorPayload(array $decision, array $json, string $outcome, array $settings): ?array {
		$message = $this->failureMessage(json: $json);
		$uuid = trim((string)($decision['contractUuid'] ?? ''));
		if ($message === null || $uuid === '' || in_array($outcome, self::WRITE_OUTCOMES, true) === false) {
			return null;
		}

		$payload = [
			'uuid' => $uuid,
			'synchronizationId' => $settings['reference'],
			'originId' => ($decision['originId'] ?? null),
			'lastError' => mb_substr($message, 0, self::MAX_ERROR_LENGTH),
			'lastErrorAt' => $settings['now'],
			'sourceLastChecked' => $settings['now'],
		];

		$targetId = trim((string)($decision['targetId'] ?? ''));
		if ($targetId !== '') {
			$payload['targetId'] = $targetId;
		}

		return $payload;
	}//end errorPayload()

	/**
	 * Why an item was not written: an earlier step's failure, or a refusal; null when it was neither.
	 *
	 * @param array<string, mixed> $json The item.
	 *
	 * @return string|null The message.
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-refused-item-reaches-the-contracts-last-error-req-fng-004
	 */
	private function failureMessage(array $json): ?string {
		$error = ($json[FlowNodeSupport::ERROR_KEY] ?? null);
		if (is_array($error) === true) {
			$message = trim((string)($error['message'] ?? ''));
			if ($message === '') {
				return $this->l10n->t('The write failed without a message.');
			}

			return $message;
		}

		$rejection = FlowNodeSupport::rejectionOf(mapped: $json);
		if ($rejection === null) {
			return null;
		}

		if ($rejection['reason'] === '') {
			return $this->l10n->t('Rejected without a reason.');
		}

		return $this->l10n->t('Rejected: %1$s', [$rejection['reason']]);
	}//end failureMessage()

	/**
	 * What a committed contract carries besides its identity and hashes: the
	 * error cleared, and the note and field hashes when the item has them.
	 *
	 * @param array<string, mixed> $decision The item's decision block.
	 * @param array<string, mixed> $json     The item.
	 * @param array<string, mixed> $settings The page settings (`notePosition`, `fieldHashesPosition`,
	 *                                       `originKeyPosition`, `originUrlPosition`).
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/source-sync-generics/specs/flow-sync-steps/spec.md#requirement-a-contract-records-the-last-error-and-a-field-merge-base-req-fss-005
	 */
	public function extras(array $decision, array $json, array $settings): array {
		$extras = ['lastError' => null, 'lastErrorAt' => null];

		$note = ($decision['note'] ?? null);
		if ($settings['notePosition'] !== '') {
			$note = FlowTemplate::lookup(path: $settings['notePosition'], json: $json);
		}

		if (is_scalar($note) === true && trim((string)$note) !== '') {
			$extras['note'] = trim((string)$note);
		}

		// The merge step's result wins over the stored base the decision carries.
		$fieldHashesPath = $settings['fieldHashesPosition'];
		if ($fieldHashesPath === '') {
			$fieldHashesPath = self::MERGE_FIELD_HASHES;
		}

		$fieldHashes = FlowTemplate::lookup(path: $fieldHashesPath, json: $json);
		if (is_array($fieldHashes) === false || $fieldHashes === []) {
			$fieldHashes = ($decision['fieldHashes'] ?? null);
		}

		if (is_array($fieldHashes) === true && $fieldHashes !== []) {
			$extras['fieldHashes'] = $fieldHashes;
		}

		return $extras + self::originLink(stored: $decision, read: self::readOriginPaths(json: $json, settings: $settings));
	}//end extras()

	/**
	 * The origin-path settings of a step, trimmed, empty when not set.
	 *
	 * @param array<string, mixed> $config The step's configuration.
	 *
	 * @return array<string, string> `originKeyPosition` and `originUrlPosition`.
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public static function originPathSettings(array $config): array {
		$paths = [];
		foreach (self::ORIGIN_LINK_POSITIONS as $setting) {
			$paths[$setting] = trim((string)($config[$setting] ?? ''));
		}

		return $paths;
	}//end originPathSettings()

	/**
	 * The origin key and URL a stored contract holds, for the decision to hand on.
	 *
	 * @param array<string, mixed> $contract The contract payload.
	 *
	 * @return array<string, string> The non-empty ones.
	 *
	 * @spec openspec/changes/contract-origin-key-url/specs/flow-sync-steps/spec.md#requirement-a-contract-keeps-the-origin-records-key-and-url-req-fss-008
	 */
	public static function storedOriginLink(array $contract): array {
		return self::originLink(stored: $contract, read: []);
	}//end storedOriginLink()

	/**
	 * What the configured origin paths read on an item, null where a path is unset or reads nothing.
	 *
	 * @param array<string, mixed> $json     The item.
	 * @param array<string, mixed> $settings The page settings (`originKeyPosition`, `originUrlPosition`).
	 *
	 * @return array<string, string|null>
	 */
	private static function readOriginPaths(array $json, array $settings): array {
		$read = [];
		foreach (self::ORIGIN_LINK_POSITIONS as $field => $setting) {
			$path = (string)($settings[$setting] ?? '');
			$read[$field] = null;
			if ($path !== '') {
				$read[$field] = self::text(value: FlowTemplate::lookup(path: $path, json: $json));
			}
		}

		return $read;
	}//end readOriginPaths()

	/**
	 * The origin key and URL to store: what the paths read, else what the contract already holds.
	 *
	 * A path that reads nothing keeps the stored value, so a run that cannot
	 * read the key never erases it.
	 *
	 * @param array<string, mixed>       $stored The decision, carrying the stored values.
	 * @param array<string, string|null> $read   What the paths read.
	 *
	 * @return array<string, string>
	 */
	private static function originLink(array $stored, array $read): array {
		$link = [];
		foreach (array_keys(self::ORIGIN_LINK_POSITIONS) as $field) {
			$value = ($read[$field] ?? self::text(value: ($stored[$field] ?? null)));
			if ($value !== null) {
				$link[$field] = $value;
			}
		}

		return $link;
	}//end originLink()

	/**
	 * A non-empty scalar, trimmed; null otherwise.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null
	 */
	private static function text(mixed $value): ?string {
		$text = null;
		if (is_scalar($value) === true && trim((string)$value) !== '') {
			$text = trim((string)$value);
		}

		return $text;
	}//end text()
}//end class

<?php

/**
 * Which detectors the outbound content guard runs and how, as configuration.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OutboundContentGuard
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

namespace OCA\Integriq\Service\OutboundContentGuard;

use InvalidArgumentException;

/**
 * The default profile runs every detector and keeps every finding type, which is what the
 * publish check uses. A flow step narrows it: the detectors to run, the finding types to
 * keep, the types whose value is redacted at every place it occurs once one occurrence
 * qualifies, and the person-context words that make a date personal.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
 */
final class ScrubProfile {

	/**
	 * The detector names, in the order they run.
	 *
	 * @var list<string>
	 */
	public const DETECTORS = ['keyMaterial', 'secret', 'personalData', 'denylist'];

	/**
	 * A profile.
	 *
	 * @param list<string>      $detectors       The detectors to run, by name.
	 * @param list<string>|null $types           The finding types kept; null keeps every type.
	 * @param list<string>      $everyOccurrence Types whose value, once found, is redacted wherever it occurs.
	 * @param list<string>|null $personContext   The person-context words; null for the detector's own.
	 *
	 * @throws InvalidArgumentException When a detector name is unknown.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function __construct(
		public readonly array $detectors=self::DETECTORS,
		public readonly ?array $types=null,
		public readonly array $everyOccurrence=[],
		public readonly ?array $personContext=null,
	) {
		$unknown = array_diff($detectors, self::DETECTORS);
		if ($unknown !== []) {
			throw new InvalidArgumentException(
				sprintf('Unknown detector "%s"; known: %s.', implode('", "', $unknown), implode(', ', self::DETECTORS))
			);
		}
	}//end __construct()

	/**
	 * A profile from a flow step's configuration: `detectors`, `types`, `everyOccurrence`, `personContext`.
	 *
	 * @param array<string, mixed> $config The configuration; a missing key takes the default.
	 *
	 * @return self
	 *
	 * @throws InvalidArgumentException When a key is not a list of strings or a detector is unknown.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public static function fromConfig(array $config): self {
		return new self(
			detectors: (self::strings(config: $config, key: 'detectors') ?? self::DETECTORS),
			types: self::strings(config: $config, key: 'types'),
			everyOccurrence: (self::strings(config: $config, key: 'everyOccurrence') ?? []),
			personContext: self::strings(config: $config, key: 'personContext'),
		);
	}//end fromConfig()

	/**
	 * Whether a finding type is kept.
	 *
	 * @param string $type The finding type.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function keeps(string $type): bool {
		return $this->types === null || in_array($type, $this->types, true) === true;
	}//end keeps()

	/**
	 * A list of strings from the configuration, or null when the key is absent.
	 *
	 * @param array<string, mixed> $config The configuration.
	 * @param string               $key    The key.
	 *
	 * @return list<string>|null
	 *
	 * @throws InvalidArgumentException When the value is not a list of strings.
	 */
	private static function strings(array $config, string $key): ?array {
		if (array_key_exists($key, $config) === false || $config[$key] === null) {
			return null;
		}

		$value = $config[$key];
		if (is_array($value) === false || array_is_list($value) === false || count(array_filter($value, 'is_string')) !== count($value)) {
			throw new InvalidArgumentException(sprintf('"%s" must be a list of strings.', $key));
		}

		return $value;
	}//end strings()
}//end class

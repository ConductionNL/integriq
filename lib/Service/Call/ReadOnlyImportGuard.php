<?php

/**
 * Refuses to import a read-only source the stored schema cannot hold.
 *
 * @category Service
 * @package  OCA\Integriq\Service\\Call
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

namespace OCA\Integriq\Service\Call;

/**
 * Why a configuration document may not be imported for its read-only sources.
 *
 * A source document that sets `readOnly` or `readOnlyAllow` is refused when
 * the stored source schema does not declare them (or cannot be read):
 * OpenRegister would drop the switch as an undeclared property and the source
 * would arrive writable. Fails closed (ADR-102).
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
 */
final class ReadOnlyImportGuard {

	/**
	 * One sentence per read-only source that cannot be imported safely; empty when all can.
	 *
	 * @param array<string, mixed>   $document The configuration document.
	 * @param array<int, string>|null $missing  The guard properties the stored schema lacks; null when unknown.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-the-guard-survives-a-source-schema-that-lags-req-rog-002
	 */
	public static function refusals(array $document, ?array $missing): array {
		if ($missing === []) {
			return [];
		}

		$refusals = [];
		foreach (self::readOnlySources(document: $document) as $slug) {
			$refusals[] = self::refusal(slug: $slug, missing: $missing);
		}

		return $refusals;
	}//end refusals()

	/**
	 * The slugs of the document's sources that set the read-only switch.
	 *
	 * @param array<string, mixed> $document The configuration document.
	 *
	 * @return array<int, string>
	 */
	private static function readOnlySources(array $document): array {
		$sources = ($document['components']['sources'] ?? []);
		if (is_array($sources) === false) {
			return [];
		}

		$slugs = [];
		foreach ($sources as $key => $source) {
			if (is_array($source) === true && self::setsTheSwitch(source: $source) === true) {
				$slugs[] = (string)($source['slug'] ?? $key);
			}
		}

		return $slugs;
	}//end readOnlySources()

	/**
	 * Whether a source document sets `readOnly` or `readOnlyAllow` at its top level.
	 *
	 * @param array<string, mixed> $source The source document.
	 *
	 * @return bool
	 */
	private static function setsTheSwitch(array $source): bool {
		return ($source['readOnly'] ?? false) !== false || array_key_exists('readOnlyAllow', $source) === true;
	}//end setsTheSwitch()

	/**
	 * The refusal for one source, naming what the stored schema lacks and how to get it.
	 *
	 * @param string                  $slug    The source's slug.
	 * @param array<int, string>|null $missing The missing properties; null when unknown.
	 *
	 * @return string
	 */
	private static function refusal(string $slug, ?array $missing): string {
		$lacks = 'could not be read';
		if ($missing !== null) {
			$lacks = 'does not declare '.implode(' and ', $missing);
		}

		return sprintf(
			'The source "%s" is read-only, but the stored source schema %s, so it would be imported writable. '
			.'Load the schema that declares them with an app upgrade or occ maintenance:repair, then import again.',
			$slug,
			$lacks
		);
	}//end refusal()
}//end class

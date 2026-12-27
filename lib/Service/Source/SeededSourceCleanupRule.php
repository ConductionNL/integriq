<?php

/**
 * Integriq SeededSourceCleanupRule.
 *
 * Decides whether a source seeded by an earlier register import is untouched
 * and may be removed by the clean-up.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Source
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Source;

/**
 * A seeded source is removable only when every condition of design D3 holds; any doubt keeps it.
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */
final class SeededSourceCleanupRule {
	/**
	 * Constructor.
	 *
	 * @param list<string> $seededSlugs The slugs a shipped register fragment once seeded.
	 * @param list<string> $references  Every id, uuid or slug a synchronization, flow step, endpoint or mapping names.
	 */
	public function __construct(
		private readonly array $seededSlugs,
		private readonly array $references,
	) {
	}//end __construct()

	/**
	 * Why the source must stay, or null when it is untouched and may be removed.
	 *
	 * @param array<string,mixed> $source    The source object.
	 * @param bool                $wasCalled Whether the source has any call log entry.
	 *
	 * @return string|null The reason to keep it, null to remove it.
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	public function keepReason(array $source, bool $wasCalled): ?string {
		$checks = [
			'not seeded'  => in_array(needle: $source['slug'] ?? null, haystack: $this->seededSlugs, strict: true) === false,
			'enabled'     => ($source['isEnabled'] ?? true) !== false,
			'called'      => $wasCalled,
			'edited'      => $this->wasEdited(source: $source),
			'referenced'  => $this->isReferenced(source: $source),
		];

		$reason = array_search(needle: true, haystack: $checks, strict: true);
		if ($reason === false) {
			return null;
		}

		return $reason;
	}//end keepReason()

	/**
	 * Whether the source was saved after seeding; a missing timestamp counts as edited.
	 *
	 * @param array<string,mixed> $source The source object.
	 *
	 * @return bool
	 */
	private function wasEdited(array $source): bool {
		$created = $source['created'] ?? ($source['@self']['created'] ?? null);
		$updated = $source['updated'] ?? ($source['@self']['updated'] ?? null);

		return $created === null || $created !== $updated;
	}//end wasEdited()

	/**
	 * Whether any synchronization, flow step, endpoint or mapping names the source.
	 *
	 * @param array<string,mixed> $source The source object.
	 *
	 * @return bool
	 */
	private function isReferenced(array $source): bool {
		$ids = array_filter(array: [$source['id'] ?? null, $source['uuid'] ?? null, $source['slug'] ?? null], callback: 'is_scalar');

		return array_intersect(array_map(callback: 'strval', array: $ids), $this->references) !== [];
	}//end isReferenced()
}//end class

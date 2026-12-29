<?php

/**
 * Integriq SeededSourceSlugs.
 *
 * The slugs of the sources that a shipped register fragment once seeded and that
 * now ship as connector templates.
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
 * Reads the `x-template.slug` of every template in a set that a register fragment used to seed.
 *
 * Only the sets in SEEDED_SETS count. Any other set (saas, nextcloud and backoffice, which were
 * templates from the start, and any set added later) was never seeded, so a source with one of its
 * slugs was created by an administrator and is never a candidate.
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */
class SeededSourceSlugs {

	/**
	 * The template sets whose sources a register fragment used to seed, and that this change moved.
	 *
	 * A positive list on purpose: a set added later was never seeded, so a source with one of its slugs
	 * is one an administrator created, and must never become a candidate. A later move adds its set here
	 * together with a new marker key for the repair step.
	 *
	 * @var list<string>
	 */
	public const SEEDED_SETS = ['bookkeeping', 'company', 'language', 'messaging', 'mobility', 'payments'];

	/**
	 * Constructor.
	 *
	 * @param string|null $templateDirectory The connector-templates directory; the shipped one when null.
	 */
	public function __construct(
		private readonly ?string $templateDirectory = null,
	) {
	}//end __construct()

	/**
	 * The seeded slugs, sorted and without duplicates.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	public function slugs(): array {
		$slugs = [];
		foreach ($this->seededSets() as $set) {
			foreach ($this->paths(pattern: $set . '/*.json', flags: 0) as $file) {
				$slug = $this->templateSlug(file: $file);
				if ($slug !== null) {
					$slugs[$slug] = true;
				}
			}
		}

		$slugs = array_keys($slugs);
		sort($slugs);

		return $slugs;
	}//end slugs()

	/**
	 * The directories of the template sets a fragment used to seed.
	 *
	 * @return list<string>
	 */
	private function seededSets(): array {
		$root = ($this->templateDirectory ?? dirname(__DIR__, 3) . '/lib/Settings/connector-templates');
		$sets = [];
		foreach ($this->paths(pattern: $root . '/*', flags: GLOB_ONLYDIR) as $directory) {
			if (in_array(needle: basename($directory), haystack: self::SEEDED_SETS, strict: true) === true) {
				$sets[] = $directory;
			}
		}

		return $sets;
	}//end seededSets()

	/**
	 * The paths a glob pattern matches; none when glob fails.
	 *
	 * @param string $pattern The pattern.
	 * @param int    $flags   The glob flags.
	 *
	 * @return list<string>
	 */
	private function paths(string $pattern, int $flags): array {
		$paths = glob(pattern: $pattern, flags: $flags);
		if ($paths === false) {
			return [];
		}

		return $paths;
	}//end paths()

	/**
	 * The `x-template.slug` of one template file, or null when it has none.
	 *
	 * @param string $file The template file.
	 *
	 * @return string|null
	 */
	private function templateSlug(string $file): ?string {
		$contents = file_get_contents($file);
		if ($contents === false) {
			return null;
		}

		$template = json_decode($contents, true);
		$slug     = ($template['x-template']['slug'] ?? null);
		if (is_string($slug) === false || $slug === '') {
			return null;
		}

		return $slug;
	}//end templateSlug()
}//end class

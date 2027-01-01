<?php

/**
 * Integriq SeededSourceCleanup.
 *
 * The entry point to the seeded-source clean-up, for the repair step and the occ command.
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
 * Runs the seeded-source clean-up; the work is done by SeededSourceSweep.
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */
class SeededSourceCleanup {

	/**
	 * App-config key the repair step sets after its first complete clean-up; the occ command reads it too.
	 */
	public const MARKER_KEY = 'seeded_sources_cleaned';

	/**
	 * Constructor.
	 *
	 * @param SeededSourceSweep $sweep The engine that judges and removes.
	 */
	public function __construct(
		private readonly SeededSourceSweep $sweep,
	) {
	}//end __construct()

	/**
	 * Find the untouched seeded sources and remove them, unless this is a dry run.
	 *
	 * @param bool $apply True to remove the candidates; false only lists them.
	 *
	 * @return array{
	 *     complete: bool,
	 *     candidates: list<array{uuid: string, slug: string, name: string}>,
	 *     kept: list<array{slug: string, reason: string}>,
	 *     removed: int,
	 *     failed: int
	 * }
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	public function run(bool $apply): array {
		return $this->sweep->run(apply: $apply);
	}//end run()
}//end class

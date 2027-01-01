<?php

/**
 * Integriq CleanSeededSources.
 *
 * Removes the seeded sources nobody touched, on every upgrade and repair.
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
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Source\SeededSourceCleanup;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Runs SeededSourceCleanup for real; `occ integriq:sources:clean-seeded --dry-run` shows the same list first.
 *
 * Runs once: after the first complete run it records MARKER_KEY and never runs again. From then on
 * a disabled, untouched source with a template slug is one an administrator just instantiated,
 * not a seed, and must stay. A run that could not read everything removes nothing and leaves the
 * marker unset, so the next upgrade tries again; a failed removal is logged and not retried.
 *
 * Never fatal: a clean-up that cannot read OpenRegister removes nothing and says so.
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
 */
class CleanSeededSources implements IRepairStep {

	/**
	 * App-config key set after the first complete clean-up.
	 */
	public const MARKER_KEY = SeededSourceCleanup::MARKER_KEY;

	/**
	 * Constructor.
	 *
	 * @param SeededSourceCleanup $cleanup   The clean-up service.
	 * @param IAppConfig          $appConfig Where the marker is kept.
	 */
	public function __construct(
		private readonly SeededSourceCleanup $cleanup,
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The repair step's name.
	 *
	 * @return string
	 *
	 * @spec exclude Framework IRepairStep metadata accessor; no domain behavior.
	 */
	public function getName(): string {
		return 'Remove seeded sources nobody touched';
	}//end getName()

	/**
	 * Remove the untouched seeded sources and report each one.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-untouched-seeded-sources-are-cleaned-up-req-cts-003
	 */
	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(AppIdentity::APP_ID, self::MARKER_KEY, false) === true) {
			return;
		}

		$report = $this->cleanup->run(apply: true);
		if ($report['complete'] === false) {
			$output->info('Integriq: seeded sources not checked, OpenRegister could not be read; nothing removed.');
			return;
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, self::MARKER_KEY, true);
		$this->report(output: $output, report: $report);
	}//end run()

	/**
	 * Name each removed source, and warn when a removal failed.
	 *
	 * @param IOutput             $output The repair output.
	 * @param array<string,mixed> $report The clean-up report.
	 *
	 * @return void
	 */
	private function report(IOutput $output, array $report): void {
		foreach ($report['candidates'] as $candidate) {
			$output->info('Integriq: removing untouched seeded source ' . $candidate['slug'] . ' (' . $candidate['name'] . ').');
		}

		if ($report['failed'] > 0) {
			$output->warning('Integriq: ' . $report['failed'] . ' seeded source(s) could not be removed; see the log.');
		}
	}//end report()
}//end class

<?php

/**
 * Picks the crm-sales-and-service pipeline a CRM payload points at.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use RuntimeException;

/**
 * A port of the selection in `resolve_pipeline` (jira-migration `importer/pipelines/crm.py`).
 *
 * Title alone is not enough: pipelinq installs its own default "Sales" pipeline
 * (Nieuw, Gekwalificeerd, Voorstel, ...), so an instance with the example set
 * has two. The stage names the mapping uses tell them apart. None or several
 * matches is refused rather than guessed or created.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmPipelines {
	/**
	 * The uuid of the one pipeline with this title and every stage.
	 *
	 * @param array<int, array<string, mixed>>            $pipelines The pipelinq pipelines found by title.
	 * @param array{title: string, stages: array<string>} $wanted    The pipeline title (Sales, Service) and the stage names the mapping uses.
	 *
	 * @return string The uuid.
	 *
	 * @throws RuntimeException When none or several pipelines match.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function resolve(array $pipelines, array $wanted): string {
		$stages = array_values(array_unique($wanted['stages']));
		$found  = array_values(
			array_filter(
				$pipelines,
				fn (array $pipeline): bool => ($pipeline['title'] ?? null) === $wanted['title']
					&& array_diff($stages, $this->stageNames(pipeline: $pipeline)) === []
			)
		);
		if (count($found) !== 1) {
			throw new RuntimeException(self::notOne(wanted: ['stages' => $stages] + $wanted, found: count($found)));
		}

		$pipeline = $found[0];
		return (string)($pipeline['@self']['id'] ?? $pipeline['id'] ?? $pipeline['uuid'] ?? '');
	}//end resolve()

	/**
	 * Why no single pipeline matched, with the step that fixes it.
	 *
	 * @param array{title: string, stages: array<string>} $wanted The pipeline title and the stage names wanted.
	 * @param int                                         $found  How many matched.
	 *
	 * @return string The message.
	 */
	private static function notOne(array $wanted, int $found): string {
		$stages = $wanted['stages'];
		sort($stages, SORT_STRING);
		return 'expected exactly one pipelinq pipeline titled ' . var_export($wanted['title'], true) . ' with the stages '
			. implode(', ', $stages) . '; found ' . $found . '. Install pipelinq\'s '
			. 'crm-sales-and-service example set first (occ openregister:example-set:install).';
	}//end notOne()

	/**
	 * The stage names of the Sales pipeline the lead mapping uses.
	 *
	 * @return array<int, string> The names.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function salesStages(): array {
		return array_values(array_unique(array_column(CrmLeadPayload::STAGES, 0)));
	}//end salesStages()

	/**
	 * The stage names of the Service pipeline the ticket mapping uses.
	 *
	 * @return array<int, string> The names.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function serviceStages(): array {
		return array_values(array_unique(array_column(CrmTicketPayload::STAGES, 0)));
	}//end serviceStages()

	/**
	 * The names of a pipeline's stages.
	 *
	 * @param array<string, mixed> $pipeline The pipeline.
	 *
	 * @return array<int, string> The names.
	 */
	private function stageNames(array $pipeline): array {
		$names = [];
		foreach ((array)($pipeline['stages'] ?? []) as $stage) {
			$names[] = (string)(((array)$stage)['name'] ?? '');
		}

		return $names;
	}//end stageNames()
}//end class

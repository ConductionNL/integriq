<?php

/**
 * The CRM pipeline lookup picks the example set's pipeline or refuses.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\CrmPipelines;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Mirrors `resolve_pipeline` in jira-migration `importer/pipelines/crm.py`.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
class CrmPipelinesTest extends TestCase {
	/**
	 * Pipelinq's own default Sales pipeline lacks the set's stages and is skipped.
	 *
	 * @return void
	 */
	public function testTheSetsPipelineWinsOverTheDefault(): void {
		$crm       = new CrmPipelines();
		$set       = array_map(fn (string $name): array => ['name' => $name], $crm->salesStages());
		$pipelines = [
			['@self' => ['id' => 'default'], 'title' => 'Sales', 'stages' => [['name' => 'Nieuw'], ['name' => 'Voorstel']]],
			['@self' => ['id' => 'set-sales'], 'title' => 'Sales', 'stages' => $set],
			['id' => 'other', 'title' => 'Service', 'stages' => $set],
		];

		$sales = $crm->resolve(pipelines: $pipelines, wanted: ['title' => 'Sales', 'stages' => $crm->salesStages()]);
		self::assertSame(expected: 'set-sales', actual: $sales);
		self::assertSame(
			expected: ['Nieuw', 'In behandeling', 'Wacht op klant', 'Opgelost', 'Gesloten'],
			actual: $crm->serviceStages()
		);
	}//end testTheSetsPipelineWinsOverTheDefault()

	/**
	 * None or two matches are refused.
	 *
	 * @return void
	 */
	public function testNoneOrSeveralAreRefused(): void {
		$crm     = new CrmPipelines();
		$service = ['title' => 'Service', 'stages' => array_map(fn (string $name): array => ['name' => $name], $crm->serviceStages())];
		$refused = 0;
		foreach ([[], [$service + ['id' => 'a'], $service + ['id' => 'b']]] as $pipelines) {
			try {
				$crm->resolve(pipelines: $pipelines, wanted: ['title' => 'Service', 'stages' => $crm->serviceStages()]);
			} catch (RuntimeException $e) {
				self::assertStringContainsString(needle: 'crm-sales-and-service', haystack: $e->getMessage());
				$refused++;
			}
		}

		self::assertSame(expected: 2, actual: $refused);
	}//end testNoneOrSeveralAreRefused()
}//end class

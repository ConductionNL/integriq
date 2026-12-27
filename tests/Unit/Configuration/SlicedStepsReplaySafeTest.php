<?php

/**
 * The sliced poll steps whose inner work only reads or upserts declare `replaySafe`.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Configuration
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git-id>
 * @link      https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * A slice whose process died is run again from the last finished slice only where repeating it does no harm.
 */
class SlicedStepsReplaySafeTest extends TestCase {

	/**
	 * The Tempo and Jira polls upsert their records, so their sliced steps may be replayed.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheUpsertingPollStepsDeclareReplaySafe(): void {
		$tempo = self::steps(path: 'atlassian-jira-tempo/flows/tempo-worklogs-poll.json');
		$jira = self::steps(path: 'atlassian-jira-tempo/flows/jira-issues-poll.json');

		$this->assertTrue(condition: $tempo['pages']['config']['replaySafe'] ?? false, message: 'tempo-worklogs-poll pages upserts worklogs and leave');
		$this->assertTrue(condition: $jira['pages']['config']['replaySafe'] ?? false, message: 'jira-issues-poll pages upserts cases');
		$this->assertTrue(condition: $jira['links']['config']['replaySafe'] ?? false, message: 'jira-issues-poll links rewrites the same relations');
	}//end testTheUpsertingPollStepsDeclareReplaySafe()

	/**
	 * Every step that declares it is a sliced step, and the GitHub poll, which moves story statuses, does not declare it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testOnlySlicedStepsDeclareItAndTheGitHubPollDoesNot(): void {
		foreach (glob(dirname(__DIR__, 3) . '/configurations/*/flows/*.json') as $path) {
			$flow = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
			foreach ($flow['nodes'] ?? [] as $node) {
				if (array_key_exists('replaySafe', (array)($node['config'] ?? [])) === true) {
					$this->assertArrayHasKey(key: 'passesPerRun', array: $node['config'], message: basename($path) . ' ' . $node['id'] . ' is not a sliced step');
				}
			}
		}

		$github = self::steps(path: 'github-issues/flows/github-issues-poll.json');
		$this->assertArrayNotHasKey(key: 'replaySafe', array: $github['pages']['config']);
	}//end testOnlySlicedStepsDeclareItAndTheGitHubPollDoesNot()

	/**
	 * A package flow's steps by id.
	 *
	 * @param string $path The path under `configurations/`.
	 *
	 * @return array The steps.
	 */
	private static function steps(string $path): array {
		$flow = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/configurations/' . $path), true, 512, JSON_THROW_ON_ERROR);

		return array_column($flow['nodes'], null, 'id');
	}//end steps()
}//end class

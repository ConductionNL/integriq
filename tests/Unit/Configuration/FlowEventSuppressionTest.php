<?php

/**
 * Resync and backfill flows declare that their writes suppress events; the regular sync does not.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 *
 * @spec openspec/changes/resync-flows-run-quietly/specs/jira-tempo-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * Reads the package files; nothing else runs.
 */
class FlowEventSuppressionTest extends TestCase {

	/**
	 * Package directories that hold flows, relative to the configurations directory.
	 *
	 * @var string
	 */
	private const ROOT = __DIR__ . '/../../../configurations/';

	/**
	 * The reconcile and backfill flows declare it on their trigger step.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function quietFlows(): array {
		return [
			'jira-reconcile' => ['atlassian-jira-tempo/flows/jira-reconcile.json'],
			'tempo-reconcile' => ['atlassian-jira-tempo/flows/tempo-reconcile.json'],
			'jira-attachments-backfill' => ['atlassian-jira-tempo/flows/jira-attachments-backfill.json'],
		];
	}//end quietFlows()

	/**
	 * The scheduled syncs keep notifying.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function notifyingFlows(): array {
		return [
			'jira-issues-poll' => ['atlassian-jira-tempo/flows/jira-issues-poll.json'],
			'tempo-worklogs-poll' => ['atlassian-jira-tempo/flows/tempo-worklogs-poll.json'],
			'crm-poll' => ['atlassian-jira-tempo/flows/crm-poll.json'],
			'github-issues-poll' => ['github-issues/flows/github-issues-poll.json'],
		];
	}//end notifyingFlows()

	/**
	 * Read the config of a flow's trigger step.
	 *
	 * @param string $path Flow file, relative to the configurations directory
	 *
	 * @return array<string, mixed> The trigger step's config
	 */
	private static function triggerConfig(string $path): array {
		$flow = json_decode(json: (string) file_get_contents(filename: self::ROOT . $path), associative: true, flags: JSON_THROW_ON_ERROR);
		foreach ($flow['nodes'] as $node) {
			if (str_starts_with(haystack: (string) $node['type'], needle: 'openregister.trigger-') === true) {
				return ($node['config'] ?? []);
			}
		}

		self::fail(message: $path . ' has no trigger step');
	}//end triggerConfig()

	/**
	 * A reconcile or backfill flow suppresses events for every run.
	 *
	 * @param string $path Flow file
	 *
	 * @dataProvider quietFlows
	 *
	 * @return void
	 */
	public function testAResyncFlowSuppressesEvents(string $path): void {
		$config = self::triggerConfig(path: $path);
		$this->assertTrue(condition: ($config['suppressEvents'] ?? null), message: $path . ' declares suppressEvents');
	}//end testAResyncFlowSuppressesEvents()

	/**
	 * A scheduled poll leaves the declaration out, so its writes notify.
	 *
	 * @param string $path Flow file
	 *
	 * @dataProvider notifyingFlows
	 *
	 * @return void
	 */
	public function testARegularPollDoesNotSuppressEvents(string $path): void {
		$config = self::triggerConfig(path: $path);
		$this->assertNotTrue(condition: ($config['suppressEvents'] ?? false), message: $path . ' keeps notifying');
	}//end testARegularPollDoesNotSuppressEvents()

	/**
	 * The README tells the coordinator how to resync without notifying.
	 *
	 * @return void
	 */
	public function testTheReadmeExplainsHowToResyncQuietly(): void {
		$readme = (string) file_get_contents(filename: self::ROOT . 'atlassian-jira-tempo/README.md');
		$this->assertStringContainsString(needle: 'context.suppressEvents: true', haystack: $readme);
		$this->assertStringContainsString(needle: 'leave the scheduled poll as it is', haystack: $readme);
	}//end testTheReadmeExplainsHowToResyncQuietly()
}//end class

<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reconcile and backfill flows declare `suppressEvents`; the regular syncs do not.
 *
 * A flow that declares it on its trigger step makes every run quiet in
 * OpenRegister: its writes, and those of the sub-flows it calls, notify nobody,
 * deliver no webhook and start no outbound flow. A regular poll or webhook
 * keeps notifying; a resync through it is started with
 * `context.suppressEvents: true` (see the package READMEs).
 *
 * @spec openspec/changes/resync-runs-quiet/specs/jira-tempo-sync/spec.md
 */
final class ResyncFlowsSuppressEventsTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../configurations/';

	/**
	 * The trigger step's config of a flow.
	 *
	 * @param string $flow The flow file, relative to `configurations/`.
	 *
	 * @return array<string, mixed>
	 */
	private function triggerConfig(string $flow): array {
		$document = json_decode((string)file_get_contents(self::ROOT . $flow), true, 512, JSON_THROW_ON_ERROR);
		foreach ($document['nodes'] as $node) {
			if (str_starts_with((string)$node['type'], 'openregister.trigger-') === true) {
				return (array)($node['config'] ?? []);
			}
		}

		$this->fail($flow . ' has no trigger step.');
	}//end triggerConfig()

	/**
	 * The flows that only ever re-import what the source already holds.
	 *
	 * @return array<string, array{string}>
	 */
	public static function quietFlows(): array {
		return [
			'jira-reconcile' => ['atlassian-jira-tempo/flows/jira-reconcile.json'],
			'tempo-reconcile' => ['atlassian-jira-tempo/flows/tempo-reconcile.json'],
			'jira-attachments-backfill' => ['atlassian-jira-tempo/flows/jira-attachments-backfill.json'],
		];
	}//end quietFlows()

	/**
	 * The flows of the regular sync, which bring news and must notify.
	 *
	 * @return array<string, array{string}>
	 */
	public static function notifyingFlows(): array {
		return [
			'jira-issues-poll' => ['atlassian-jira-tempo/flows/jira-issues-poll.json'],
			'jira-webhook' => ['atlassian-jira-tempo/flows/jira-webhook.json'],
			'jira-issue-upsert' => ['atlassian-jira-tempo/flows/jira-issue-upsert.json'],
			'tempo-worklogs-poll' => ['atlassian-jira-tempo/flows/tempo-worklogs-poll.json'],
			'tempo-webhook' => ['atlassian-jira-tempo/flows/tempo-webhook.json'],
			'crm-poll' => ['atlassian-jira-tempo/flows/crm-poll.json'],
			'github-issues-poll' => ['github-issues/flows/github-issues-poll.json'],
			'github-webhook' => ['github-issues/flows/github-webhook.json'],
			'github-issue-inbound' => ['github-issues/flows/github-issue-inbound.json'],
		];
	}//end notifyingFlows()

	#[DataProvider('quietFlows')]
	public function testAResyncFlowDeclaresItsWritesQuiet(string $flow): void {
		$this->assertTrue($this->triggerConfig(flow: $flow)['suppressEvents'] ?? null);
	}//end testAResyncFlowDeclaresItsWritesQuiet()

	#[DataProvider('notifyingFlows')]
	public function testTheRegularSyncKeepsNotifying(string $flow): void {
		$this->assertArrayNotHasKey('suppressEvents', $this->triggerConfig(flow: $flow));
	}//end testTheRegularSyncKeepsNotifying()

	/**
	 * Each README tells the coordinator how to run a resync quietly.
	 *
	 * @return void
	 */
	public function testTheReadmesSayHowToRunAResyncQuietly(): void {
		foreach (['atlassian-jira-tempo/README.md', 'github-issues/README.md'] as $readme) {
			$this->assertStringContainsString('{"context": {"suppressEvents": true}}', (string)file_get_contents(self::ROOT . $readme), $readme);
		}
	}//end testTheReadmesSayHowToRunAResyncQuietly()
}//end class

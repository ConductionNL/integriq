<?php

/**
 * Tests for the write-back of case changes to GitHub issues, against a recorded GitHub API.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueAdapter;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\OutboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\OutboundTarget;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudget;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudgetPaused;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * REQ-ITS-005: case changes write back to the issue; REQ-ITS-008 for the dry run.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class OutboundIssueSyncTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * The requests the recorded API received: method, URL and JSON body.
	 *
	 * @var list<array{0: string, 1: string, 2: mixed}>
	 */
	private array $sent = [];

	/**
	 * An adapter on a recorded API that answers every call with 200 and records it.
	 *
	 * @param array<string, string> $headers Answer headers.
	 *
	 * @return GitHubIssueAdapter
	 */
	private function adapter(array $headers=[]): GitHubIssueAdapter {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use ($headers): Response {
				$this->sent[] = [$method, $url, ($options['json'] ?? null), $options['headers']['Authorization']];
				return new Response(status: 200, headers: $headers, body: '{"number": 42}');
			}
		);

		return new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 'installation-token', budget: new RequestBudget());
	}//end adapter()

	/**
	 * The configuration of the spec's scenarios.
	 *
	 * @param array<string, mixed> $extra Extra values.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(array $extra=[]): IssueSyncConfig {
		return IssueSyncConfig::fromArray(
			data: $extra + [
				'repositories' => ['example-org/example-repo'],
				'statusMap' => [
					'Afgehandeld' => ['state' => 'closed', 'state_reason' => 'completed'],
					'Ingetrokken' => ['state' => 'closed', 'state_reason' => 'not_planned'],
					'In behandeling' => ['state' => 'open'],
					'Kapot' => ['state' => 'half', 'state_reason' => 'completed'],
					'Raar' => ['state' => 'closed', 'state_reason' => 'whatever'],
				],
			]
		);
	}//end config()

	/**
	 * A change to issue 42 of the scenario repository.
	 *
	 * @param array<string, mixed> $changed The changed case fields.
	 *
	 * @return array{repository: string, number: int, changed: array<string, mixed>}
	 */
	private static function change(array $changed): array {
		return ['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => $changed];
	}//end change()

	/**
	 * Scenario "Closing the case closes the issue as completed".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-closing-the-case-closes-the-issue-as-completed
	 */
	public function testClosingTheCaseClosesTheIssueAsCompleted(): void {
		$sync = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState());

		$fields = $sync->writeBack(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config()), change: self::change(changed: ['status' => 'Afgehandeld']));

		$this->assertSame(expected: ['state' => 'closed', 'state_reason' => 'completed'], actual: $fields);
		$this->assertSame(
			expected: [['PATCH', 'https://api.github.com/repos/example-org/example-repo/issues/42', ['state' => 'closed', 'state_reason' => 'completed'], 'Bearer installation-token']],
			actual: $this->sent
		);
	}//end testClosingTheCaseClosesTheIssueAsCompleted()

	/**
	 * Title, description and labels write back under GitHub's names in one PATCH.
	 *
	 * @return void
	 */
	public function testTitleBodyAndLabelsWriteBackInOnePatch(): void {
		$sync = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState());

		$sync->writeBack(
			target: new OutboundTarget(adapter: $this->adapter(), config: $this->config()),
			change: self::change(changed: ['title' => 'New title', 'description' => 'New body', 'labels' => '["bug", 7, {"x": 1}]'])
		);

		$this->assertCount(expectedCount: 1, haystack: $this->sent);
		$this->assertSame(expected: ['title' => 'New title', 'body' => 'New body', 'labels' => ['bug', '7']], actual: $this->sent[0][2]);
	}//end testTitleBodyAndLabelsWriteBackInOnePatch()

	/**
	 * A status with no mapping leaves the state alone, is logged, and other fields still write.
	 *
	 * @return void
	 */
	public function testAnUnmappedStatusLeavesTheStateAloneAndIsLogged(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with($this->stringContains('no issue state mapping'));
		$sync = new OutboundIssueSync(logger: $logger, state: $this->syncState());

		$sync->writeBack(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config()), change: self::change(changed: ['status' => 'Onbekend', 'title' => 'T']));

		$this->assertSame(expected: ['title' => 'T'], actual: $this->sent[0][2]);
	}//end testAnUnmappedStatusLeavesTheStateAloneAndIsLogged()

	/**
	 * Only an unmapped status changed: nothing is sent at all.
	 *
	 * @return void
	 */
	public function testNothingIsSentWhenNoFieldMaps(): void {
		$sync = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState());

		$this->assertSame(expected: [], actual: $sync->writeBack(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config()), change: self::change(changed: ['status' => 'Kapot'])));
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testNothingIsSentWhenNoFieldMaps()

	/**
	 * A state without a valid reason is sent without one; a labels list that is not JSON clears.
	 *
	 * @return void
	 */
	public function testAnInvalidReasonIsDroppedAndBadLabelsClear(): void {
		$sync = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState());

		$sync->writeBack(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config()), change: self::change(changed: ['status' => 'Raar', 'labels' => 'not json']));

		$this->assertSame(expected: ['labels' => [], 'state' => 'closed'], actual: $this->sent[0][2]);
	}//end testAnInvalidReasonIsDroppedAndBadLabelsClear()

	/**
	 * REQ-ITS-008: a dry run logs the planned write and calls nothing.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-a-dry-run-writes-nothing-req-its-008
	 *
	 * @return void
	 */
	public function testADryRunPlansButSendsNothing(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with($this->stringContains('dry run'));
		$sync = new OutboundIssueSync(logger: $logger, state: $this->syncState());

		$fields = $sync->writeBack(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config(extra: ['dryRun' => true])), change: self::change(changed: ['status' => 'In behandeling']));

		$this->assertSame(expected: ['state' => 'open'], actual: $fields);
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testADryRunPlansButSendsNothing()

	/**
	 * A repository taken out of scope after the change was deferred is not written.
	 *
	 * @return void
	 */
	public function testARepositoryOutOfScopeIsNotWritten(): void {
		$sync = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState());

		$sync->writeBack(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config(extra: ['repositories' => ['example-org/other-repo']])), change: self::change(changed: ['title' => 'T']));

		$this->assertSame(expected: [], actual: $this->sent);
	}//end testARepositoryOutOfScopeIsNotWritten()

	/**
	 * The adapter posts a comment, and an empty update calls nothing.
	 *
	 * @return void
	 */
	public function testTheAdapterPostsACommentAndSkipsAnEmptyUpdate(): void {
		$adapter = $this->adapter();

		$adapter->update(issue: ['repository' => 'example-org/example-repo', 'number' => 42], fields: []);
		$adapter->comment(issue: ['repository' => 'example-org/example-repo', 'number' => 42], body: 'Hello');

		$this->assertSame(
			expected: [['POST', 'https://api.github.com/repos/example-org/example-repo/issues/42/comments', ['body' => 'Hello'], 'Bearer installation-token']],
			actual: $this->sent
		);
	}//end testTheAdapterPostsACommentAndSkipsAnEmptyUpdate()

	/**
	 * A write answer under the budget floor pauses the next write before it is sent.
	 *
	 * @return void
	 */
	public function testAWriteUnderTheBudgetFloorPausesTheNext(): void {
		$adapter = $this->adapter(headers: ['X-RateLimit-Remaining' => '10', 'X-RateLimit-Reset' => (string) (time() + 600)]);
		$adapter->update(issue: ['repository' => 'example-org/example-repo', 'number' => 42], fields: ['title' => 'T']);

		$this->expectException(exception: RequestBudgetPaused::class);
		try {
			$adapter->comment(issue: ['repository' => 'example-org/example-repo', 'number' => 42], body: 'Hello');
		} finally {
			$this->assertCount(expectedCount: 1, haystack: $this->sent);
		}
	}//end testAWriteUnderTheBudgetFloorPausesTheNext()

	/**
	 * A comment is posted in scope, planned in a dry run, and refused out of scope.
	 *
	 * @return void
	 */
	public function testACommentIsPostedPlannedOrRefused(): void {
		$sync    = new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState());
		$comment = ['repository' => 'example-org/example-repo', 'number' => 42, 'body' => 'Done.'];

		$this->assertTrue(condition: $sync->postComment(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config()), comment: $comment));
		$this->assertTrue(condition: $sync->postComment(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config(extra: ['dryRun' => true])), comment: $comment));
		$this->assertFalse(condition: $sync->postComment(target: new OutboundTarget(adapter: $this->adapter(), config: $this->config(extra: ['repositories' => ['example-org/other-repo']])), comment: $comment));
		$this->assertCount(expectedCount: 1, haystack: $this->sent);
		$this->assertSame(expected: 'POST', actual: $this->sent[0][0]);
	}//end testACommentIsPostedPlannedOrRefused()

	/**
	 * The status map keeps valid entries only.
	 *
	 * @return void
	 */
	public function testTheStatusMapKeepsValidEntriesOnly(): void {
		$config = $this->config();

		$this->assertSame(expected: ['state' => 'closed', 'state_reason' => 'not_planned'], actual: $config->stateFor(status: 'Ingetrokken'));
		$this->assertNull(actual: $config->stateFor(status: 'Kapot'));
		$this->assertNull(actual: IssueSyncConfig::fromArray(data: ['statusMap' => ['x' => 'closed', 3 => ['state' => 'open']]])->stateFor(status: 'x'));
	}//end testTheStatusMapKeepsValidEntriesOnly()
}//end class

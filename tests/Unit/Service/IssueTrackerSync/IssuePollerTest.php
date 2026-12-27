<?php

/**
 * Tests for the polling leg of the issue-tracker sync.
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
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\InboundOutcome;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssuePoller;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\PollCursors;
use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudget;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * REQ-ITS-004 (polling and backfill), the budget floor of REQ-ITS-002 during a backfill and the
 * dry-run backfill of REQ-ITS-008, against recorded GitHub list responses.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class IssuePollerTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * The stored cases, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $cases = [];

	/**
	 * The app configuration values, by key.
	 *
	 * @var array<string, string>
	 */
	private array $appConfig = [];

	/**
	 * The URLs GitHub was asked for, with their method.
	 *
	 * @var list<string>
	 */
	private array $calls = [];

	/**
	 * The log lines, as level and message.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $log = [];

	/**
	 * True to make every case write fail.
	 *
	 * @var bool
	 */
	private bool $failWrites = false;

	/**
	 * A recorded fixture.
	 *
	 * @param string $name The file name.
	 *
	 * @return string
	 */
	private function fixture(string $name): string {
		return (string) file_get_contents(filename: __DIR__.'/../../../fixtures/github-issues/'.$name);
	}//end fixture()

	/**
	 * The configuration with the example repository in scope.
	 *
	 * @param array<string, mixed> $overrides Values to replace.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(array $overrides=[]): IssueSyncConfig {
		return IssueSyncConfig::fromArray(
			data: array_merge(['repositories' => ['Example-Org/Example-Repo'], 'labelCaseTypes' => ['bug' => 'conduction-issue']], $overrides)
		);
	}//end config()

	/**
	 * An adapter over a scripted GitHub: each call takes the next response.
	 *
	 * @param list<Response> $responses The responses, in order.
	 *
	 * @return GitHubIssueAdapter
	 */
	private function adapter(array $responses): GitHubIssueAdapter {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url) use (&$responses): Response {
				$this->calls[] = $method.' '.$url;
				$next = array_shift($responses);
				if ($next === null) {
					throw new RuntimeException('no recorded response left');
				}

				return $next;
			}
		);

		return new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 'installation-token', budget: new RequestBudget());
	}//end adapter()

	/**
	 * The two recorded list pages, the first pointing at the second.
	 *
	 * @param array<string, string> $firstHeaders Extra headers on the first page.
	 *
	 * @return list<Response>
	 */
	private function pages(array $firstHeaders=[]): array {
		return [
			new Response(
				status: 200,
				headers: array_merge(['Link' => '<https://api.github.com/repositories/1/issues?page=2>; rel="next"'], $firstHeaders),
				body: $this->fixture(name: 'list-page-1.json')
			),
			new Response(status: 200, body: $this->fixture(name: 'list-page-2.json')),
		];
	}//end pages()

	/**
	 * A poller over an in-memory case store, cursor store and log.
	 *
	 * @return IssuePoller
	 */
	private function poller(): IssuePoller {
		$store = $this->createMock(originalClassName: IssueCaseStore::class);
		$store->method('findByReference')->willReturnCallback(
			function (IssueSyncConfig $config, string $reference): ?array {
				foreach ($this->cases as $id => $case) {
					if ($case['externalReference'] === $reference) {
						return array_merge($case, ['id' => $id]);
					}
				}

				return null;
			}
		);
		$store->method('save')->willReturnCallback(
			function (IssueSyncConfig $config, array $case): string {
				[$fields, $id] = [$case['fields'], $case['id']];
				if ($this->failWrites === true) {
					throw new RuntimeException('store down');
				}

				$id = ($id ?? 'case-'.(count($this->cases) + 1));
				$this->cases[$id] = $fields;
				return $id;
			}
		);

		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default=''): string => ($this->appConfig[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->appConfig[$key] = $value;
				return true;
			}
		);

		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		foreach (['info', 'warning', 'error'] as $level) {
			$logger->method($level)->willReturnCallback(
				function (string|\Stringable $message) use ($level): void {
					$this->log[] = [$level, (string) $message];
				}
			);
		}

		$inbound = new InboundIssueSync(
			store: $store,
			mapper: new IssueCaseMapper(),
			deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
			state: $this->syncState(),
		);

		return new IssuePoller(
			inbound: $inbound,
			cursors: new PollCursors(appConfig: $appConfig),
			logger: $logger,
			clock: static fn (): int => 1798000000
		);
	}//end poller()

	/**
	 * The stored cursor of the example repository.
	 *
	 * @return string|null
	 */
	private function cursor(): ?string {
		$all = json_decode(($this->appConfig[PollCursors::APP_CONFIG_KEY] ?? '{}'), true);
		return ($all['example-org/example-repo'] ?? null);
	}//end cursor()

	/**
	 * A title changed on GitHub while the webhook was down reaches the case on the next poll, and
	 * the cursor moves to the newest updated_at seen.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-missed-webhook-is-caught-by-polling
	 */
	public function testAMissedEditIsCaughtAndTheCursorMoves(): void {
		$this->appConfig[PollCursors::APP_CONFIG_KEY] = json_encode(['example-org/example-repo' => '2026-12-19T00:00:00Z']);
		$poller = $this->poller();
		$this->cases['case-1'] = ['externalReference' => 'github:example-org/example-repo#42', 'title' => 'Old title', 'caseType' => 'conduction-issue'];

		$report = $poller->pollAll(adapter: $this->adapter(responses: $this->pages()), config: $this->config());

		$this->assertSame(expected: 'polled', actual: $report['example-org/example-repo']['result']);
		$this->assertSame(expected: 2, actual: $report['example-org/example-repo']['fetched']);
		$this->assertSame(expected: 'Example issue title', actual: $this->cases['case-1']['title']);
		$this->assertStringContainsString(needle: 'since=2026-12-19T00%3A00%3A00Z', haystack: $this->calls[0]);
		$this->assertSame(expected: '2026-12-19T10:05:00Z', actual: $this->cursor());
	}//end testAMissedEditIsCaughtAndTheCursorMoves()

	/**
	 * The first poll of a repository backfills its open issues only, unless closed ones are asked for.
	 *
	 * @return void
	 */
	public function testTheFirstPollBackfillsOpenIssuesAndClosedOnlyWhenAsked(): void {
		$report = $this->poller()->pollAll(adapter: $this->adapter(responses: $this->pages()), config: $this->config());

		$this->assertSame(expected: ['created' => 2], actual: $report['example-org/example-repo']['outcomes']);
		$this->assertStringContainsString(needle: 'state=open', haystack: $this->calls[0]);
		$this->assertStringNotContainsString(needle: 'since=', haystack: $this->calls[0]);
		$this->assertSame(expected: '2026-12-19T10:05:00Z', actual: $this->cursor());

		$this->calls     = [];
		$this->appConfig = [];
		$empty = $this->adapter(responses: [new Response(status: 200, body: '[]')]);
		$this->poller()->pollAll(adapter: $empty, config: $this->config(overrides: ['backfillClosed' => true]));
		$this->assertStringContainsString(needle: 'state=all', haystack: $this->calls[0]);
		$this->assertSame(expected: '2026-12-23T04:26:40Z', actual: $this->cursor(), message: 'an empty backfill starts the cursor now');
	}//end testTheFirstPollBackfillsOpenIssuesAndClosedOnlyWhenAsked()

	/**
	 * A dry-run backfill logs its planned creations, creates no case, makes only read calls and
	 * leaves the cursor unset.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-a-dry-run-writes-nothing-req-its-008
	 *
	 * @return void
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-dry-run-backfill-only-logs
	 */
	public function testADryRunBackfillOnlyLogs(): void {
		$report = $this->poller()->pollAll(adapter: $this->adapter(responses: $this->pages()), config: $this->config(overrides: ['dryRun' => true]));

		$this->assertSame(expected: [InboundOutcome::PLANNED => 2], actual: $report['example-org/example-repo']['outcomes']);
		$this->assertSame(expected: [], actual: $this->cases);
		$this->assertNull(actual: $this->cursor());
		$this->assertSame(expected: 2, actual: count(array_filter($this->log, static fn (array $line): bool => str_contains($line[1], 'dry run'))));
		foreach ($this->calls as $call) {
			$this->assertStringStartsWith(prefix: 'GET ', string: $call);
		}
	}//end testADryRunBackfillOnlyLogs()

	/**
	 * An answer under the budget floor pauses the run: the next page is not asked for, the run
	 * logs why, the cursor stays and the next repository waits for the reset.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-the-budget-floor-pauses-a-backfill
	 */
	public function testTheBudgetFloorPausesABackfill(): void {
		$responses = $this->pages(firstHeaders: ['X-RateLimit-Remaining' => '499', 'X-RateLimit-Reset' => (string) (time() + 3600)]);
		$config    = $this->config(overrides: ['repositories' => ['example-org/example-repo', 'example-org/other-repo']]);

		$report = $this->poller()->pollAll(adapter: $this->adapter(responses: $responses), config: $config);

		$this->assertSame(expected: 'paused', actual: $report['example-org/example-repo']['result']);
		$this->assertStringContainsString(needle: 'below the floor (500)', haystack: (string) $report['example-org/example-repo']['reason']);
		$this->assertCount(expectedCount: 1, haystack: $this->calls);
		$this->assertArrayNotHasKey(key: 'example-org/other-repo', array: $report);
		$this->assertNull(actual: $this->cursor());
		$this->assertSame(expected: 'warning', actual: $this->log[0][0]);
	}//end testTheBudgetFloorPausesABackfill()

	/**
	 * A list that fails keeps the cursor and names the failure, never its details.
	 *
	 * @return void
	 */
	public function testAFailedListKeepsTheCursor(): void {
		$this->appConfig[PollCursors::APP_CONFIG_KEY] = json_encode(['example-org/example-repo' => '2026-12-19T00:00:00Z']);

		$report = $this->poller()->pollAll(adapter: $this->adapter(responses: []), config: $this->config());

		$this->assertSame(expected: 'failed', actual: $report['example-org/example-repo']['result']);
		$this->assertSame(expected: RuntimeException::class, actual: $report['example-org/example-repo']['reason']);
		$this->assertSame(expected: '2026-12-19T00:00:00Z', actual: $this->cursor());
	}//end testAFailedListKeepsTheCursor()
	/**
	 * A case write that fails stops the run, names the failure and keeps the cursor; a broken
	 * cursor store reads as no cursor, so the poll is a first backfill.
	 *
	 * @return void
	 */
	public function testAFailedWriteKeepsTheCursor(): void {
		$this->appConfig[PollCursors::APP_CONFIG_KEY] = 'not json';
		$this->failWrites = true;

		$report = $this->poller()->pollAll(adapter: $this->adapter(responses: $this->pages()), config: $this->config());

		$this->assertSame(expected: 'failed', actual: $report['example-org/example-repo']['result']);
		$this->assertSame(expected: RuntimeException::class, actual: $report['example-org/example-repo']['reason']);
		$this->assertStringContainsString(needle: 'state=open', haystack: $this->calls[0]);
		$this->assertSame(expected: 'not json', actual: $this->appConfig[PollCursors::APP_CONFIG_KEY]);
	}//end testAFailedWriteKeepsTheCursor()
}//end class

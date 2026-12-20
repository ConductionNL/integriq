<?php

/**
 * The journal behind the issue-tracker sync's admin screen, and the admin API that serves it.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Controller\IssueTrackerSettingsController;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssuePoller;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncAdmin;
use OCA\Integriq\Service\IssueTrackerSync\IssuePollRunner;
use OCA\Integriq\Service\IssueTrackerSync\PollCursors;
use OCA\Integriq\Service\IssueTrackerSync\ProcessedDeliveries;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncJournal;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * REQ-ITS-009: the admin screen shows the last run with its counts, the conflicts with both values
 * and the unmapped logins; REQ-ITS-001: the administrator writes the configuration there.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
final class IssueSyncJournalTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * App-config key to value, shared by every double in a test.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * An app config over $this->values.
	 *
	 * @return IAppConfig
	 */
	private function appConfig(): IAppConfig {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default=''): string => ($this->values[$key] ?? $default)
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->values[$key] = $value;
				return true;
			}
		);

		return $appConfig;
	}//end appConfig()

	/**
	 * The admin controller over the shared app config.
	 *
	 * @return IssueTrackerSettingsController
	 */
	private function controller(): IssueTrackerSettingsController {
		return new IssueTrackerSettingsController(
			appName: 'integriq',
			request: $this->createMock(originalClassName: IRequest::class),
			admin: new IssueSyncAdmin(settings: new IssueSyncSettings(appConfig: $this->appConfig()))
		);
	}//end controller()

	/**
	 * Before any run the journal is empty, not an error.
	 *
	 * @return void
	 */
	public function testAnEmptyJournalReadsAsNothingYet(): void {
		$journal = (new IssueSyncJournal(appConfig: $this->appConfig()))->read();

		$this->assertSame(expected: ['lastRun' => null, 'conflicts' => [], 'unmapped' => []], actual: $journal);
	}//end testAnEmptyJournalReadsAsNothingYet()

	/**
	 * Scenario "An administrator sees the last run and its conflicts": a run with one conflict and
	 * one unmapped user shows the counts, the conflict with both values and the login.
	 *
	 * @return void
	 */
	public function testAnAdministratorSeesTheLastRunAndItsConflicts(): void {
		$values = [];
		$state  = $this->syncState(values: $values);
		$conflict = ['type' => 'issue-sync.conflict', 'field' => 'title', 'case' => ['value' => 'Case title', 'at' => '2026-12-19T10:00:00Z'], 'issue' => ['value' => 'Issue title', 'at' => '2026-12-19T11:00:00Z'], 'lost' => 'case'];
		$state->conflict(caseId: 'case-1', conflict: $conflict);
		$state->unmapped(logins: ['octocat']);
		$this->values = $values;
		$report = ['example-org/example-repo' => ['result' => 'polled', 'cursor' => '2026-12-19T11:00:00Z', 'reason' => null, 'fetched' => 3, 'outcomes' => ['created' => 1, 'updated' => 1, 'skipped' => 1]]];
		(new IssueSyncSettings(appConfig: $this->appConfig()))->journal()->recordRun(report: $report, dryRun: false);

		$data = $this->controller()->show()->getData();

		$line = $data['journal']['lastRun']['repositories']['example-org/example-repo'];
		$this->assertSame(expected: ['created' => 1, 'updated' => 1, 'skipped' => 1], actual: $line['outcomes']);
		$this->assertSame(expected: 3, actual: $line['fetched']);
		$this->assertFalse(condition: $data['journal']['lastRun']['dryRun']);
		$this->assertSame(expected: 'case-1', actual: $data['journal']['conflicts'][0]['caseId']);
		$this->assertSame(expected: 'Case title', actual: $data['journal']['conflicts'][0]['case']['value']);
		$this->assertSame(expected: 'Issue title', actual: $data['journal']['conflicts'][0]['issue']['value']);
		$this->assertSame(expected: ['octocat'], actual: array_keys($data['journal']['unmapped']));
	}//end testAnAdministratorSeesTheLastRunAndItsConflicts()

	/**
	 * The journal keeps the latest conflicts, newest first, and each unmapped login once.
	 *
	 * @return void
	 */
	public function testTheJournalKeepsTheLatestOnlyAndEachLoginOnce(): void {
		$journal = new IssueSyncJournal(appConfig: $this->appConfig());
		for ($i = 1; $i <= (IssueSyncJournal::KEEP + 5); $i++) {
			$journal->recordConflict(caseId: 'case-'.$i, conflict: ['field' => 'body']);
		}

		$journal->recordUnmapped(logins: ['alice', 'bob']);
		$journal->recordUnmapped(logins: ['bob']);
		$journal->recordUnmapped(logins: []);

		$read = $journal->read();
		$this->assertCount(expectedCount: IssueSyncJournal::KEEP, haystack: $read['conflicts']);
		$this->assertSame(expected: 'case-'.(IssueSyncJournal::KEEP + 5), actual: $read['conflicts'][0]['caseId']);
		$this->assertSame(expected: ['bob', 'alice'], actual: array_keys($read['unmapped']));
	}//end testTheJournalKeepsTheLatestOnlyAndEachLoginOnce()

	/**
	 * A stored journal that is not JSON, or has the wrong shapes, reads as empty parts.
	 *
	 * @return void
	 */
	public function testABrokenJournalReadsAsEmptyParts(): void {
		$this->values[IssueSyncJournal::APP_CONFIG_KEY] = '{"lastRun":"x","conflicts":["x",{"field":"title"}],"unmapped":{"a":1,"b":"2026-12-19T10:00:00Z"}}';

		$read = (new IssueSyncJournal(appConfig: $this->appConfig()))->read();

		$this->assertNull(actual: $read['lastRun']);
		$this->assertSame(expected: [['field' => 'title']], actual: $read['conflicts']);
		$this->assertSame(expected: ['b' => '2026-12-19T10:00:00Z'], actual: $read['unmapped']);
	}//end testABrokenJournalReadsAsEmptyParts()

	/**
	 * REQ-ITS-001 from the screen: the configuration is stored with unknown keys dropped and read
	 * back as the sync reads it.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 *
	 * @return void
	 */
	public function testTheScreenStoresTheConfigurationWithoutUnknownKeys(): void {
		$response = $this->controller()->update(configuration: ['repositories' => ['Example-Org/Example-Repo'], 'dryRun' => true, 'token' => 'ghp_not-kept']);

		$this->assertSame(expected: 200, actual: $response->getStatus());
		$this->assertSame(expected: ['repositories' => ['Example-Org/Example-Repo'], 'dryRun' => true], actual: $response->getData()['configuration']);
		$config = (new IssueSyncSettings(appConfig: $this->appConfig()))->current();
		$this->assertTrue(condition: $config->inScope(repository: 'example-org/example-repo'));
		$this->assertTrue(condition: $config->dryRun);
		$this->assertStringNotContainsString(needle: 'ghp_', haystack: $this->values['issue_tracker_sync']);
	}//end testTheScreenStoresTheConfigurationWithoutUnknownKeys()

	/**
	 * A configuration that is not an object is refused and nothing is stored.
	 *
	 * @return void
	 */
	public function testAConfigurationThatIsNotAnObjectIsRefused(): void {
		$response = $this->controller()->update(configuration: 'repositories');

		$this->assertSame(expected: 400, actual: $response->getStatus());
		$this->assertSame(expected: [], actual: $this->values);
	}//end testAConfigurationThatIsNotAnObjectIsRefused()
	/**
	 * A finished poll run lands in the journal with its result per repository.
	 *
	 * @return void
	 */
	public function testThePollRunnerRecordsItsRun(): void {
		$this->values['issue_tracker_sync'] = '{"repositories":["example-org/example-repo"],"credentialId":"cred-1","dryRun":true}';
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, $pem);
		$broker = new class((string) json_encode(['appId' => '123', 'installationId' => '456', 'privateKeyPem' => $pem])) {
			/**
			 * Constructor.
			 *
			 * @param string $secret The answer.
			 */
			public function __construct(private readonly string $secret) {
			}//end __construct()

			/**
			 * The broker's resolve call.
			 *
			 * @param string $id    The credential id.
			 * @param string $appId The calling app.
			 *
			 * @return string
			 */
			public function resolveInjectable(string $id, string $appId): string {
				return $this->secret;
			}//end resolveInjectable()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($broker);
		$http = $this->createMock(originalClassName: ClientInterface::class);
		$http->method('request')->willReturnCallback(
			static function (string $method, string $url): Response {
				if (str_ends_with($url, '/access_tokens') === true) {
					return new Response(status: 201, body: (string) json_encode(['token' => 'inst-token', 'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 3600)]));
				}

				return new Response(status: 200, body: '[]');
			}
		);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$runner = new IssuePollRunner(
			settings: new IssueSyncSettings(appConfig: $this->appConfig()),
			adapters: new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $container), logger: $logger),
			poller: new IssuePoller(
				inbound: new InboundIssueSync(
					store: $this->createMock(originalClassName: IssueCaseStore::class),
					mapper: new IssueCaseMapper(),
					deliveries: new ProcessedDeliveries(cacheFactory: $this->createMock(originalClassName: ICacheFactory::class)),
					state: $this->syncState(),
				),
				cursors: new PollCursors(appConfig: $this->appConfig()),
				logger: $logger
			)
		);

		$runner->run(http: $http);

		$lastRun = (new IssueSyncJournal(appConfig: $this->appConfig()))->read()['lastRun'];
		$this->assertTrue(condition: $lastRun['dryRun']);
		$this->assertSame(expected: ['result' => 'polled', 'fetched' => 0, 'outcomes' => [], 'reason' => null], actual: $lastRun['repositories']['example-org/example-repo']);
	}//end testThePollRunnerRecordsItsRun()
}//end class

<?php

/**
 * Tests for publishing a case as a new issue (case-publish-to-github, REQ-ITS-010).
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
use OCA\Integriq\Service\IssueTrackerSync\CasePublishRunner;
use OCA\Integriq\Service\IssueTrackerSync\CasePublisher;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\PublishCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueAdapter;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\OutboundTarget;
use OCA\Integriq\Service\IssueTrackerSync\PublishCandidate;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudget;
use OCA\Integriq\Service\OutboundContentGuard\DenylistSource;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Container\ContainerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The publisher against a recorded GitHub API (example repositories only).
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class CasePublisherTest extends TestCase {
	use SyncStateDoubles;

	/**
	 * The requests the recorded API received: method, URL and JSON body.
	 *
	 * @var list<array{0: string, 1: string, 2: mixed}>
	 */
	private array $sent = [];

	/**
	 * App-config values the sync state wrote.
	 *
	 * @var array<string, string>
	 */
	private array $stateValues = [];

	/**
	 * A target on a recorded API that answers a create with issue 7.
	 *
	 * @param array<string, mixed> $config Extra configuration.
	 *
	 * @return OutboundTarget
	 */
	private function target(array $config=[]): OutboundTarget {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options): Response {
				$this->sent[] = [$method, $url, ($options['json'] ?? null)];
				return new Response(status: 201, body: '{"number": 7, "html_url": "https://github.com/example-org/example-repo/issues/7", "title": "t", "body": "b", "state": "open", "labels": []}');
			}
		);
		$adapter = new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 'installation-token', budget: new RequestBudget());

		return new OutboundTarget(adapter: $adapter, config: IssueSyncConfig::fromArray(data: $config + ['adapter' => 'github', 'repositories' => ['example-org/example-repo', 'example-private/internal-repo'], 'privateOwner' => 'example-private']));
	}//end target()

	/**
	 * A publisher with an empty denylist.
	 *
	 * @return CasePublisher
	 */
	private function publisher(): CasePublisher {
		$source = $this->createMock(originalClassName: DenylistSource::class);
		$source->method('entries')->willReturn([]);
		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getSystemValueString')->willReturn('test-secret');
		$guard = new OutboundContentGuard(denylist: $source, config: $config, logger: $this->createMock(originalClassName: LoggerInterface::class));

		return new CasePublisher(guard: $guard, state: $this->syncState(values: $this->stateValues), logger: $this->createMock(originalClassName: LoggerInterface::class));
	}//end publisher()

	/**
	 * A ready candidate with a clean body.
	 *
	 * @param array<string, mixed> $values Overrides of the constructor arguments.
	 *
	 * @return PublishCandidate
	 */
	private static function candidate(array $values=[]): PublishCandidate {
		return new PublishCandidate(...($values + [
			'caseId' => 'c-1',
			'externalKey' => 'EX-1',
			'title' => 'Export fails on empty register',
			'body' => 'The export stops when a register has no schemas.',
			'comments' => [],
			'labels' => ['bug'],
			'target' => 'example-org/example-repo',
			'ready' => true,
		]));
	}//end candidate()

	/**
	 * Scenario "A ready case becomes a linked issue".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-ready-case-becomes-a-linked-issue
	 */
	public function testAReadyCaseBecomesALinkedIssue(): void {
		$outcome = $this->publisher()->publish(target: $this->target(), candidate: self::candidate());

		$this->assertSame(expected: CasePublisher::PUBLISHED, actual: $outcome['outcome']);
		$this->assertSame(expected: 7, actual: $outcome['number']);
		$this->assertSame(expected: 'github:example-org/example-repo#7', actual: $outcome['reference']);
		$this->assertSame(expected: 'https://github.com/example-org/example-repo/issues/7', actual: $outcome['url']);
		$this->assertCount(expectedCount: 1, haystack: $this->sent);
		[$method, $url, $json] = $this->sent[0];
		$this->assertSame(expected: ['POST', 'https://api.github.com/repos/example-org/example-repo/issues'], actual: [$method, $url]);
		$this->assertSame(expected: ['bug'], actual: $json['labels']);
		$this->assertStringContainsString(needle: 'Imported from EX-1.', haystack: $json['body']);
		$this->assertNotSame(expected: [], actual: $this->stateValues, message: 'the hashes of what was written are recorded');
		$this->assertSame(expected: 'c-1', actual: $this->syncState(values: $this->stateValues)->published()->caseOf(reference: 'github:example-org/example-repo#7'), message: 'the issue is tied to its case before the link is saved');

		$again = $this->publisher()->publish(target: $this->target(), candidate: self::candidate(values: ['reference' => $outcome['reference']]));
		$this->assertSame(expected: [CasePublisher::SKIPPED, 'already linked'], actual: [$again['outcome'], $again['reason']]);
		$this->assertCount(expectedCount: 1, haystack: $this->sent);
	}//end testAReadyCaseBecomesALinkedIssue()

	/**
	 * A publish retried after the case save failed (the case still unlinked) links the case to the
	 * issue it already made, and sends nothing: GitHub never gets a second issue for one case.
	 *
	 * @return void
	 */
	public function testARetryAfterAFailedCaseSaveCreatesNoSecondIssue(): void {
		$first = $this->publisher()->publish(target: $this->target(), candidate: self::candidate());
		$retry = $this->publisher()->publish(target: $this->target(), candidate: self::candidate());

		$this->assertCount(expectedCount: 1, haystack: $this->sent, message: 'one create for one case');
		$this->assertSame(expected: CasePublisher::PUBLISHED, actual: $retry['outcome']);
		$this->assertSame(
			expected: [$first['number'], $first['url'], $first['reference'], $first['repository']],
			actual: [$retry['number'], $retry['url'], $retry['reference'], $retry['repository']]
		);

		$other = $this->publisher()->publish(target: $this->target(), candidate: self::candidate(values: ['caseId' => 'c-2']));
		$this->assertSame(expected: CasePublisher::PUBLISHED, actual: $other['outcome']);
		$this->assertCount(expectedCount: 2, haystack: $this->sent, message: 'another case still gets its own issue');
	}//end testARetryAfterAFailedCaseSaveCreatesNoSecondIssue()

	/**
	 * Scenario "A body with personal data goes to review instead".
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-body-with-personal-data-goes-to-review-instead
	 */
	public function testABodyWithPersonalDataGoesToReview(): void {
		$outcome = $this->publisher()->publish(target: $this->target(), candidate: self::candidate(values: ['body' => 'Contact: j.jansen@voorbeeldgemeente.nl']));

		$this->assertSame(expected: CasePublisher::NEEDS_REVIEW, actual: $outcome['outcome']);
		$this->assertStringContainsString(needle: '[REDACTED:email]', haystack: $outcome['proposal']['body']);
		$this->assertSame(expected: 'email', actual: $outcome['findings'][0]['type']);
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testABodyWithPersonalDataGoesToReview()

	/**
	 * An approved redacted version is published as it is, without a second guard round.
	 *
	 * @return void
	 */
	public function testAnApprovedVersionIsPublishedAsItIs(): void {
		$approved = ['title' => 'Export fails', 'body' => 'Contact: [REDACTED:email]'];
		$outcome  = $this->publisher()->publish(target: $this->target(), candidate: self::candidate(values: ['approved' => $approved]));

		$this->assertSame(expected: CasePublisher::PUBLISHED, actual: $outcome['outcome']);
		$this->assertSame(expected: 'Contact: [REDACTED:email]', actual: $this->sent[0][2]['body']);
	}//end testAnApprovedVersionIsPublishedAsItIs()

	/**
	 * Scenario "A dry run lists the planned issues": archive and private targets.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-a-dry-run-lists-the-planned-issues
	 */
	public function testADryRunListsThePlannedIssues(): void {
		$candidates = [self::candidate(), self::candidate(values: ['caseId' => 'c-2', 'target' => 'archive']), self::candidate(values: ['caseId' => 'c-3', 'target' => 'private:internal-repo'])];
		$publisher  = $this->publisher();
		$target     = $this->target(config: ['dryRun' => true]);
		$outcomes   = array_map(static fn ($candidate): array => $publisher->publish(target: $target, candidate: $candidate), $candidates);

		$this->assertSame(expected: [CasePublisher::PLANNED, CasePublisher::SKIPPED, CasePublisher::PLANNED], actual: array_column($outcomes, 'outcome'));
		$this->assertSame(expected: 'archived', actual: $outcomes[1]['reason']);
		$this->assertSame(expected: 'example-private/internal-repo', actual: $outcomes[2]['repository']);
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testADryRunListsThePlannedIssues()

	/**
	 * Cases that may not be published are skipped with their reason.
	 *
	 * @return void
	 */
	public function testSkipReasons(): void {
		$cases = [
			'not ready to publish' => ['ready' => false],
			'no publish target' => ['target' => null],
			'publish target names no repository' => ['target' => 'not a repository'],
			'repository not in the sync scope' => ['target' => 'example-org/other-repo'],
		];
		foreach ($cases as $reason => $values) {
			$outcome = $this->publisher()->publish(target: $this->target(), candidate: self::candidate(values: $values));
			$this->assertSame(expected: $reason, actual: ($outcome['reason'] ?? null), message: $reason);
		}

		$noOwner = $this->publisher()->publish(target: $this->target(config: ['privateOwner' => null]), candidate: self::candidate(values: ['target' => 'private:x']));
		$this->assertSame(expected: 'publish target names no repository', actual: $noOwner['reason']);
		$this->assertSame(expected: [], actual: $this->sent);
	}//end testSkipReasons()

	/**
	 * The notes are folded into the body and pass the guard with it.
	 *
	 * @return void
	 */
	public function testNotesAreFoldedIntoTheBody(): void {
		$candidate = self::candidate(values: ['comments' => [['author' => 'reviewer', 'at' => '2026-12-01', 'text' => 'Seen on two instances.']]]);
		$body      = CasePublisher::body(candidate: $candidate);

		$this->assertStringContainsString(needle: "<details>\n<summary>1 earlier comments</summary>", haystack: $body);
		$this->assertStringContainsString(needle: 'Seen on two instances.', haystack: $body);

		$leaky   = self::candidate(values: ['comments' => [['author' => 'reviewer', 'at' => '2026-12-01', 'text' => 'wachtwoord: Zomer'.'2024!x']]]);
		$outcome = $this->publisher()->publish(target: $this->target(), candidate: $leaky);
		$this->assertSame(expected: CasePublisher::NEEDS_REVIEW, actual: $outcome['outcome']);
	}//end testNotesAreFoldedIntoTheBody()

	/**
	 * Without a configured scope or App connection the runner loads, sends and saves nothing.
	 *
	 * @return void
	 */
	public function testTheRunnerDoesNothingWithoutAnAdapter(): void {
		$logger    = $this->createMock(originalClassName: LoggerInterface::class);
		$adapters  = new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $this->createMock(originalClassName: ContainerInterface::class)), logger: $logger);
		$objects   = $this->createMock(originalClassName: ObjectService::class);
		$objects->expects($this->never())->method('find');
		$store = $this->createMock(originalClassName: IssueCaseStore::class);
		$store->expects($this->never())->method('save');
		foreach (['{}', '{"repositories": ["example-org/example-repo"]}'] as $json) {
			$appConfig = $this->createMock(originalClassName: IAppConfig::class);
			$appConfig->method('getValueString')->willReturn($json);
			$runner = new CasePublishRunner(settings: new IssueSyncSettings(appConfig: $appConfig), adapters: $adapters, publisher: $this->publisher(), mapper: new PublishCaseMapper(), store: $store, objectService: $objects, notes: $this->createMock(originalClassName: NoteReaderInterface::class));

			$this->assertSame(expected: [], actual: $runner->run(caseIds: ['c-1']), message: $json);
		}
	}//end testTheRunnerDoesNothingWithoutAnAdapter()

	/**
	 * The runner end to end: App credential from the broker, an installation token, one issue
	 * created for a ready case and its link saved; a case under review sends nothing.
	 *
	 * @return void
	 */
	public function testTheRunnerPublishesAReadyCaseWithTheAppToken(): void {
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
		$sent   = [];
		$bodies = [];
		$http   = $this->createMock(originalClassName: ClientInterface::class);
		$http->method('request')->willReturnCallback(
			static function (string $method, string $url, array $options) use (&$sent, &$bodies): Response {
				if (str_ends_with($url, '/access_tokens') === true) {
					return new Response(status: 201, body: (string) json_encode(['token' => 'inst-token', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (time() + 3600))]));
				}

				$sent[] = [$method, $url, $options['headers']['Authorization'] ?? null];
				$bodies[] = (string) ($options['json']['body'] ?? '');
				return new Response(status: 201, body: '{"number": 7, "html_url": "https://github.com/example-org/example-repo/issues/7", "state": "open"}');
			}
		);
		$cases = [
			'c-1' => ['title' => 'Export fails', 'description' => 'Clean body.', 'properties' => [['name' => 'publishTarget', 'value' => 'example-org/example-repo'], ['name' => 'publicatieStatus', 'value' => 'klaar']]],
			'c-2' => ['title' => 'Login', 'description' => 'BSN 111222333', 'properties' => [['name' => 'publishTarget', 'value' => 'example-org/example-repo'], ['name' => 'publicatieStatus', 'value' => 'klaar']]],
		];
		$objects = $this->createMock(originalClassName: ObjectService::class);
		$objects->method('find')->willReturnCallback(
			static function (string $id) use ($cases): ?ObjectEntity {
				if (isset($cases[$id]) === false) {
					return null;
				}

				$entity = new ObjectEntity();
				$entity->setObject(object: $cases[$id]);
				return $entity;
			}
		);
		$saved = [];
		$store = $this->createMock(originalClassName: IssueCaseStore::class);
		$store->method('save')->willReturnCallback(
			static function ($config, array $case) use (&$saved): string {
				$saved[$case['id']] = $case['fields'];
				return $case['id'];
			}
		);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('{"repositories": ["example-org/example-repo"], "credentialId": "cred-1"}');
		$logger   = $this->createMock(originalClassName: LoggerInterface::class);
		$adapters = new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $container), logger: $logger);
		$notes    = $this->createMock(originalClassName: NoteReaderInterface::class);
		$notes->method('getNotesForObject')->willReturnCallback(
			static fn (string $objectUuid): array => $objectUuid !== 'c-1' ? [] : [
				['message' => 'Second, public.', 'actorDisplayName' => 'Bea', 'createdAt' => '2026-12-02T10:00:00+00:00', 'visibility' => 'public'],
				['message' => 'Internal: client name here.', 'actorDisplayName' => 'Bea', 'createdAt' => '2026-12-01T12:00:00+00:00', 'visibility' => 'internal'],
				['message' => 'First, public.', 'actorId' => 'ann', 'createdAt' => '2026-12-01T09:00:00+00:00', 'visibility' => 'public'],
				['message' => '  ', 'actorDisplayName' => 'Bea', 'createdAt' => '2026-12-03T09:00:00+00:00', 'visibility' => 'public'],
			]
		);
		$runner   = new CasePublishRunner(settings: new IssueSyncSettings(appConfig: $appConfig), adapters: $adapters, publisher: $this->publisher(), mapper: new PublishCaseMapper(), store: $store, objectService: $objects, notes: $notes);

		$outcomes = $runner->run(caseIds: ['c-1', 'c-2', 'c-missing'], http: $http);

		$this->assertSame(expected: [CasePublisher::PUBLISHED, CasePublisher::NEEDS_REVIEW], actual: array_column($outcomes, 'outcome'));
		$this->assertSame(expected: [['POST', 'https://api.github.com/repos/example-org/example-repo/issues', 'Bearer inst-token']], actual: $sent);
		$this->assertSame(expected: 'github:example-org/example-repo#7', actual: $saved['c-1']['externalReference']);
		// The case's public notes are folded into the body oldest first; an internal or empty note is not.
		$this->assertStringContainsString(needle: '2 earlier comments', haystack: $bodies[0]);
		$this->assertLessThan(expected: strpos($bodies[0], 'Second, public.'), actual: strpos($bodies[0], 'First, public.'));
		$this->assertStringContainsString(needle: '**ann**', haystack: $bodies[0]);
		$this->assertStringNotContainsString(needle: 'Internal', haystack: $bodies[0]);
		$review = array_column($saved['c-2']['properties'], 'value', 'name');
		$this->assertSame(expected: 'review-nodig', actual: $review['publicatieStatus']);
		$this->assertSame(expected: 'BSN [REDACTED:bsn]', actual: $review['publicatieVoorstel']['body']);
	}//end testTheRunnerPublishesAReadyCaseWithTheAppToken()
}//end class

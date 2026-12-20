<?php

/**
 * Tests for the detection and deferral of case changes that write back to their issues.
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

use OCA\Integriq\BackgroundJob\IssueWriteBackJob;
use OCA\Integriq\EventListener\IssueCaseWriteBackListener;
use OCA\Integriq\EventListener\IssueNoteWriteBackListener;
use OCA\Integriq\Service\IssueTrackerSync\CaseChangeDetector;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\IssueTrackerSync\InboundWriteGuard;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueNoteComment;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\IssueWriteBackEntries;
use OCA\Integriq\Service\IssueTrackerSync\IssueWriteBackRunner;
use OCA\Integriq\Service\IssueTrackerSync\OutboundIssueSync;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectNoteAddedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Kernel\Contracts\Core\ActorForwardedRunInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Service\Deferral\ListenerDeferralService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * REQ-ITS-005 (which changes write back) and REQ-ITS-007 (an inbound save is not answered).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueWriteBackTest extends TestCase {
	use SyncStateDoubles;

	private const CONFIG = '{"repositories": ["example-org/example-repo"], "credentialId": "cred-1"}';

	/**
	 * A synced case of issue 42.
	 *
	 * @param array<string, mixed> $values Values over the defaults.
	 *
	 * @return array<string, mixed>
	 */
	private static function caseOf(array $values=[]): array {
		return $values + [
			'title' => 'Title',
			'description' => 'Body',
			'status' => 'Nieuw',
			'externalReference' => 'github:example-org/example-repo#42',
			'properties' => [['name' => 'eigen', 'value' => 'x'], ['name' => 'labels', 'value' => '["bug"]']],
		];
	}//end caseOf()

	/**
	 * The scenario configuration.
	 *
	 * @return IssueSyncConfig
	 */
	private static function config(): IssueSyncConfig {
		return IssueSyncConfig::fromJson(json: self::CONFIG);
	}//end config()

	/**
	 * Settings that answer with a stored configuration.
	 *
	 * @param string $json The stored configuration.
	 *
	 * @return IssueSyncSettings
	 */
	private function settings(string $json): IssueSyncSettings {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($json);

		return new IssueSyncSettings(appConfig: $appConfig);
	}//end settings()

	/**
	 * An object entity holding data.
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject(object: $data);

		return $entity;
	}//end entity()

	/**
	 * A note-comment source that never finds a case.
	 *
	 * @return IssueNoteComment
	 */
	private function noComments(): IssueNoteComment {
		return new IssueNoteComment(cases: $this->createMock(originalClassName: IssueCaseStore::class), notes: $this->createMock(originalClassName: NoteReaderInterface::class), detector: new CaseChangeDetector());
	}//end noComments()

	/**
	 * A note-comment source over one case reference and one note text.
	 *
	 * @param string|null $reference The case's reference.
	 * @param string      $message   The note text.
	 *
	 * @return IssueNoteComment
	 */
	private function comments(?string $reference, string $message): IssueNoteComment {
		$cases = $this->createMock(originalClassName: IssueCaseStore::class);
		$cases->method('referenceOf')->willReturnCallback(static fn (string $caseId): ?string => ($caseId === 'case-1' ? $reference : null));
		$notes = $this->createMock(originalClassName: NoteReaderInterface::class);
		$notes->method('getNote')->with(7)->willReturn(['id' => 7, 'message' => $message]);

		return new IssueNoteComment(cases: $cases, notes: $notes, detector: new CaseChangeDetector());
	}//end comments()

	/**
	 * A public note on a synced case becomes the comment for its issue.
	 *
	 * @return void
	 */
	public function testANoteOnASyncedCaseBecomesItsComment(): void {
		$entry = ['caseId' => 'case-1', 'noteId' => '7'];

		$this->assertSame(
			expected: ['repository' => 'example-org/example-repo', 'number' => 42, 'body' => 'Fixed in the next release.'],
			actual: $this->comments(reference: 'github:example-org/example-repo#42', message: "  Fixed in the next release.\n")->commentFor(config: self::config(), entry: $entry)
		);
		$this->assertNull(actual: $this->comments(reference: null, message: 'x')->commentFor(config: self::config(), entry: $entry));
		$this->assertNull(actual: $this->comments(reference: 'github:example-org/other-repo#42', message: 'x')->commentFor(config: self::config(), entry: $entry));
		$this->assertNull(actual: $this->comments(reference: 'github:example-org/example-repo#42', message: '   ')->commentFor(config: self::config(), entry: $entry));
	}//end testANoteOnASyncedCaseBecomesItsComment()

	/**
	 * Scenario "An internal note stays in the case": only a public note is deferred.
	 *
	 * @return void
	 */
	public function testOnlyAPublicNoteIsDeferred(): void {
		$deferral = $this->createMock(originalClassName: ListenerDeferralService::class);
		$deferral->expects($this->once())->method('defer')->with(IssueWriteBackJob::class, ['caseId' => 'case-1', 'noteId' => '7']);
		$listener = new IssueNoteWriteBackListener(entries: new IssueWriteBackEntries(settings: $this->settings(json: self::CONFIG), detector: new CaseChangeDetector()), deferral: $deferral);
		$public   = new ObjectNoteAddedEvent(objectUuid: 'case-1', noteId: '7', actorType: 'users', actorId: 'jan', visibility: 'public');

		$listener->handle(event: new ObjectNoteAddedEvent(objectUuid: 'case-1', noteId: '8', actorType: 'users', actorId: 'jan', visibility: 'internal'));
		$listener->handle(event: new ObjectCreatedEvent(object: self::entity(data: self::caseOf())));
		(new InboundWriteGuard())->during(write: static fn () => $listener->handle(event: $public));
		(new IssueNoteWriteBackListener(entries: new IssueWriteBackEntries(settings: $this->settings(json: '{}'), detector: new CaseChangeDetector()), deferral: $deferral))->handle(event: $public);
		$listener->handle(event: $public);
	}//end testOnlyAPublicNoteIsDeferred()

	/**
	 * The runner end to end: App credential from the broker, an installation token, then the comment
	 * for a deferred note and the PATCH for a deferred field change, against a recorded API.
	 *
	 * @return void
	 */
	public function testTheRunnerPostsANoteAndPatchesAChangeWithTheAppToken(): void {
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
		$sent = [];
		$http = $this->createMock(originalClassName: \GuzzleHttp\ClientInterface::class);
		$http->method('request')->willReturnCallback(
			static function (string $method, string $url, array $options) use (&$sent): \GuzzleHttp\Psr7\Response {
				if (str_ends_with($url, '/access_tokens') === true) {
					return new \GuzzleHttp\Psr7\Response(status: 201, body: (string) json_encode(['token' => 'inst-token', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]));
				}

				$sent[] = [$method, $url, ($options['json'] ?? null)];
				return new \GuzzleHttp\Psr7\Response(status: 200, body: '{}');
			}
		);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$runner = new IssueWriteBackRunner(
			settings: $this->settings(json: self::CONFIG),
			adapters: new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $container), logger: $logger),
			outbound: new OutboundIssueSync(logger: $logger, state: $this->syncState()),
			comments: $this->comments(reference: 'github:example-org/example-repo#42', message: 'Done.')
		);

		$this->assertSame(expected: ['comment' => 'Done.'], actual: $runner->run(change: ['caseId' => 'case-1', 'noteId' => '7'], http: $http));
		$this->assertSame(expected: ['title' => 'T'], actual: $runner->run(change: ['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => ['title' => 'T']], http: $http));
		$this->assertSame(expected: [], actual: $runner->run(change: ['caseId' => 'case-9', 'noteId' => '7'], http: $http));
		$this->assertSame(
			expected: [
				['POST', 'https://api.github.com/repos/example-org/example-repo/issues/42/comments', ['body' => 'Done.']],
				['PATCH', 'https://api.github.com/repos/example-org/example-repo/issues/42', ['title' => 'T']],
			],
			actual: $sent
		);
	}//end testTheRunnerPostsANoteAndPatchesAChangeWithTheAppToken()

	/**
	 * The changed fields of a synced case are detected, labels included.
	 *
	 * @return void
	 */
	public function testDetectsTheChangedFields(): void {
		$change = (new CaseChangeDetector())->detect(
			config: self::config(),
			versions: ['before' => self::caseOf(), 'after' => self::caseOf(values: ['status' => 'Afgehandeld', 'properties' => [['name' => 'labels', 'value' => '["bug","ready"]']]])]
		);

		$this->assertSame(
			expected: ['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => ['status' => 'Afgehandeld', 'labels' => '["bug","ready"]']],
			actual: $change
		);
	}//end testDetectsTheChangedFields()

	/**
	 * Nothing to write back: no change, no reference, another adapter, a repository out of scope.
	 *
	 * @return void
	 */
	public function testDetectsNothingWhenThereIsNothingToWrite(): void {
		$detector = new CaseChangeDetector();
		$config   = self::config();

		$this->assertNull(actual: $detector->detect(config: $config, versions: ['before' => self::caseOf(), 'after' => self::caseOf(values: ['other' => 'x'])]));
		$this->assertNull(actual: $detector->detect(config: $config, versions: ['before' => [], 'after' => ['title' => 'T']]));
		$this->assertNull(actual: $detector->detect(config: $config, versions: ['before' => [], 'after' => self::caseOf(values: ['externalReference' => 'gitlab:example-org/example-repo#42'])]));
		$this->assertNull(actual: $detector->detect(config: $config, versions: ['before' => [], 'after' => self::caseOf(values: ['externalReference' => 'github:example-org/other-repo#42'])]));
		$this->assertNull(actual: $detector->detect(config: $config, versions: ['before' => [], 'after' => self::caseOf(values: ['externalReference' => 'github:example-org/example-repo#0'])]));
	}//end testDetectsNothingWhenThereIsNothingToWrite()

	/**
	 * A value that is not a scalar compares as empty, and a case without labels as no labels.
	 *
	 * @return void
	 */
	public function testNonScalarValuesCompareAsEmpty(): void {
		$change = (new CaseChangeDetector())->detect(
			config: self::config(),
			versions: ['before' => self::caseOf(values: ['title' => ['not', 'text'], 'properties' => 'none']), 'after' => self::caseOf(values: ['title' => 'Now text', 'properties' => []])]
		);

		$this->assertSame(expected: ['title' => 'Now text'], actual: $change['changed'] ?? null);
	}//end testNonScalarValuesCompareAsEmpty()

	/**
	 * A case worker's change is deferred to the write-back job; GitHub is not called inline.
	 *
	 * @return void
	 */
	public function testTheListenerDefersAChangedCase(): void {
		$deferral = $this->createMock(originalClassName: ListenerDeferralService::class);
		$deferral->expects($this->once())->method('defer')->with(
			IssueWriteBackJob::class,
			['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => ['title' => 'New']]
		);
		$listener = new IssueCaseWriteBackListener(entries: new IssueWriteBackEntries(settings: $this->settings(json: self::CONFIG), detector: new CaseChangeDetector()), deferral: $deferral);

		$listener->handle(event: new ObjectUpdatedEvent(newObject: self::entity(data: self::caseOf(values: ['title' => 'New'])), oldObject: self::entity(data: self::caseOf())));
	}//end testTheListenerDefersAChangedCase()

	/**
	 * Scenario "The echo of an outbound write is ignored", first guard: a save the inbound sync makes
	 * is not written back; nor is a create, an update without its old version, an unconfigured sync
	 * or an unchanged case.
	 *
	 * @return void
	 */
	public function testTheListenerSkipsWhatIsNotACaseWorkersChange(): void {
		$deferral = $this->createMock(originalClassName: ListenerDeferralService::class);
		$deferral->expects($this->never())->method('defer');
		$changed  = new ObjectUpdatedEvent(newObject: self::entity(data: self::caseOf(values: ['title' => 'New'])), oldObject: self::entity(data: self::caseOf()));
		$listener = new IssueCaseWriteBackListener(entries: new IssueWriteBackEntries(settings: $this->settings(json: self::CONFIG), detector: new CaseChangeDetector()), deferral: $deferral);

		(new InboundWriteGuard())->during(write: static fn () => $listener->handle(event: $changed));
		$listener->handle(event: new ObjectCreatedEvent(object: self::entity(data: self::caseOf())));
		$listener->handle(event: new ObjectUpdatedEvent(newObject: self::entity(data: self::caseOf())));
		$listener->handle(event: new ObjectUpdatedEvent(newObject: self::entity(data: self::caseOf()), oldObject: self::entity(data: self::caseOf())));
		(new IssueCaseWriteBackListener(entries: new IssueWriteBackEntries(settings: $this->settings(json: '{}'), detector: new CaseChangeDetector()), deferral: $deferral))->handle(event: $changed);
	}//end testTheListenerSkipsWhatIsNotACaseWorkersChange()

	/**
	 * The guard is set only while the inbound write runs, also when it throws.
	 *
	 * @return void
	 */
	public function testTheGuardIsSetOnlyDuringTheWrite(): void {
		$guard = new InboundWriteGuard();
		$this->assertFalse(condition: $guard->active());
		$this->assertTrue(condition: $guard->during(write: static fn (): bool => (new InboundWriteGuard())->active()));
		try {
			$guard->during(write: static fn () => throw new RuntimeException(message: 'save failed'));
		} catch (RuntimeException) {
			// Expected.
		}

		$this->assertFalse(condition: $guard->active());
	}//end testTheGuardIsSetOnlyDuringTheWrite()

	/**
	 * Without a configured repository or credential the runner writes nothing and calls nothing.
	 *
	 * @return void
	 */
	public function testTheRunnerWritesNothingWithoutAnAdapter(): void {
		$logger   = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('no GitHub App credential'));
		$adapters = new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $this->createMock(originalClassName: ContainerInterface::class)), logger: $logger);
		$change   = ['repository' => 'example-org/example-repo', 'number' => 42, 'changed' => ['title' => 'T']];

		$none = new IssueWriteBackRunner(settings: $this->settings(json: '{}'), adapters: $adapters, outbound: new OutboundIssueSync(logger: $logger, state: $this->syncState()), comments: $this->noComments());
		$this->assertSame(expected: [], actual: $none->run(change: $change));
		$noCredential = new IssueWriteBackRunner(settings: $this->settings(json: '{"repositories": ["example-org/example-repo"]}'), adapters: $adapters, outbound: new OutboundIssueSync(logger: $logger, state: $this->syncState()), comments: $this->noComments());
		$this->assertSame(expected: [], actual: $noCredential->run(change: $change));
	}//end testTheRunnerWritesNothingWithoutAnAdapter()

	/**
	 * The job runs every entry and logs a failure by class name without stopping.
	 *
	 * @return void
	 */
	public function testTheJobRunsEveryEntryAndLogsAFailure(): void {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->expects($this->exactly(2))->method('getValueString')->willReturnOnConsecutiveCalls($this->throwException(new RuntimeException(message: 'secret detail')), '{}');
		$adapters = new GitHubAdapterFactory(credentials: new GitHubAppCredentialReader(container: $this->createMock(originalClassName: ContainerInterface::class)), logger: $this->createMock(originalClassName: LoggerInterface::class));
		$runner   = new IssueWriteBackRunner(settings: new IssueSyncSettings(appConfig: $appConfig), adapters: $adapters, outbound: new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class), state: $this->syncState()), comments: $this->noComments());
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Issue-tracker sync write-back failed (RuntimeException).');
		$forwarded = $this->createMock(originalClassName: ActorForwardedRunInterface::class);
		$forwarded->expects($this->once())->method('runForwarded')->willReturnCallback(
			static function (mixed $argument, string $job, callable $work): void {
				$work([['a' => 1], ['b' => 2]]);
			}
		);
		$job = new IssueWriteBackJob(time: $this->createMock(originalClassName: ITimeFactory::class), forwarded: $forwarded, runner: $runner, logger: $logger);

		(new ReflectionMethod(objectOrMethod: $job, method: 'run'))->invoke($job, ['entries' => []]);
	}//end testTheJobRunsEveryEntryAndLogsAFailure()
}//end class

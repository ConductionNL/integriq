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
use OCA\Integriq\Service\IssueTrackerSync\CaseChangeDetector;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAdapterFactory;
use OCA\Integriq\Service\IssueTrackerSync\GitHubAppCredentialReader;
use OCA\Integriq\Service\IssueTrackerSync\InboundWriteGuard;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\IssueWriteBackRunner;
use OCA\Integriq\Service\IssueTrackerSync\OutboundIssueSync;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCA\OpenRegister\Kernel\Contracts\Core\ActorForwardedRunInterface;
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
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueWriteBackTest extends TestCase {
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
	 * The changed fields of a synced case are detected, labels included.
	 *
	 * @return void
	 */
	public function testDetectsTheChangedFields(): void {
		$change = (new CaseChangeDetector())->detect(
			config: self::config(),
			before: self::caseOf(),
			after: self::caseOf(values: ['status' => 'Afgehandeld', 'properties' => [['name' => 'labels', 'value' => '["bug","ready"]']]])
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

		$this->assertNull(actual: $detector->detect(config: $config, before: self::caseOf(), after: self::caseOf(values: ['other' => 'x'])));
		$this->assertNull(actual: $detector->detect(config: $config, before: [], after: ['title' => 'T']));
		$this->assertNull(actual: $detector->detect(config: $config, before: [], after: self::caseOf(values: ['externalReference' => 'gitlab:example-org/example-repo#42'])));
		$this->assertNull(actual: $detector->detect(config: $config, before: [], after: self::caseOf(values: ['externalReference' => 'github:example-org/other-repo#42'])));
		$this->assertNull(actual: $detector->detect(config: $config, before: [], after: self::caseOf(values: ['externalReference' => 'github:example-org/example-repo#0'])));
	}//end testDetectsNothingWhenThereIsNothingToWrite()

	/**
	 * A value that is not a scalar compares as empty, and a case without labels as no labels.
	 *
	 * @return void
	 */
	public function testNonScalarValuesCompareAsEmpty(): void {
		$change = (new CaseChangeDetector())->detect(
			config: self::config(),
			before: self::caseOf(values: ['title' => ['not', 'text'], 'properties' => 'none']),
			after: self::caseOf(values: ['title' => 'Now text', 'properties' => []])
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
		$listener = new IssueCaseWriteBackListener(settings: $this->settings(json: self::CONFIG), detector: new CaseChangeDetector(), deferral: $deferral);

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
		$listener = new IssueCaseWriteBackListener(settings: $this->settings(json: self::CONFIG), detector: new CaseChangeDetector(), deferral: $deferral);

		(new InboundWriteGuard())->during(write: static fn () => $listener->handle(event: $changed));
		$listener->handle(event: new ObjectCreatedEvent(object: self::entity(data: self::caseOf())));
		$listener->handle(event: new ObjectUpdatedEvent(newObject: self::entity(data: self::caseOf())));
		$listener->handle(event: new ObjectUpdatedEvent(newObject: self::entity(data: self::caseOf()), oldObject: self::entity(data: self::caseOf())));
		(new IssueCaseWriteBackListener(settings: $this->settings(json: '{}'), detector: new CaseChangeDetector(), deferral: $deferral))->handle(event: $changed);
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

		$none = new IssueWriteBackRunner(settings: $this->settings(json: '{}'), adapters: $adapters, outbound: new OutboundIssueSync(logger: $logger));
		$this->assertSame(expected: [], actual: $none->run(change: $change));
		$noCredential = new IssueWriteBackRunner(settings: $this->settings(json: '{"repositories": ["example-org/example-repo"]}'), adapters: $adapters, outbound: new OutboundIssueSync(logger: $logger));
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
		$runner   = new IssueWriteBackRunner(settings: new IssueSyncSettings(appConfig: $appConfig), adapters: $adapters, outbound: new OutboundIssueSync(logger: $this->createMock(originalClassName: LoggerInterface::class)));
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

<?php

/**
 * Tests for the timed job that runs the Jira and Tempo sync.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\BackgroundJob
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

namespace OCA\Integriq\Tests\Unit\BackgroundJob;

use OCA\Integriq\BackgroundJob\JiraTempoSyncJob;
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUps;
use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use OCA\Integriq\Service\JiraTempoSync\JiraTempoSyncRun;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookRegistration;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookSecret;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\SourceWriter;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The job runs every 15 minutes, never twice at once, and a failing step is logged by its exception
 * class without stopping the steps after it. Its collaborators are final, so real ones run over
 * mocked interfaces and a mocked app config.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraTempoSyncJobTest extends TestCase {
	/**
	 * An app config whose reads answer the default, or throw when $failing is set.
	 *
	 * @param bool $failing Whether every read throws.
	 *
	 * @return IAppConfig
	 */
	private function appConfig(bool $failing = false): IAppConfig {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($failing): string {
				if ($failing === true) {
					throw new RuntimeException('config store down');
				}

				return $default;
			}
		);

		return $appConfig;
	}//end appConfig()

	/**
	 * A real sync run over mocked interfaces; the reader must not be called while the sync is disabled.
	 *
	 * @param IAppConfig $appConfig The app config.
	 *
	 * @return JiraTempoSyncRun
	 */
	private function syncRun(IAppConfig $appConfig): JiraTempoSyncRun {
		$reader = $this->createMock(originalClassName: SourceReader::class);
		$reader->expects($this->never())->method($this->anything());

		return new JiraTempoSyncRun(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: $reader,
			upserter: $this->createMock(originalClassName: ObjectUpserter::class),
			followUps: new CaseFollowUps(
				notes: $this->createMock(originalClassName: NoteSink::class),
				follows: $this->createMock(originalClassName: FollowSink::class)
			),
			logger: new NullLogger(),
			cases: new JiraIssueCases(relations: new JiraCaseRelations(index: $this->createMock(originalClassName: CaseIndex::class)))
		);
	}//end syncRun()

	/**
	 * A real Jira webhook registration over mocked interfaces.
	 *
	 * @param IAppConfig $appConfig The app config.
	 *
	 * @return JiraWebhookRegistration
	 */
	private function webhook(IAppConfig $appConfig): JiraWebhookRegistration {
		return new JiraWebhookRegistration(
			settings: new SyncSettings(appConfig: $appConfig),
			secrets: $this->createMock(originalClassName: JiraWebhookSecret::class),
			writer: $this->createMock(originalClassName: SourceWriter::class),
			appConfig: $appConfig,
			urls: $this->createMock(originalClassName: IURLGenerator::class)
		);
	}//end webhook()

	/**
	 * The job runs every 900 seconds and refuses parallel runs.
	 *
	 * @return void
	 */
	public function testRunsEveryFifteenMinutesAndNeverInParallel(): void {
		$job = new JiraTempoSyncJob(
			time: $this->createMock(originalClassName: ITimeFactory::class),
			run: $this->syncRun(appConfig: $this->appConfig()),
			logger: new NullLogger()
		);

		$this->assertSame(expected: 900, actual: JiraTempoSyncJob::INTERVAL);
		$this->assertSame(expected: 900, actual: $job->getInterval());
		$this->assertFalse(condition: $job->getAllowParallelRuns());
	}//end testRunsEveryFifteenMinutesAndNeverInParallel()

	/**
	 * A disabled sync runs cleanly: nothing is logged as failed, and the webhook outcome is logged.
	 *
	 * @return void
	 */
	public function testADisabledSyncLogsTheWebhookOutcomeAndNoFailure(): void {
		$appConfig = $this->appConfig();
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$logger->expects($this->once())->method('info')
			->with('jira-tempo-sync.webhook.registration', ['outcome' => 'absent']);

		$job = new JiraTempoSyncJob(
			time: $this->createMock(originalClassName: ITimeFactory::class),
			run: $this->syncRun(appConfig: $appConfig),
			logger: $logger,
			webhook: $this->webhook(appConfig: $appConfig)
		);
		$job->run(argument: null);
	}//end testADisabledSyncLogsTheWebhookOutcomeAndNoFailure()

	/**
	 * Without registrations or a CRM read, only the sync itself runs and nothing is logged.
	 *
	 * @return void
	 */
	public function testWithoutOptionalStepsNothingIsLogged(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$logger->expects($this->never())->method('info');

		$job = new JiraTempoSyncJob(
			time: $this->createMock(originalClassName: ITimeFactory::class),
			run: $this->syncRun(appConfig: $this->appConfig()),
			logger: $logger
		);
		$job->run(argument: null);
	}//end testWithoutOptionalStepsNothingIsLogged()

	/**
	 * Each failing step is logged with its event and exception class, and the job does not throw.
	 *
	 * @return void
	 */
	public function testEveryFailingStepIsLoggedAndTheNextStillRuns(): void {
		$appConfig = $this->appConfig(failing: true);
		$errors = [];
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->never())->method('info');
		$logger->method('error')->willReturnCallback(
			static function (string $message, array $context) use (&$errors): void {
				$errors[] = [$message, $context];
			}
		);

		$job = new JiraTempoSyncJob(
			time: $this->createMock(originalClassName: ITimeFactory::class),
			run: $this->syncRun(appConfig: $appConfig),
			logger: $logger,
			webhook: $this->webhook(appConfig: $appConfig)
		);
		$job->run(argument: null);

		$this->assertSame(
			expected: [
				['jira-tempo-sync.webhook.registration.failed', ['exception' => RuntimeException::class]],
				['jira-tempo-sync.run.failed', ['exception' => RuntimeException::class]],
			],
			actual: $errors
		);
	}//end testEveryFailingStepIsLoggedAndTheNextStillRuns()
}//end class

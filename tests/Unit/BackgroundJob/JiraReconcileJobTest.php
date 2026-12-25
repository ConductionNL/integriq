<?php

/**
 * Tests for JiraReconcileJob, the weekly Jira and Tempo reconcile.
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

use OCA\Integriq\BackgroundJob\JiraReconcileJob;
use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\JiraReconcile;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\SourceReader;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoReconcile;
use OCA\Integriq\Service\JiraTempoSync\TimeEntryIndex;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * The job runs the case reconcile, then the time-entry reconcile for today, and
 * a failure is logged by exception class without stopping the cron pass.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraReconcileJobTest extends TestCase {

	/**
	 * What was logged: [level, message, context].
	 *
	 * @var list<array{0:string,1:string,2:array<string,mixed>}>
	 */
	private array $logged = [];

	/**
	 * The job over the given settings and reader.
	 *
	 * @param array<string, mixed> $settings The stored sync settings.
	 * @param SourceReader|null $reader The Jira/Tempo reader, or one that is never called.
	 *
	 * @return JiraReconcileJob
	 */
	private function job(array $settings, ?SourceReader $reader = null): JiraReconcileJob {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => ($key === SyncSettings::SETTINGS_KEY) ? (string)json_encode($settings) : $default
		);
		$syncSettings = new SyncSettings(appConfig: $appConfig);

		if ($reader === null) {
			$reader = $this->createMock(SourceReader::class);
			$reader->expects($this->never())->method('get');
		}

		$logger = new class($this->logged) extends AbstractLogger {
			/**
			 * Constructor.
			 *
			 * @param array $logged Collects the log lines.
			 */
			public function __construct(
				private array &$logged,
			) {
			}

			/**
			 * Record one log line.
			 *
			 * @param mixed $level The level.
			 * @param string|Stringable $message The message.
			 * @param array $context The context.
			 *
			 * @return void
			 */
			public function log($level, string|Stringable $message, array $context = []): void {
				$this->logged[] = [(string)$level, (string)$message, $context];
			}
		};

		$upserter = $this->createMock(ObjectUpserter::class);
		$upserter->expects($this->never())->method('upsert');

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1798000000);

		return new JiraReconcileJob(
			time: $time,
			reconcile: new JiraReconcile(settings: $syncSettings, reader: $reader, cases: $this->createMock(CaseIndex::class), upserter: $upserter, logger: $logger),
			tempoReconcile: new TempoReconcile(settings: $syncSettings, reader: $reader, entries: $this->createMock(TimeEntryIndex::class), upserter: $upserter, logger: $logger),
			logger: $logger
		);
	}//end job()

	/**
	 * The job runs weekly and never twice at once.
	 *
	 * @return void
	 */
	public function testTheJobIsWeeklyAndNotParallel(): void {
		$job = $this->job(settings: ['enabled' => false]);

		self::assertSame(604800, JiraReconcileJob::INTERVAL);
		self::assertSame(JiraReconcileJob::INTERVAL, $job->getInterval());
		self::assertFalse($job->getAllowParallelRuns());
	}//end testTheJobIsWeeklyAndNotParallel()

	/**
	 * While the sync is off both reconciles report `disabled` and nothing is read or written.
	 *
	 * @return void
	 */
	public function testWhileDisabledBothReconcilesSkip(): void {
		$this->job(settings: ['enabled' => false])->run(null);

		$messages = array_map(static fn (array $line): array => [$line[1], $line[2]], $this->logged);
		self::assertContains(['jira-tempo-sync.reconcile', ['skipped' => 'disabled']], $messages);
		self::assertContains(['jira-tempo-sync.reconcile.time-entries', ['skipped' => 'disabled']], $messages);
	}//end testWhileDisabledBothReconcilesSkip()

	/**
	 * A reconcile that throws is logged by exception class only, and the job returns.
	 *
	 * @return void
	 */
	public function testAFailureIsLoggedByClassAndDoesNotEscape(): void {
		$reader = $this->createMock(SourceReader::class);
		$reader->method('get')->willThrowException(new RuntimeException('secret-bearing detail'));

		$this->job(settings: ['enabled' => true, 'projects' => ['ABC'], 'caseType' => 'ct', 'cases' => ['register' => 'r', 'schema' => 's']], reader: $reader)->run(null);

		self::assertSame([['error', 'jira-tempo-sync.reconcile.failed', ['exception' => RuntimeException::class]]], $this->logged);
		self::assertStringNotContainsString('secret-bearing', (string)json_encode($this->logged), 'the message of the exception is never logged');
	}//end testAFailureIsLoggedByClassAndDoesNotEscape()
}//end class

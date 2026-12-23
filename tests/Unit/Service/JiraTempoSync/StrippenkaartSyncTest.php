<?php

/**
 * The strippenkaart pass is off by default, writes nothing on an incomplete read and is idempotent.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;


use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\StrippenkaartSync;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @covers \OCA\Integriq\Service\JiraTempoSync\StrippenkaartSync
 * @uses   \OCA\Integriq\Service\JiraTempoSync\StrippenkaartCards
 * @uses   \OCA\Integriq\Service\JiraTempoSync\StrippenkaartMapper
 * @uses   \OCA\Integriq\Service\JiraTempoSync\JiraIds
 * @uses   \OCA\Integriq\Service\JiraTempoSync\JiraIssuePager
 * @uses   \OCA\Integriq\Service\JiraTempoSync\TempoWorklogPager
 * @uses   \OCA\Integriq\Service\JiraTempoSync\PagedRead
 * @uses   \OCA\Integriq\Service\JiraTempoSync\SyncCursor
 * @uses   \OCA\Integriq\Service\JiraTempoSync\SyncSettings
 * @uses   \OCA\Integriq\Service\JiraTempoSync\TargetWrite
 */
class StrippenkaartSyncTest extends TestCase {
	/**
	 * Stored app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * Stored objects, by register/schema and id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * Off by default, also when the sync itself is on.
	 *
	 * @return void
	 */
	public function testOffByDefault(): void {
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(value: ['enabled' => true]);
		$reader = new ScriptedSourceReader(answers: []);

		self::assertSame(expected: ['skipped' => 'disabled'], actual: $this->sync(reader: $reader)->run(today: '2026-01-31'));
		self::assertSame(expected: [], actual: $reader->calls);
	}//end testOffByDefault()

	/**
	 * The defaults point at shillinq's pool and drawdown schemas.
	 *
	 * @return void
	 */
	public function testDefaultsPointAtShillinq(): void {
		$settings = (new SyncSettings(appConfig: $this->createMock(originalClassName: IAppConfig::class)))->settings()['strippenkaart'];

		self::assertSame(expected: ['register' => 'shillinq', 'schema' => 'retainerPool'], actual: $settings['pools']);
		self::assertSame(expected: ['register' => 'shillinq', 'schema' => 'retainerDrawdown'], actual: $settings['drawdowns']);
	}//end testDefaultsPointAtShillinq()

	/**
	 * A full pass writes the pools before the drawdowns, and a second pass changes nothing.
	 *
	 * @return void
	 */
	public function testWritesPoolsThenDrawdownsAndIsIdempotent(): void {
		$this->enable(dryRun: false);
		$first = $this->sync(reader: new ScriptedSourceReader(answers: self::answers()))->run(today: '2026-01-31');

		self::assertSame(expected: ['created' => 3], actual: $first['poolChanges']);
		self::assertSame(expected: ['created' => 6], actual: $first['drawdownChanges']);
		self::assertSame(expected: 6, actual: $first['drawdownsViaAttribute'] + $first['drawdownsViaIssueAccount']);

		$reader = new ScriptedSourceReader(answers: self::answers());
		$second = $this->sync(reader: $reader)->run(today: '2026-01-31');
		self::assertSame(expected: ['unchanged' => 3], actual: $second['poolChanges']);
		self::assertSame(expected: ['unchanged' => 6], actual: $second['drawdownChanges']);
		self::assertSame(expected: 'cf[10028] in (11, 12, 13, 14) ORDER BY key ASC', actual: $reader->calls[2]['query']['jql']);
		$window = array_intersect_key($reader->calls[3]['query'], ['from' => 1, 'to' => 1]);
		self::assertSame(expected: ['from' => '1970-01-01', 'to' => '2026-01-31'], actual: $window);
	}//end testWritesPoolsThenDrawdownsAndIsIdempotent()

	/**
	 * A dry run reads and counts but stores nothing.
	 *
	 * @return void
	 */
	public function testDryRunStoresNothing(): void {
		$this->enable(dryRun: true);
		$counts = $this->sync(reader: new ScriptedSourceReader(answers: self::answers()))->run(today: '2026-01-31');

		self::assertTrue(condition: $counts['dryRun']);
		self::assertSame(expected: 3, actual: $counts['poolChanges']['created']);
		self::assertSame(expected: [], actual: $this->store);
	}//end testDryRunStoresNothing()

	/**
	 * An unreadable Tempo, or an incomplete Jira read, writes nothing.
	 *
	 * @return void
	 */
	public function testIncompleteReadsWriteNothing(): void {
		$this->enable(dryRun: false);
		$refused = ['status' => 401, 'body' => [], 'retryAfter' => null, 'error' => 'refused'];

		$unreadable = $this->sync(reader: new ScriptedSourceReader(answers: [$refused]))->run(today: '2026-01-31');
		self::assertSame(expected: ['skipped' => 'tempo-unreadable'], actual: $unreadable);

		$answers    = self::answers();
		$answers[1] = $refused;
		$incomplete = $this->sync(reader: new ScriptedSourceReader(answers: $answers))->run(today: '2026-01-31');
		self::assertSame(expected: ['skipped' => 'incomplete-read'], actual: $incomplete);
		self::assertSame(expected: [], actual: $this->store);
	}//end testIncompleteReadsWriteNothing()

	/**
	 * Without a single card nothing else is read.
	 *
	 * @return void
	 */
	public function testNoCardsReadsNothingElse(): void {
		$this->enable(dryRun: false);
		$reader = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['results' => []])]);
		$counts = $this->sync(reader: $reader)->run(today: '2026-01-31');

		self::assertSame(expected: 0, actual: $counts['cards']);
		self::assertSame(expected: [], actual: $counts['poolChanges']);
		self::assertCount(expectedCount: 1, haystack: $reader->calls);
	}//end testNoCardsReadsNothingElse()

	/**
	 * Switch the sync and the strippenkaart pass on.
	 *
	 * @param bool $dryRun Compare only.
	 *
	 * @return void
	 */
	private function enable(bool $dryRun): void {
		$settings = ['enabled' => true, 'dryRun' => $dryRun, 'strippenkaart' => ['enabled' => true]];
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(value: $settings);
	}//end enable()

	/**
	 * The answers of one full pass: accounts, Budget issues, card issues, worklogs.
	 *
	 * @return list<array<string, mixed>> The answers.
	 */
	private static function answers(): array {
		$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/strippenkaart.json'), true);

		return [
			ScriptedSourceReader::ok(body: $fixture['accounts']),
			ScriptedSourceReader::ok(body: ['issues' => $fixture['budgetIssues'], 'isLast' => true]),
			ScriptedSourceReader::ok(body: ['issues' => $fixture['cardIssues'], 'isLast' => true]),
			ScriptedSourceReader::ok(body: ['results' => $fixture['worklogs'], 'metadata' => []]),
		];
	}//end answers()

	/**
	 * The pass, over an in-memory store that answers created / updated / unchanged.
	 *
	 * @param ScriptedSourceReader $reader The scripted source.
	 *
	 * @return StrippenkaartSync The pass.
	 */
	private function sync(ScriptedSourceReader $reader): StrippenkaartSync {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default): string => ($this->config[$key] ?? $default)
		);
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (array $target, array $payload): string {
				$key    = $target['register'] . '/' . $target['schema'] . '/' . $payload['@self']['id'];
				$change = match (true) {
					isset($this->store[$key]) === false => 'created',
					$this->store[$key] === $payload => 'unchanged',
					default => 'updated',
				};
				if ($target['dryRun'] === false) {
					$this->store[$key] = $payload;
				}

				return $change;
			}
		);

		return new StrippenkaartSync(settings: new SyncSettings(appConfig: $appConfig), reader: $reader, upserter: $upserter, logger: new NullLogger());
	}//end sync()
}//end class

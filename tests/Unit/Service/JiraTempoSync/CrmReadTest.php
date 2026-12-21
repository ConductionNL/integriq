<?php

/**
 * The CRM read is off by default, refuses without the set's pipelines and moves its cursor.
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

use OCA\Integriq\Service\JiraTempoSync\CrmPipelines;
use OCA\Integriq\Service\JiraTempoSync\CrmRead;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\PipelineIndex;
use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class CrmReadTest extends TestCase {
	/**
	 * The in-memory app config.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * The payloads written.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $written = [];

	/**
	 * Off by default, also when the sync itself is on.
	 *
	 * @return void
	 */
	public function testOffByDefault(): void {
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(value: ['enabled' => true]);

		self::assertSame(expected: ['skipped' => 'disabled'], actual: $this->crmRead(pipelines: [])->run());
	}//end testOffByDefault()

	/**
	 * SLA policies are written to pipelinq's own `sla` register, where pipelinq keeps them (55-sla-engine.json);
	 * the `pipelinq` register has no such schema, so a live run refused every policy write.
	 *
	 * @return void
	 */
	public function testSlaPoliciesGoToPipelinqsSlaRegister(): void {
		$crm = (new SyncSettings(appConfig: $this->createMock(originalClassName: IAppConfig::class)))->settings()['crm'];

		self::assertSame(expected: ['register' => 'sla', 'schema' => 'slaPolicy'], actual: $crm['slaPolicies']);
		self::assertSame(expected: ['register' => 'pipelinq', 'schema' => 'ticket'], actual: $crm['tickets']);
	}//end testSlaPoliciesGoToPipelinqsSlaRegister()

	/**
	 * Without the set's pipelines nothing is read or written.
	 *
	 * @return void
	 */
	public function testRefusesWithoutTheSetsPipelines(): void {
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(value: ['enabled' => true, 'dryRun' => false, 'crm' => ['enabled' => true]]);

		$counts = $this->crmRead(pipelines: [])->run();

		self::assertSame(expected: 'pipelines', actual: $counts['skipped']);
		self::assertStringContainsString(needle: 'crm-sales-and-service', haystack: $counts['error']);
	}//end testRefusesWithoutTheSetsPipelines()

	/**
	 * A complete real read stores the cursor; a dry run does not.
	 *
	 * @return void
	 */
	public function testTheCursorMovesOnlyAfterARealRead(): void {
		$crm      = new CrmPipelines();
		$sets     = [
			['id' => 'sales', 'title' => 'Sales', 'stages' => array_map(fn (string $name): array => ['name' => $name], $crm->salesStages())],
			['id' => 'service', 'title' => 'Service', 'stages' => array_map(fn (string $name): array => ['name' => $name], $crm->serviceStages())],
		];
		$settings = ['enabled' => true, 'dryRun' => true, 'crm' => ['enabled' => true]];

		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(value: $settings);
		$dry = $this->crmRead(pipelines: $sets)->run();
		self::assertTrue(condition: $dry['dryRun']);
		self::assertArrayNotHasKey(key: SyncSettings::CURSORS_KEY, array: $this->config);

		$settings['dryRun'] = false;
		$this->config[SyncSettings::SETTINGS_KEY] = (string)json_encode(value: $settings);
		$real = $this->crmRead(pipelines: $sets)->run();
		self::assertTrue(condition: $real['written']);
		self::assertSame(expected: ['verified' => true, 'matched' => 1, 'unmatched' => 0], actual: $real['assignees']);
		self::assertSame(expected: 'anna', actual: end($this->written)['assignee']);
		self::assertSame(
			expected: ['jira-crm' => '2026-12-20T10:00:00+01:00'],
			actual: json_decode(json: $this->config[SyncSettings::CURSORS_KEY], associative: true)
		);
	}//end testTheCursorMovesOnlyAfterARealRead()

	/**
	 * A CRM read over the in-memory config.
	 *
	 * @param list<array<string, mixed>> $pipelines What the pipeline index answers for every title.
	 *
	 * @return CrmRead The read.
	 */
	private function crmRead(array $pipelines): CrmRead {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default): string => ($this->config[$key] ?? $default));
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);
		$index = $this->createMock(originalClassName: PipelineIndex::class);
		$index->method('pipelines')->willReturnCallback(
			fn (array $target, string $title): array => array_values(array_filter($pipelines, fn (array $row): bool => $row['title'] === $title))
		);
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (array $target, array $payload): string {
				$this->written[] = $payload;
				return 'created';
			}
		);
		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('callForAllUsers')->willReturnCallback(
			function (\Closure $callback): void {
				$user = $this->createMock(originalClassName: IUser::class);
				$user->method('getUID')->willReturn('anna');
				$user->method('getEMailAddress')->willReturn('anna@example.org');
				$user->method('getDisplayName')->willReturn('Anna de Vries');
				$callback($user);
			}
		);
		$issue  = [
			'key'    => 'BKISS-3',
			'fields' => [
				'summary'   => 'Vraag',
				'updated'   => '2026-12-20T10:00:00.000+0100',
				'issuetype' => ['name' => 'Bug'],
				'status'    => ['name' => 'Actief'],
				'assignee'  => ['accountId' => 'acc:1', 'displayName' => 'Anna de Vries'],
			],
		];
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['issues' => [$issue], 'isLast' => true]),
				ScriptedSourceReader::ok(body: ['issues' => [], 'isLast' => true]),
				ScriptedSourceReader::ok(body: ['results' => []]),
			]
		);

		return new CrmRead(
			settings: new SyncSettings(appConfig: $appConfig),
			reader: $reader,
			upserter: $upserter,
			notes: $this->createMock(originalClassName: NoteSink::class),
			pipelines: $index,
			logger: new NullLogger(),
			users: $users
		);
	}//end crmRead()
}//end class

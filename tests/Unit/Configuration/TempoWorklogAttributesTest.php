<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * The write-back to Tempo keeps the work attributes the worklog already carries.
 *
 * Takes a Tempo worklog in through `tempo-worklog-to-time-entry`, edits the entry as
 * cloud would, and writes it back through `time-entry-to-tempo-worklog` and
 * `tempo-worklog-request` with the worklog as `worklog-current` read it, all through
 * OpenRegister's real mapping engine.
 *
 * @spec openspec/changes/tempo-worklog-outbound-keeps-attributes/specs/jira-tempo-sync/spec.md
 */
final class TempoWorklogAttributesTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const EMPLOYEE = 'aaaaaaaa-1111-4222-8333-444444444444';

	private const CASE_UUID = 'cccccccc-1111-4222-8333-444444444444';

	/**
	 * The mapping engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine with a synthetic Nextcloud account.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: ['ruth' => 'ruth']);
	}//end setUp()

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array<string, mixed>
	 */
	private static function file(string $path): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end file()

	/**
	 * Run a package mapping.
	 *
	 * @param string               $slug The mapping slug.
	 * @param array<string, mixed> $item The item.
	 *
	 * @return array<string, mixed>
	 */
	private function map(string $slug, array $item): array {
		return $this->engine->executeMapping(self::file(path: 'mappings/' . $slug . '.json'), $item);
	}//end map()

	/**
	 * The package settings with a synthetic organisation's WBSO and account attributes.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings            = $this->map(slug: 'jira-tempo-settings', item: ['trigger' => true]);
		$settings['userMap'] = ['acc-ruth' => 'ruth'];
		$settings['tempo']   = array_replace($settings['tempo'], ['accountAttribute' => '_Account_', 'wbsoAttribute' => '_WBSO_']);

		return $settings;
	}//end settings()

	/**
	 * A Tempo worklog as `GET /worklogs/{id}` answers it.
	 *
	 * @param array<int, array<string, mixed>> $values The work attribute values.
	 *
	 * @return array<string, mixed>
	 */
	private static function tempoWorklog(array $values): array {
		return [
			'tempoWorklogId'   => 4711,
			'issue'            => ['id' => 10001],
			'author'           => ['accountId' => 'acc-ruth'],
			'timeSpentSeconds' => 7200,
			'billableSeconds'  => 7200,
			'startDate'        => '2026-12-21',
			'description'      => 'Reviewed the import',
			'attributes'       => ['self' => 'https://api.tempo.io/4/worklogs/4711/work-attribute-values', 'values' => $values],
		];
	}//end tempoWorklog()

	/**
	 * The time entry `tempo-worklog-upsert` writes for a worklog.
	 *
	 * @param array<string, mixed> $worklog  The Tempo worklog.
	 * @param array<string, mixed> $settings The settings.
	 *
	 * @return array<string, mixed>
	 */
	private function inbound(array $worklog, array $settings): array {
		$wfacts = $this->map(slug: 'tempo-worklog-facts', item: ['worklog' => $worklog, 'settings' => $settings, 'issueKeys' => ['10001' => 'OC-350']]);

		return $this->map(
			slug: 'tempo-worklog-to-time-entry',
			item: [
				'worklog'       => $worklog,
				'wfacts'        => $wfacts,
				'part'          => $wfacts['parts'][0],
				'caseUuid'      => self::CASE_UUID,
				'caseExists'    => true,
				'caseFound'     => [['id' => self::CASE_UUID, 'tags' => []]],
				'settings'      => $settings,
				'authorUid'     => 'ruth',
				'employeeFound' => [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'ruth']],
			]
		);
	}//end inbound()

	/**
	 * The request `tempo-worklog-outbound` sends for an entry.
	 *
	 * @param array<string, mixed>      $entry    The time entry as cloud holds it.
	 * @param array<string, mixed>|null $current  The worklog `worklog-current` read; null on a create.
	 * @param array<string, mixed>      $settings The settings.
	 *
	 * @return array<string, mixed> The request payload.
	 */
	private function outbound(array $entry, ?array $current, array $settings): array {
		$entry = array_replace(
			['uuid' => 'entry-1', 'domainObjectType' => 'dossiq:case', 'domainObjectRef' => self::CASE_UUID, '@self' => ['owner' => 'ruth']],
			$entry
		);

		$worklog = $this->map(
			slug: 'time-entry-to-tempo-worklog',
			item: [
				'entry'         => $entry,
				'employeeFound' => [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'ruth']],
				'contract'      => $current === null ? null : ['originId' => '4711', 'targetId' => 'entry-1'],
				'case'          => ['uuid' => self::CASE_UUID, 'originSystem' => 'jira-cloud', 'originIdentifier' => 'OC-350'],
				'settings'      => $settings,
			]
		);

		$item = ['worklog' => $worklog, 'issueRef' => ['id' => '10001', 'key' => 'OC-350'], 'settings' => $settings];
		if ($current !== null) {
			$item['current'] = $current;
		}

		return $this->map(slug: 'tempo-worklog-request', item: $item)['payload'];
	}//end outbound()

	/**
	 * The attributes of a request as key => value.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, mixed>
	 */
	private static function attributes(array $payload): array {
		return array_column($payload['attributes'] ?? [], 'value', 'key');
	}//end attributes()

	/**
	 * An edit of the hours and description keeps the WBSO and account attributes as Tempo has them.
	 *
	 * @return void
	 */
	public function testAnEditKeepsTheWbsoAndAccountAttributes(): void {
		$settings = $this->settings();
		$tempo    = self::tempoWorklog(values: [['key' => '_WBSO_', 'value' => 'WBSO'], ['key' => '_Account_', 'value' => 'DEV-01']]);
		$entry    = $this->inbound(worklog: $tempo, settings: $settings);

		$this->assertTrue(condition: $entry['wbso']);
		$this->assertSame(expected: 'DEV-01', actual: $entry['allocationKey']);

		$payload = $this->outbound(entry: [...$entry, 'hours' => 3, 'description' => 'Reviewed the import twice'], current: $tempo, settings: $settings);

		$this->assertSame(expected: ['_WBSO_' => 'WBSO', '_Account_' => 'DEV-01'], actual: self::attributes(payload: $payload));
		$this->assertSame(expected: 10800, actual: $payload['timeSpentSeconds']);
	}//end testAnEditKeepsTheWbsoAndAccountAttributes()

	/**
	 * A WBSO change on cloud is written, both ways, and the account is left as it is.
	 *
	 * @return void
	 */
	public function testAWbsoChangeOnCloudIsWritten(): void {
		$settings = $this->settings();

		$marked = self::tempoWorklog(values: [['key' => '_WBSO_', 'value' => 'true'], ['key' => '_Account_', 'value' => 'DEV-01']]);
		$off    = $this->outbound(entry: [...$this->inbound(worklog: $marked, settings: $settings), 'wbso' => false], current: $marked, settings: $settings);
		$this->assertSame(expected: ['_WBSO_' => 'false', '_Account_' => 'DEV-01'], actual: self::attributes(payload: $off));

		$unmarked = self::tempoWorklog(values: [['key' => '_WBSO_', 'value' => 'false']]);
		$on       = $this->outbound(entry: [...$this->inbound(worklog: $unmarked, settings: $settings), 'wbso' => true], current: $unmarked, settings: $settings);
		$this->assertSame(expected: ['_WBSO_' => 'true'], actual: self::attributes(payload: $on));

		$bare  = self::tempoWorklog(values: []);
		$added = $this->outbound(entry: [...$this->inbound(worklog: $bare, settings: $settings), 'wbso' => true], current: $bare, settings: $settings);
		$this->assertSame(expected: ['_WBSO_' => 'true'], actual: self::attributes(payload: $added), message: 'a worklog without the attribute gets it');

		$settings['tempo']['wbsoWrite'] = ['yes' => 'WBSO', 'no' => 'Geen'];
		$listed = $this->outbound(entry: ['hours' => 1, 'date' => '2026-12-21', 'wbso' => false], current: $marked, settings: $settings);
		$this->assertSame(expected: 'Geen', actual: self::attributes(payload: $listed)['_WBSO_'], message: 'the organisation names its own no value');
	}//end testAWbsoChangeOnCloudIsWritten()

	/**
	 * An attribute integriq has no setting for goes back to Tempo unchanged.
	 *
	 * @return void
	 */
	public function testAnUnknownAttributeSurvives(): void {
		$settings = $this->settings();
		$tempo    = self::tempoWorklog(values: [['key' => '_EXTERNALREF_', 'value' => 'EXT-32548'], ['key' => '_WBSO_', 'value' => 'ja'], ['key' => '_Phase_', 'value' => 'build']]);
		$entry    = $this->inbound(worklog: $tempo, settings: $settings);

		$payload = $this->outbound(entry: [...$entry, 'hours' => 1.5], current: $tempo, settings: $settings);

		$this->assertSame(
			expected: [['key' => '_EXTERNALREF_', 'value' => 'EXT-32548'], ['key' => '_WBSO_', 'value' => 'ja'], ['key' => '_Phase_', 'value' => 'build']],
			actual: $payload['attributes']
		);
	}//end testAnUnknownAttributeSurvives()

	/**
	 * An entry without a WBSO flag or account leaves those attributes as Tempo has them.
	 *
	 * @return void
	 */
	public function testAnEntryThatSaysNothingChangesNothing(): void {
		$settings = $this->settings();
		$tempo    = self::tempoWorklog(values: [['key' => '_WBSO_', 'value' => 'true'], ['key' => '_Account_', 'value' => 'DEV-01']]);

		$payload = $this->outbound(entry: ['hours' => 2, 'date' => '2026-12-21'], current: $tempo, settings: $settings);

		$this->assertSame(expected: ['_WBSO_' => 'true', '_Account_' => 'DEV-01'], actual: self::attributes(payload: $payload));

		$moved = $this->outbound(entry: ['hours' => 2, 'date' => '2026-12-21', 'allocationKey' => 'OPS-02'], current: $tempo, settings: $settings);
		$this->assertSame(expected: 'OPS-02', actual: self::attributes(payload: $moved)['_Account_'], message: 'a new account on cloud is written');
	}//end testAnEntryThatSaysNothingChangesNothing()

	/**
	 * A new worklog carries the WBSO and account attributes from its entry, and none when it has neither.
	 *
	 * @return void
	 */
	public function testACreateSendsTheEntrysAttributes(): void {
		$settings = $this->settings();

		$payload = $this->outbound(entry: ['hours' => 1, 'date' => '2026-12-22', 'wbso' => true, 'allocationKey' => 'DEV-01'], current: null, settings: $settings);
		$this->assertSame(expected: ['_WBSO_' => 'true', '_Account_' => 'DEV-01'], actual: self::attributes(payload: $payload));

		$plain = $this->outbound(entry: ['hours' => 1, 'date' => '2026-12-22', 'wbso' => false], current: null, settings: $settings);
		$this->assertArrayNotHasKey(key: 'attributes', array: $plain);
	}//end testACreateSendsTheEntrysAttributes()

	/**
	 * The update reads the worklog first and writes nothing when Tempo cannot read it.
	 *
	 * @return void
	 */
	public function testTheUpdateReadsTheWorklogFirst(): void {
		$flow  = self::file(path: 'flows/tempo-worklog-outbound.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'] . (isset($edge['fromExit']) === true ? '!' . $edge['fromExit'] : ''), $flow['edges']);

		$read = $nodes['worklog-current'];
		$this->assertSame(expected: 'GET', actual: $read['config']['method']);
		$this->assertSame(expected: '/worklogs/{{worklog.tempoId}}', actual: $read['config']['endpoint']);
		$this->assertSame(expected: 'tempo-cloud', actual: $read['config']['source']);
		$this->assertSame(expected: ['current' => '$'], actual: $read['config']['responseMapping']);
		$this->assertSame(expected: 'branch', actual: $read['onError']);
		$this->assertSame(expected: 'tempo-worklog-request', actual: $nodes['update-body-map']['config']['mapping']);
		$this->assertSame(expected: 'request', actual: $nodes['update-body-map']['config']['output']);

		$this->assertSame(expected: ['create', 'worklog-current'], actual: array_column($nodes['known-route']['config']['rules'], 'output'));
		foreach (['known-route>worklog-current', 'worklog-current>update-body-map', 'update-body-map>update', 'worklog-current>current-refused-note!error', 'current-mark>current-refused'] as $edge) {
			$this->assertContains(needle: $edge, haystack: $edges);
		}

		$this->assertNotContains(needle: 'known-route>update', haystack: $edges, message: 'no PUT without the read');
		$this->assertSame(expected: 'timeEntry', actual: $nodes['current-mark']['config']['schema']);
		$this->assertTrue(condition: $nodes['current-refused']['config']['error']);
	}//end testTheUpdateReadsTheWorklogFirst()
}//end class

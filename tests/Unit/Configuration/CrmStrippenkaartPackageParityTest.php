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

use OCA\Integriq\Service\JiraTempoSync\CrmAssignees;
use OCA\Integriq\Service\JiraTempoSync\CrmLeadPayload;
use OCA\Integriq\Service\JiraTempoSync\CrmObjects;
use OCA\Integriq\Service\JiraTempoSync\CrmPayloads;
use OCA\Integriq\Service\JiraTempoSync\CrmPipelines;
use OCA\Integriq\Service\JiraTempoSync\CrmTicketPayload;
use OCA\Integriq\Service\JiraTempoSync\CrmValues;
use OCA\Integriq\Service\JiraTempoSync\Scrub\PrivateScrub;
use OCA\Integriq\Service\JiraTempoSync\StrippenkaartCards;
use OCA\Integriq\Service\JiraTempoSync\StrippenkaartMapper;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * The CRM and strippenkaart mappings of `configurations/atlassian-jira-tempo` write what the JiraTempoSync classes write.
 *
 * Each test runs the hand-written classes and the package mappings on the same synthetic
 * fixture through OpenRegister's real mapping engine. The organisation values the classes
 * hold in code are read from those classes and handed to the mappings as `settings`, as the
 * organisation overlay hands them in production. The flow steps between the mappings are
 * played by the test: the content-scrub step by PrivateScrub (WP4 proves the step equal to
 * it), the assignee step by the classes' own resolution (OpenRegister's `resolveUser` is not
 * in the test engine), and the aggregate steps by collecting the fixture lists into pages.
 *
 * This test goes with the classes once the parity gate passes (WP7).
 *
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-the-package-mappings-write-what-the-hand-written-sync-writes-req-jts-033
 */
final class CrmStrippenkaartPackageParityTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const FIXTURES = __DIR__ . '/../Service/JiraTempoSync/fixtures';

	/**
	 * The engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * Run a package mapping.
	 *
	 * @param string               $slug  The mapping slug.
	 * @param array<string, mixed> $input The item.
	 *
	 * @return array<string, mixed>
	 */
	private function mapped(string $slug, array $input): array {
		$path = self::PACKAGE . '/mappings/' . $slug . '.json';
		$this->assertFileExists($path);

		return $this->engine->executeMapping(json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR), $input);
	}//end mapped()

	/**
	 * A fixture.
	 *
	 * @param string $name The file name.
	 *
	 * @return array<string, mixed>
	 */
	private static function fixture(string $name): array {
		return json_decode((string)file_get_contents(self::FIXTURES . '/' . $name), true, 512, JSON_THROW_ON_ERROR);
	}//end fixture()

	/**
	 * A constant of a class, private or not.
	 *
	 * @param string $class The class.
	 * @param string $name  The constant.
	 *
	 * @return mixed
	 */
	private static function constant(string $class, string $name): mixed {
		return (new ReflectionClassConstant($class, $name))->getValue();
	}//end constant()

	/**
	 * The settings: the base settings mapping with the values the classes hold in code.
	 *
	 * The issue type names CrmObjects writes inline and the pipeline titles CrmRead writes
	 * inline are read back from the fixtures' own vocabulary.
	 *
	 * @param array<string, string> $userMap Account id => user id.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(array $userMap): array {
		$settings = $this->mapped('jira-tempo-settings', ['trigger' => true]);
		$lead     = CrmLeadPayload::class;
		$ticket   = CrmTicketPayload::class;

		$settings['userMap'] = $userMap;
		$settings['crm']     = array_replace(
			$settings['crm'],
			[
				'leadProject'       => CrmObjects::LEAD_PROJECT,
				'leadIssueType'     => 'Lead',
				'ticketProjects'    => CrmObjects::TICKET_PROJECTS,
				'notAnObject'       => CrmTicketPayload::NOT_AN_OBJECT,
				'channelType'       => 'Sales Kanaal',
				'leadStages'        => CrmLeadPayload::STAGES,
				'ticketStages'      => CrmTicketPayload::STAGES,
				'ticketCategories'  => CrmTicketPayload::CATEGORY,
				'productCategories' => self::constant($lead, 'PRODUCT_CATEGORY'),
				'priorities'        => CrmLeadPayload::PRIORITY,
				'fields'            => [
					'account'       => self::constant(CrmObjects::class, 'F_ACCOUNT'),
					'value'         => self::constant($lead, 'F_VALUE'),
					'chance'        => self::constant($lead, 'F_CHANCE'),
					'product'       => self::constant($lead, 'F_PRODUCT'),
					'targetEnd'     => self::constant($lead, 'F_TARGET_END'),
					'deadline'      => self::constant($lead, 'F_DEADLINE'),
					'salesChannel'  => self::constant($lead, 'F_SALES_CHANNEL'),
					'meetingSource' => self::constant($lead, 'F_MEETING_SOURCE'),
					'wontFix'       => self::constant($ticket, 'F_WONT_FIX'),
					'firstResponse' => self::constant($ticket, 'F_FIRST_RESPONSE'),
					'wbso'          => self::constant($ticket, 'F_WBSO'),
				],
				'pipelines'         => ['sales' => ['title' => 'Sales'], 'service' => ['title' => 'Service']],
				'sla'               => array_replace($settings['crm']['sla'], ['project' => CrmPayloads::SLA_PROJECT, 'name' => CrmPayloads::SLA_POLICY_NAME]),
			]
		);
		$settings['strippenkaart'] = array_replace(
			$settings['strippenkaart'],
			[
				'cardCategory'     => StrippenkaartCards::CATEGORY,
				'budgetIssueType'  => StrippenkaartCards::BUDGET_TYPE,
				'accountField'     => StrippenkaartCards::ACCOUNT_FIELD,
				'budgetField'      => StrippenkaartCards::BUDGET_FIELD,
				'accountAttribute' => StrippenkaartCards::ACCOUNT_ATTRIBUTE,
				'administrationId' => StrippenkaartMapper::ADMINISTRATION,
				'lowBalanceRatio'  => StrippenkaartMapper::LOW_BALANCE_RATIO,
			]
		);

		return $settings;
	}//end settings()

	/**
	 * Epic titles nested per project, as crm-context gives them.
	 *
	 * @param array<string, string> $epics Issue key => title.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function epicsByProject(array $epics): array {
		$out = [];
		foreach ($epics as $key => $title) {
			$out[strstr((string)$key, '-', true)][(string)$key] = $title;
		}

		return $out;
	}//end epicsByProject()

	/**
	 * The leads and tickets of the payload fixture, in both assignee modes, equal CrmLeadPayload's and CrmTicketPayload's.
	 *
	 * @return void
	 */
	public function testLeadAndTicketPayloads(): void {
		$fixture  = self::fixture('crm-lead-ticket.json');
		$settings = $this->settings($fixture['userMap']);
		$context  = ['salesPipeline' => 'pipe-sales', 'servicePipeline' => 'pipe-service', 'channels' => $fixture['channels'], 'epics' => self::epicsByProject($fixture['epics'])];
		$checked  = 0;
		foreach ([false, true] as $verified) {
			$assignees = new CrmAssignees(jiraUsers: $fixture['jiraUsers'], instanceUsers: ($verified === true ? $fixture['instanceUsers'] : null));
			$values    = new CrmValues();
			foreach ($fixture['leads'] as $case) {
				if ($case['verified'] !== $verified) {
					continue;
				}

				$organisation = ($case['issue']['key'] === 'AQ-12') ? 'Gemeente X' : null;
				$item         = [
					'issue'      => $case['issue'],
					'settings'   => $settings,
					'crmContext' => $context,
					'crmFacts'   => ['key' => $case['issue']['key'], 'project' => 'AQ', 'organisation' => $organisation],
					'crmText'    => $fixture['text'] + ['authors' => ['anna', null]],
					'people'     => ['assignee' => $values->actorUid(people: ['assignees' => $assignees, 'userMap' => $fixture['userMap']], actor: ($case['issue']['fields']['assignee'] ?? null))],
				];
				$expected = $case['expected'];
				unset($expected['@self']);
				$this->assertEquals(self::sorted($expected), self::sorted($this->mapped('crm-issue-to-lead', $item)), $case['issue']['key']);
				$checked++;
			}

			foreach ($fixture['tickets'] as $case) {
				if ($case['verified'] !== $verified) {
					continue;
				}

				[$organisation, $sla] = ($case['project'] === 'BKISS') ? ['Provincie Y', $fixture['sla']] : [null, null];
				$item = [
					'issue'      => $case['issue'],
					'settings'   => $settings,
					'crmContext' => $context,
					'crmFacts'   => ['key' => $case['issue']['key'], 'project' => $case['project'], 'organisation' => $organisation, 'slaPolicy' => $sla],
					'crmText'    => ['summary' => '', 'description' => 'beschrijving', 'comments' => [$fixture['text']['comments'][0]], 'authors' => [null]],
					'people'     => ['assignee' => $values->actorUid(people: ['assignees' => $assignees, 'userMap' => $fixture['userMap']], actor: ($case['issue']['fields']['assignee'] ?? null))],
				];
				$expected = $case['expected'];
				unset($expected['@self']);
				$this->assertEquals(self::sorted($expected), self::sorted($this->mapped('crm-issue-to-ticket', $item)), $case['issue']['key']);
				$checked++;
			}
		}//end foreach

		$case = $fixture['leadNoAssignees'];
		$item = [
			'issue'      => $case['issue'],
			'settings'   => $settings,
			'crmContext' => ['salesPipeline' => 'p', 'channels' => [], 'epics' => []],
			'crmFacts'   => ['key' => $case['issue']['key'], 'project' => 'AQ', 'organisation' => null],
			'crmText'    => $fixture['text'] + ['authors' => []],
			'people'     => ['assignee' => (new CrmValues())->actorUid(people: ['userMap' => $fixture['userMap']], actor: $case['issue']['fields']['assignee'])],
		];
		$expected = $case['expected'];
		unset($expected['@self']);
		$this->assertEquals(self::sorted($expected), self::sorted($this->mapped('crm-issue-to-lead', $item)));
		$this->assertGreaterThan(3, $checked);
	}//end testLeadAndTicketPayloads()

	/**
	 * A Jira status or issue type the tables do not hold is refused, as the classes refuse it.
	 *
	 * @return void
	 */
	public function testUnmappedValuesAreRefused(): void {
		$settings = $this->settings([]);
		$base     = ['settings' => $settings, 'crmContext' => ['channels' => [], 'epics' => []], 'crmText' => [], 'people' => []];
		$lead     = $this->mapped('crm-issue-to-lead', $base + ['issue' => ['key' => 'AQ-1', 'fields' => ['status' => ['name' => '?']]], 'crmFacts' => ['key' => 'AQ-1', 'project' => 'AQ']]);
		$status   = $this->mapped('crm-issue-to-ticket', $base + ['issue' => ['key' => 'B-1', 'fields' => ['status' => ['name' => 'Raar'], 'issuetype' => ['name' => 'Bug']]], 'crmFacts' => ['key' => 'B-1', 'project' => 'B']]);
		$type     = $this->mapped('crm-issue-to-ticket', $base + ['issue' => ['key' => 'B-1', 'fields' => ['status' => ['name' => 'Actief'], 'issuetype' => ['name' => 'Epic']]], 'crmFacts' => ['key' => 'B-1', 'project' => 'B']]);
		foreach ([$lead, $status, $type] as $refused) {
			$this->assertSame(['_refused'], array_keys($refused));
		}
	}//end testUnmappedValuesAreRefused()

	/**
	 * The whole CRM chain over the objects fixture (context, facts, text, scrub, payloads) equals CrmObjects::build().
	 *
	 * @return void
	 */
	public function testTheChainEqualsCrmObjects(): void {
		$fixture   = self::fixture('crm-objects.json');
		$assignees = new CrmAssignees(jiraUsers: $fixture['users'], instanceUsers: null);
		$built     = (new CrmObjects(
			userMap: $fixture['userMap'],
			customers: (new CrmPayloads())->customers(accounts: $fixture['accounts']),
			pipelines: ['sales' => '<pipeline:Sales>', 'service' => '<pipeline:Service>'],
			assignees: $assignees
		))->build(
			read: ['issues' => $fixture['issues'], 'lookups' => $fixture['issues'], 'comments' => $fixture['comments']],
			migratedAt: gmdate('c')
		);

		$settings  = $this->settings($fixture['userMap']);
		$pipelines = [
			['@self' => ['id' => '<pipeline:Sales>'], 'title' => 'Sales', 'stages' => array_map(static fn (string $name): array => ['name' => $name], (new CrmPipelines())->salesStages())],
			['@self' => ['id' => '<pipeline:Service>'], 'title' => 'Service', 'stages' => array_map(static fn (string $name): array => ['name' => $name], (new CrmPipelines())->serviceStages())],
			['@self' => ['id' => 'other'], 'title' => 'Sales', 'stages' => [['name' => 'Nieuw']]],
		];
		$context = $this->mapped('crm-context', ['pipelines' => $pipelines, 'accounts' => $fixture['accounts'], 'lookupPages' => [$fixture['issues']], 'settings' => $settings]);
		$this->assertSame('<pipeline:Sales>', $context['salesPipeline']);
		$this->assertSame('<pipeline:Service>', $context['servicePipeline']);

		$sla = $this->mapped('crm-sla-policy', ['settings' => $settings]);
		$this->assertSame($built['slaPolicy']['@self']['id'], $sla['uuid']);
		$expectedSla = $built['slaPolicy'];
		unset($expectedSla['@self']);
		$this->assertEquals($expectedSla, $sla['payload']);

		$written = ['lead' => [], 'ticket' => []];
		foreach ($fixture['issues'] as $issue) {
			$item          = ['issue' => $issue, 'settings' => $settings, 'crmContext' => $context];
			$item['crmFacts'] = $this->mapped('crm-issue-facts', $item);
			if ($item['crmFacts']['kind'] === '' || $item['crmFacts']['restricted'] === true) {
				continue;
			}

			$item['commentPage'] = ['comments' => ($fixture['comments'][$issue['key']] ?? [])];
			$item['crmText']     = self::scrubbed($this->mapped('crm-issue-text', $item));
			$item['people']      = ['assignee' => (new CrmValues())->actorUid(people: ['assignees' => $assignees], actor: ($issue['fields']['assignee'] ?? null))];
			$kind                = $item['crmFacts']['kind'];
			$payload             = $this->mapped('crm-issue-to-' . $kind, $item);
			$written[$kind][]    = ['@self' => ['id' => $item['crmFacts']['uuid']]] + $payload;
		}

		$this->assertEquals(array_map([self::class, 'sorted'], $built['leads']), array_map([self::class, 'sorted'], $written['lead']));
		$this->assertEquals(array_map([self::class, 'sorted'], $built['tickets']), array_map([self::class, 'sorted'], $written['ticket']));
	}//end testTheChainEqualsCrmObjects()

	/**
	 * The scrub step's work on crmText: every text field through PrivateScrub.
	 *
	 * @param array<string, mixed> $text The text before the scrub.
	 *
	 * @return array<string, mixed>
	 */
	private static function scrubbed(array $text): array {
		$scrub               = new PrivateScrub();
		$text['summary']     = $scrub->redact(text: (string)$text['summary'])['text'];
		$text['description'] = $scrub->redact(text: (string)$text['description'])['text'];
		foreach ($text['comments'] as $index => $comment) {
			$text['comments'][$index]['body'] = $scrub->redact(text: (string)$comment['body'])['text'];
		}

		return $text;
	}//end scrubbed()

	/**
	 * crm-issue-text gives CrmText's text and authors, and the scrub on top gives CrmText's redaction.
	 *
	 * @return void
	 */
	public function testTextBeforeAndAfterTheScrub(): void {
		$iban    = 'NL91ABNA0417164300';
		$issue   = ['key' => 'BKISS-9', 'fields' => ['summary' => 'Betaling naar ' . $iban, 'description' => null]];
		$comments = [
			['created' => '2026-01-01T10:00:00.000+0100', 'body' => 'IBAN ' . $iban, 'author' => ['accountId' => 'x', 'displayName' => 'X Y']],
			['created' => '2026-01-02T10:00:00.000+0100', 'body' => '', 'author' => ['accountId' => 'x']],
			['created' => '2026-01-03T10:00:00.000+0100', 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Akkoord']]]]], 'author' => [], 'updateAuthor' => ['accountId' => 'y', 'displayName' => 'Ann B']],
		];
		$old = (new \OCA\Integriq\Service\JiraTempoSync\CrmText(userMap: ['y' => 'ann']))->prepare(issue: $issue, comments: $comments);
		$new = $this->mapped('crm-issue-text', ['issue' => $issue, 'commentPage' => ['comments' => $comments], 'settings' => $this->settings(['y' => 'ann'])]);

		$this->assertSame($old['authors'], $new['authors']);
		$this->assertSame($old['text'], self::scrubbed(['summary' => $new['summary'], 'description' => $new['description'], 'comments' => $new['comments']]));
	}//end testTextBeforeAndAfterTheScrub()

	/**
	 * The pipeline pick equals CrmPipelines::resolve(), and none or two candidates give no pipeline.
	 *
	 * @return void
	 */
	public function testPipelinePick(): void {
		$settings = $this->settings([]);
		$stages   = array_map(static fn (string $name): array => ['name' => $name], (new CrmPipelines())->salesStages());
		$service  = array_map(static fn (string $name): array => ['name' => $name], (new CrmPipelines())->serviceStages());
		$one      = [['id' => 's1', 'title' => 'Sales', 'stages' => $stages], ['uuid' => 't1', 'title' => 'Service', 'stages' => $service]];
		$context  = $this->mapped('crm-context', ['pipelines' => $one, 'accounts' => [], 'lookupPages' => [], 'settings' => $settings]);
		$this->assertSame((new CrmPipelines())->resolve(pipelines: $one, wanted: ['title' => 'Sales', 'stages' => (new CrmPipelines())->salesStages()]), $context['salesPipeline']);
		$this->assertSame('t1', $context['servicePipeline']);

		$two     = [$one[0], ['id' => 's2', 'title' => 'Sales', 'stages' => $stages]];
		$context = $this->mapped('crm-context', ['pipelines' => $two, 'accounts' => [], 'lookupPages' => [], 'settings' => $settings]);
		$this->assertSame('', $context['salesPipeline']);
		$this->assertSame('', $context['servicePipeline']);
	}//end testPipelinePick()

	/**
	 * The customers crm-context reads from the Tempo accounts equal CrmPayloads::customers().
	 *
	 * @return void
	 */
	public function testCustomers(): void {
		$accounts = ['results' => [
			['id' => 11, 'customer' => ['key' => 'GEMX', 'name' => 'Gemeente X']],
			['id' => 12, 'customer' => null],
			['id' => 13, 'customer' => "{'id': 7, 'name': 'Provincie Y'}"],
			['id' => 14, 'customer' => ['name' => '']],
			['id' => 15, 'customer' => 'not json'],
		]];
		$context  = $this->mapped('crm-context', ['pipelines' => [], 'accounts' => $accounts, 'lookupPages' => [], 'settings' => $this->settings([])]);
		$this->assertEquals((new CrmPayloads())->customers(accounts: $accounts), $context['customers']);
	}//end testCustomers()

	/**
	 * The strippenkaart build over the fixture equals StrippenkaartMapper's pools, drawdowns and counts.
	 *
	 * @return void
	 */
	public function testStrippenkaart(): void {
		$fixture = self::fixture('strippenkaart.json');
		$old     = (new StrippenkaartMapper(cards: new StrippenkaartCards(accounts: $fixture['accounts'])))->build(
			read: array_intersect_key($fixture, ['budgetIssues' => true, 'cardIssues' => true, 'worklogs' => true])
		);
		$new     = $this->mapped(
			'strippenkaart-build',
			[
				'accounts'     => $fixture['accounts'],
				'budgetPages'  => [$fixture['budgetIssues']],
				'cardPages'    => [$fixture['cardIssues']],
				'worklogPages' => array_chunk($fixture['worklogs'], 2),
				'settings'     => $this->settings([]),
			]
		);

		$unwrap = static function (array $rows): array {
			return array_map(static fn (array $row): array => self::sorted(['@self' => ['id' => $row['uuid']]] + $row['payload']), $rows);
		};
		$this->assertEquals(array_map([self::class, 'sorted'], $old['pools']), $unwrap($new['pools']));
		$this->assertEquals(array_map([self::class, 'sorted'], $old['drawdowns']), $unwrap($new['drawdowns']));
		$this->assertEquals(self::sorted($old['counts']), self::sorted($new['counts']));
	}//end testStrippenkaart()

	/**
	 * An array with its keys sorted at every level, lists kept in order.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed
	 */
	private static function sorted(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		if (array_is_list($value) === false) {
			ksort($value);
		}

		return array_map([self::class, 'sorted'], $value);
	}//end sorted()
}//end class

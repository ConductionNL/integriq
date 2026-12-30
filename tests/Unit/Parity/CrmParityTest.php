<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Parity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Parity;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * Parity on the synthetic CRM fixture (task 7.1 of integrations-as-flow-configuration).
 *
 * The hand-written CRM sync is gone, and with it the test that compared the package against it.
 * The reference is now what the jira-migration importer made of `crm-objects.json` (its `built`
 * member), with the importer's settings frozen in `tests/fixtures/parity/crm-settings.json` from the
 * deleted classes' constants. The flow's chain of mappings (crm-context, crm-sla-policy, and per
 * issue crm-issue-facts, crm-issue-text, crm-assignee and crm-issue-to-lead or -ticket) must write
 * the same leads, tickets and SLA policy: the same count per kind and the same payload per object.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/jira-tempo-sync/spec.md
 */
final class CrmParityTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const FIXTURE = __DIR__ . '/../Service/JiraTempoSync/fixtures/crm-objects.json';

	private const SETTINGS = __DIR__ . '/../../fixtures/parity/crm-settings.json';

	/**
	 * The engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * The fixture.
	 *
	 * @var array<string, mixed>
	 */
	private array $fixture;

	/**
	 * Build the engine; every user the user map names is an account.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->fixture = self::json(path: self::FIXTURE);
		$accounts      = [];
		foreach ($this->fixture['userMap'] as $uid) {
			$accounts[(string)$uid] = (string)$uid;
		}

		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this, accounts: $accounts);
	}//end setUp()

	/**
	 * A JSON file decoded.
	 *
	 * @param string $path The path.
	 *
	 * @return array<string, mixed>
	 */
	private static function json(string $path): array {
		self::assertFileExists(filename: $path);

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end json()

	/**
	 * A package mapping applied.
	 *
	 * @param string               $slug  The mapping slug.
	 * @param array<string, mixed> $input The item.
	 *
	 * @return array<string, mixed>
	 */
	private function mapped(string $slug, array $input): array {
		return $this->engine->executeMapping(mapping: self::json(path: self::PACKAGE . '/mappings/' . $slug . '.json'), input: $input);
	}//end mapped()

	/**
	 * The package's settings with the importer's CRM values over them.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$frozen              = self::json(path: self::SETTINGS);
		$settings            = $this->mapped(slug: 'jira-tempo-settings', input: ['trigger' => true]);
		$settings['userMap'] = $this->fixture['userMap'];
		$crm                 = $frozen['crm'];
		$crm['sla']          = array_replace($settings['crm']['sla'], $crm['sla']);
		$settings['crm']     = array_replace($settings['crm'], $crm, ['enabled' => true]);

		return $settings;
	}//end settings()

	/**
	 * The pipelines the flow reads, with the importer's placeholder ids and one decoy.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function pipelines(): array {
		$frozen = self::json(path: self::SETTINGS);
		$stages = static fn (array $names): array => array_map(static fn (string $name): array => ['name' => $name], $names);

		return [
			['@self' => ['id' => '<pipeline:Sales>'], 'title' => 'Sales', 'stages' => $stages($frozen['salesStages'])],
			['@self' => ['id' => '<pipeline:Service>'], 'title' => 'Service', 'stages' => $stages($frozen['serviceStages'])],
			['@self' => ['id' => 'other'], 'title' => 'Sales', 'stages' => [['name' => 'Nieuw']]],
		];
	}//end pipelines()

	/**
	 * What the flow writes per kind, run through its chain of mappings.
	 *
	 * The scrub step is left out: the importer found nothing to scrub in this fixture (asserted
	 * below), so the step changes no text here.
	 *
	 * @return array<string, mixed>
	 */
	private function written(): array {
		$settings = $this->settings();
		$context  = $this->mapped(
			slug: 'crm-context',
			input: ['pipelines' => self::pipelines(), 'accounts' => $this->fixture['accounts'], 'lookupPages' => [$this->fixture['issues']], 'settings' => $settings]
		);
		$out      = ['context' => $context, 'sla' => $this->mapped(slug: 'crm-sla-policy', input: ['settings' => $settings]), 'lead' => [], 'ticket' => []];

		foreach ($this->fixture['issues'] as $issue) {
			$item             = ['issue' => $issue, 'settings' => $settings, 'crmContext' => $context];
			$item['crmFacts'] = $this->mapped(slug: 'crm-issue-facts', input: $item);
			if ($item['crmFacts']['kind'] === '' || $item['crmFacts']['restricted'] === true) {
				continue;
			}

			$item['commentPage'] = ['comments' => ($this->fixture['comments'][$issue['key']] ?? [])];
			$item['crmText']     = $this->mapped(slug: 'crm-issue-text', input: $item);
			$item['people']      = $this->mapped(slug: 'crm-assignee', input: $item);
			$kind                = $item['crmFacts']['kind'];
			$out[$kind][]        = ['@self' => ['id' => $item['crmFacts']['uuid']]] + $this->mapped(slug: 'crm-issue-to-' . $kind, input: $item);
		}

		return $out;
	}//end written()

	/**
	 * A value with its maps sorted by key, so the order of keys does not count.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed
	 */
	private static function sorted(mixed $value): mixed {
		if (is_array($value) === false) {
			return $value;
		}

		$out = array_map([self::class, 'sorted'], $value);
		if (array_is_list($out) === false) {
			ksort($out);
		}

		return $out;
	}//end sorted()

	/**
	 * An object without the fields crm-issues-complete deliberately writes differently from the importer.
	 *
	 * Those fields are covered by CrmIssueCompleteTest: the comments and the reporter left `notes` for
	 * object notes and the submitter fields, and `channelMetadata` lost what has a field of its own. The
	 * flow always writes `assignee`, null when nobody is assigned, where the importer left it out.
	 *
	 * @param array<string, mixed> $object   A lead or ticket.
	 * @param bool                 $importer Whether it is the importer's.
	 *
	 * @return array<string, mixed>
	 */
	private static function unchanged(array $object, bool $importer): array {
		$changed = ['externalSystem', 'externalKey', 'notes', 'client', 'collaborators', 'submitterName', 'submitterEmail', 'submittedAt', 'stageEnteredAt', 'slaDeadline', 'statusChanges'];
		$object  = array_diff_key($object, array_flip($changed));
		if ($importer === true) {
			$object['assignee'] ??= null;
		}

		if (isset($object['channelMetadata']) === true) {
			$object['channelMetadata'] = array_diff_key($object['channelMetadata'], array_flip(['externalKey', 'issueType', 'slaPolicy', 'labels']));
		}

		return $object;
	}//end unchanged()

	/**
	 * The flow writes as many leads and tickets as the importer, under the same uuids.
	 *
	 * @return void
	 */
	public function testCountsPerKindMatchTheImporter(): void {
		$built   = $this->fixture['built'];
		$written = $this->written();

		self::assertSame(expected: 0, actual: $built['scrubFindings'], message: 'the importer scrubbed nothing in this fixture');
		self::assertSame(expected: '<pipeline:Sales>', actual: $written['context']['salesPipeline']);
		self::assertSame(expected: '<pipeline:Service>', actual: $written['context']['servicePipeline']);
		self::assertCount(expectedCount: count($built['leads']), haystack: $written['lead'], message: 'leads');
		self::assertCount(expectedCount: count($built['tickets']), haystack: $written['ticket'], message: 'tickets');
		self::assertSame(
			expected: array_map(static fn (array $o): string => $o['@self']['id'], $built['leads']),
			actual: array_map(static fn (array $o): string => $o['@self']['id'], $written['lead']),
			message: 'lead uuids'
		);
		self::assertSame(
			expected: array_map(static fn (array $o): string => $o['@self']['id'], $built['tickets']),
			actual: array_map(static fn (array $o): string => $o['@self']['id'], $written['ticket']),
			message: 'ticket uuids'
		);
	}//end testCountsPerKindMatchTheImporter()

	/**
	 * Every lead, ticket and the SLA policy equal the importer's, object by object.
	 *
	 * @return void
	 */
	public function testEveryPayloadMatchesTheImporter(): void {
		$built   = $this->fixture['built'];
		$written = $this->written();

		self::assertSame(expected: $built['slaPolicy']['@self']['id'], actual: $written['sla']['uuid'], message: 'SLA policy uuid');
		$sla = $built['slaPolicy'];
		unset($sla['@self']);
		// The justification names the day the policy was made; the importer ran on another day than this test.
		$day = static fn (array $policy): array => array_replace($policy, ['justification' => preg_replace('/\d{4}-\d{2}-\d{2}/', '<day>', (string)($policy['justification'] ?? ''))]);
		self::assertEquals(expected: self::sorted(value: $day($sla)), actual: self::sorted(value: $day($written['sla']['payload'])), message: 'SLA policy');
		$importer = static fn (array $objects): array => array_map(static fn (array $o): array => self::sorted(value: self::unchanged(object: $o, importer: true)), $objects);
		$flow     = static fn (array $objects): array => array_map(static fn (array $o): array => self::sorted(value: self::unchanged(object: $o, importer: false)), $objects);
		self::assertEquals(expected: $importer($built['leads']), actual: $flow($written['lead']), message: 'leads');
		self::assertEquals(expected: $importer($built['tickets']), actual: $flow($written['ticket']), message: 'tickets');
	}//end testEveryPayloadMatchesTheImporter()
}//end class

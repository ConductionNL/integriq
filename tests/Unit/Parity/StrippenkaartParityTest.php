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
 * Parity on the synthetic strippenkaart fixture (task 7.1 of integrations-as-flow-configuration).
 *
 * The hand-written strippenkaart sync is gone, so the reference is what the jira-migration importer
 * makes of the same fixture, recorded in `strippenkaart-expected.json` by `strippenkaart-expected.py`.
 * The flow's `strippenkaart-build` mapping, fed the pages the flow collects, must write the same
 * retainer pools and drawdowns: the same count per kind and the same payload for every object.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/jira-tempo-sync/spec.md
 */
final class StrippenkaartParityTest extends TestCase {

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
	 * What the flow's build step makes of the fixture, given the settings the importer used.
	 *
	 * @return array<string, mixed>
	 */
	private function built(): array {
		$fixture = self::json(path: self::FIXTURES . '/strippenkaart.json');
		$item    = [
			'settings'     => [
				'strippenkaart' => [
					'enabled'          => true,
					'accountAttribute' => '_Acount_',
					'accountField'     => 'customfield_10028',
					'administrationId' => 'conduction',
					'budgetField'      => 'customfield_10084',
					'budgetIssueType'  => 'Budget',
					'cardCategory'     => 'Strippenkaart',
					'currency'         => 'EUR',
					'lowBalanceRatio'  => 0.1,
				],
			],
			'accounts'     => $fixture['accounts'],
			'budgetPages'  => [$fixture['budgetIssues']],
			'cardPages'    => [$fixture['cardIssues']],
			'worklogPages' => [$fixture['worklogs']],
		];

		return $this->engine->executeMapping(mapping: self::json(path: self::PACKAGE . '/mappings/strippenkaart-build.json'), input: $item);
	}//end built()

	/**
	 * The written objects by uuid: the importer's `@self.id` is the flow's `uuid`.
	 *
	 * @param list<array<string, mixed>> $objects The objects.
	 * @param bool                       $flow    Whether they are the flow's `{uuid, payload}` items.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function byUuid(array $objects, bool $flow): array {
		$out = [];
		foreach ($objects as $object) {
			if ($flow === true) {
				$out[(string)$object['uuid']] = $object['payload'];
				continue;
			}

			$uuid = (string)$object['@self']['id'];
			unset($object['@self']);
			$out[$uuid] = $object;
		}

		ksort($out);

		return $out;
	}//end byUuid()

	/**
	 * Numbers compared as numbers: the importer writes 10.0 where the mapping may write 10.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed
	 */
	private static function normalised(mixed $value): mixed {
		if (is_array($value) === true) {
			$out = [];
			foreach ($value as $key => $inner) {
				$out[$key] = self::normalised(value: $inner);
			}

			if (array_is_list($out) === false) {
				ksort($out);
			}

			return $out;
		}

		if (is_int($value) === true || is_float($value) === true) {
			return round((float)$value, 6);
		}

		return $value;
	}//end normalised()

	/**
	 * The flow writes as many pools and drawdowns as the importer, under the same uuids.
	 *
	 * @return void
	 */
	public function testCountsPerKindMatchTheImporter(): void {
		$expected = self::json(path: self::FIXTURES . '/strippenkaart-expected.json');
		$built    = $this->built();

		self::assertCount(expectedCount: count($expected['pools']), haystack: $built['pools'] ?? [], message: 'retainer pools');
		self::assertCount(expectedCount: $expected['counts']['drawdowns'], haystack: $built['drawdowns'] ?? [], message: 'retainer drawdowns');
		self::assertSame(
			expected: array_keys(self::byUuid(objects: $expected['pools'], flow: false)),
			actual: array_keys(self::byUuid(objects: $built['pools'], flow: true)),
			message: 'pool uuids'
		);
		self::assertSame(
			expected: array_keys(self::byUuid(objects: $expected['drawdowns'], flow: false)),
			actual: array_keys(self::byUuid(objects: $built['drawdowns'], flow: true)),
			message: 'drawdown uuids'
		);
	}//end testCountsPerKindMatchTheImporter()

	/**
	 * Every pool and drawdown payload equals the importer's, object by object.
	 *
	 * @return void
	 */
	public function testEveryPayloadMatchesTheImporter(): void {
		$expected = self::json(path: self::FIXTURES . '/strippenkaart-expected.json');
		$built    = $this->built();

		foreach (['pools', 'drawdowns'] as $kind) {
			$want = self::byUuid(objects: $expected[$kind], flow: false);
			$have = self::byUuid(objects: $built[$kind] ?? [], flow: true);
			foreach ($want as $uuid => $payload) {
				self::assertArrayHasKey(key: $uuid, array: $have, message: $kind . ' ' . $uuid);
				self::assertSame(expected: self::normalised(value: $payload), actual: self::normalised(value: $have[$uuid]), message: $kind . ' ' . $uuid);
			}
		}
	}//end testEveryPayloadMatchesTheImporter()
}//end class

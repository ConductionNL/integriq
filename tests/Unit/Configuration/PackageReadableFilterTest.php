<?php

/**
 * A restricted issue never passes the packages' "readable" filters.
 *
 * The filters compared `restricted == false`. JSONLogic's `==` is PHP's loose
 * comparison, so a restricted flag that read null (a missing fact, a wrong var
 * path) equalled false and the restricted issue went through. The filters now
 * compare strictly, and this test evaluates each one the way the flow engine
 * does (JWadhams\JsonLogic over the item under `json`).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/integration-configuration-packages/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use JWadhams\JsonLogic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the restricted-issue filters of the configuration packages.
 */
final class PackageReadableFilterTest extends TestCase {
	/**
	 * Each package flow whose filter reads a `restricted` fact, with the fact's path in the item.
	 *
	 * @return array<string, array{string, list<string>}>
	 */
	public static function filters(): array {
		return [
			'jira issue upsert' => ['atlassian-jira-tempo/flows/jira-issue-upsert.json', ['facts', 'restricted']],
			'crm issue upsert'  => ['atlassian-jira-tempo/flows/crm-issue-upsert.json', ['crmFacts', 'restricted']],
		];
	}//end filters()

	/**
	 * The condition of the one filter in a flow that reads the restricted fact.
	 *
	 * @param string $file The flow file, relative to configurations/.
	 *
	 * @return array<string, mixed>
	 */
	private static function restrictedCondition(string $file): array {
		$flow  = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/configurations/'.$file), true);
		$found = [];
		foreach ((array) ($flow['definition']['nodes'] ?? $flow['nodes'] ?? []) as $node) {
			$condition = ($node['config']['condition'] ?? null);
			if (($node['type'] ?? '') === 'openregister.filter' && str_contains((string) json_encode($condition), '.restricted"') === true) {
				$found[] = $condition;
			}
		}

		self::assertCount(1, $found, $file.' must have one filter on the restricted fact');
		return $found[0];
	}//end restrictedCondition()

	/**
	 * An item with the restricted fact at the given path set to a value, or left out.
	 *
	 * @param list<string> $path  The fact's path.
	 * @param mixed        $value The value; the sentinel 'absent' leaves the fact out.
	 *
	 * @return array<string, mixed>
	 */
	private static function item(array $path, mixed $value): array {
		$item = [$path[0] => ['key' => 'X-1', 'kind' => 'lead']];
		if ($value !== 'absent') {
			$item[$path[0]][$path[1]] = $value;
		}

		return ['json' => $item];
	}//end item()

	/**
	 * Only an issue whose restricted fact is exactly false passes.
	 *
	 * @param string       $file The flow file.
	 * @param list<string> $path The fact's path.
	 *
	 * @return void
	 */
	#[DataProvider('filters')]
	public function testOnlyAnIssueKnownToBeUnrestrictedPasses(string $file, array $path): void {
		$condition = self::restrictedCondition(file: $file);

		self::assertTrue((bool) JsonLogic::apply($condition, self::item(path: $path, value: false)), 'an unrestricted issue passes');
		self::assertFalse((bool) JsonLogic::apply($condition, self::item(path: $path, value: true)), 'a restricted issue is filtered out');
		self::assertFalse((bool) JsonLogic::apply($condition, self::item(path: $path, value: null)), 'a restricted flag that reads null is filtered out');
		self::assertFalse((bool) JsonLogic::apply($condition, self::item(path: $path, value: 'absent')), 'a missing restricted flag is filtered out');
		self::assertFalse((bool) JsonLogic::apply($condition, self::item(path: $path, value: 0)), 'a restricted flag of 0 is not taken for false');
	}//end testOnlyAnIssueKnownToBeUnrestrictedPasses()
}//end class

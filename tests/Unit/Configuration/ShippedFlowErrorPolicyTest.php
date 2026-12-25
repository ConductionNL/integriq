<?php

/**
 * Every shipped flow puts a step's error policy on the step, beside `type`.
 *
 * OpenRegister reads `onError` from the node and refuses to publish a flow
 * whose `config` carries one that differs from the default, so a policy inside
 * `config` stops the import of the whole package.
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
 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for where the shipped flows put their error policies.
 */
final class ShippedFlowErrorPolicyTest extends TestCase {

	/**
	 * Every flow document shipped in a configuration package.
	 *
	 * @return array<string, array{0: string}> The paths, by package and flow.
	 */
	public static function shippedFlows(): array {
		$flows = [];
		foreach (glob(__DIR__ . '/../../../configurations/*/flows/*.json') as $path) {
			$flows[basename(dirname($path, 2)) . '/' . basename($path)] = [$path];
		}

		return $flows;
	}//end shippedFlows()

	/**
	 * No step, also inside an iterate step, carries `onError` in its `config`.
	 *
	 * @param string $path The flow document.
	 *
	 * @return void
	 */
	#[DataProvider('shippedFlows')]
	public function testNoStepCarriesItsErrorPolicyInItsConfig(string $path): void {
		$flow = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		$this->assertSame([], self::misplaced(nodes: (array)($flow['nodes'] ?? [])), 'move onError up one level, beside "type"');
	}//end testNoStepCarriesItsErrorPolicyInItsConfig()

	/**
	 * The packages ship flows at all, so the provider above cannot pass on nothing.
	 *
	 * @return void
	 */
	public function testThePackagesShipFlows(): void {
		$this->assertGreaterThan(20, count(self::shippedFlows()));
	}//end testThePackagesShipFlows()

	/**
	 * The ids of the steps whose `config` carries `onError`, nested steps included.
	 *
	 * @param array $nodes The steps.
	 *
	 * @return array<int, string> The step ids.
	 */
	private static function misplaced(array $nodes): array {
		$found = [];
		foreach ($nodes as $node) {
			$config = (array)($node['config'] ?? []);
			if (array_key_exists('onError', $config) === true) {
				$found[] = (string)($node['id'] ?? '?');
			}

			$nested = (array)($config['body'] ?? []);
			if (is_array($config['source'] ?? null) === true) {
				$nested[] = $config['source'];
			}

			$found = [...$found, ...self::misplaced(nodes: $nested)];
		}

		return $found;
	}//end misplaced()
}//end class

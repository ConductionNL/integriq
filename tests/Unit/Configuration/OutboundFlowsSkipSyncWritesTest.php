<?php

/**
 * Every object-triggered outbound flow lists every flow of its package that writes the object it watches.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * A change that came in from Jira, Tempo or GitHub is never sent straight back.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/design.md
 * @spec openspec/changes/resync-runs-quiet/proposal.md
 */
final class OutboundFlowsSkipSyncWritesTest extends TestCase {

	private const PACKAGES = ['atlassian-jira-tempo', 'github-issues'];

	/**
	 * Note nodes whose uuid names a CRM fact write a note on a Pipelinq object, not on a case.
	 */
	private const CRM_NOTE_UUID = 'crmFacts';

	/**
	 * Every flow of every package, keyed by package and slug.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private static function flows(): array {
		$flows = [];
		foreach (self::PACKAGES as $package) {
			$files = glob(__DIR__ . '/../../../configurations/' . $package . '/flows/*.json');
			if ($files === false) {
				$files = [];
			}

			foreach ($files as $file) {
				$flow = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
				$flows[$package][basename($file, '.json')] = $flow;
			}
		}

		return $flows;
	}//end flows()

	/**
	 * The slugs of the flows in a package that hold a node writing the watched object.
	 *
	 * An `object-write` writes its register and schema, `setStatus` writes a case, and an
	 * `object-note` writes the note list of a case. A sub-flow is a run of its own, so the writer
	 * is the flow that holds the write step, never the flow that calls it.
	 *
	 * @param array<string, array<string, mixed>> $package The flows of one package.
	 * @param string                              $event   The trigger's event.
	 * @param string                              $watched The trigger's register and schema as "register/schema".
	 *
	 * @return list<string>
	 */
	private static function writers(array $package, string $event, string $watched): array {
		$writers = [];
		foreach ($package as $slug => $flow) {
			foreach ($flow['nodes'] as $node) {
				if (self::writes(node: $node, event: $event, watched: $watched) === true) {
					$writers[] = $slug;
					break;
				}
			}
		}

		return $writers;
	}//end writers()

	/**
	 * Whether a node writes what a trigger of this event on this object watches.
	 *
	 * @param array<string, mixed> $node    The flow node.
	 * @param string               $event   The trigger's event.
	 * @param string               $watched The watched object as "register/schema".
	 *
	 * @return boolean
	 */
	private static function writes(array $node, string $event, string $watched): bool {
		$type   = (string)($node['type'] ?? '');
		$config = (array)($node['config'] ?? []);
		if ($event === 'object.noteAdded') {
			return $watched === 'dossiq/case' && $type === 'openregister.object-note'
				&& str_contains((string)($config['uuid'] ?? ''), self::CRM_NOTE_UUID) === false;
		}

		if ($type === 'dossiq.setStatus') {
			return $watched === 'dossiq/case';
		}

		return $type === 'openregister.object-write'
			&& (string)($config['register'] ?? '') . '/' . (string)($config['schema'] ?? '') === $watched;
	}//end writes()

	/**
	 * Every outbound trigger with its package, slug, event, watched object and ignore list.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: list<string>}>
	 */
	public static function triggers(): array {
		$cases = [];
		foreach (self::flows() as $package => $flows) {
			foreach ($flows as $slug => $flow) {
				foreach ($flow['nodes'] as $node) {
					if (($node['type'] ?? '') !== 'openregister.trigger-object') {
						continue;
					}

					$config = (array)$node['config'];
					$cases[$package . '/' . $slug] = [
						$package,
						$slug,
						(string)$config['event'],
						(string)$config['register'] . '/' . (string)$config['schema'],
						(array)($config['ignoreWritesFrom'] ?? []),
					];
				}
			}
		}

		return $cases;
	}//end triggers()

	/**
	 * A trigger lists every flow of its package that writes the object it watches.
	 *
	 * @param string       $package The package.
	 * @param string       $slug    The triggered flow.
	 * @param string       $event   The trigger's event.
	 * @param string       $watched The watched object.
	 * @param list<string> $ignored The trigger's ignoreWritesFrom list.
	 *
	 * @return void
	 *
	 * @dataProvider triggers
	 */
	public function testATriggerIgnoresEveryWriterOfWhatItWatches(string $package, string $slug, string $event, string $watched, array $ignored): void {
		$missing = array_values(array_diff(self::writers(package: self::flows()[$package], event: $event, watched: $watched), $ignored));

		$message = $slug . ' watches ' . $event . ' on ' . $watched . ' and does not list the writer(s) ' . implode(', ', $missing);
		$this->assertSame(expected: [], actual: $missing, message: $message);
	}//end testATriggerIgnoresEveryWriterOfWhatItWatches()

	/**
	 * The test sees the outbound triggers it is meant to guard.
	 *
	 * @return void
	 */
	public function testTheOutboundTriggersAreFound(): void {
		$this->assertGreaterThanOrEqual(expected: 9, actual: count(self::triggers()));
	}//end testTheOutboundTriggersAreFound()
}//end class

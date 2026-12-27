<?php

/**
 * A package step that needs the source items gets them, not another sub-flow's output.
 *
 * A waited sub-flow step outputs its CHILD's final items. A step chained after
 * it therefore never sees the source items: tempo-leave received the work
 * entries tempo-worklog-upsert left (after its 'work' filter), so the 43 leave
 * worklogs of the local run never reached it. Tempo leave now branches from
 * 'tidy', and a merge step that joins both branches comes before the poll
 * is marked done.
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
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for what feeds the packages' sub-flow steps.
 */
final class PackageSubFlowFeedTest extends TestCase {
	/**
	 * Sub-flow steps that still take another sub-flow's output, and why.
	 *
	 * jira-issue-relations links the cases jira-issue-upsert wrote, so it must run
	 * after it; it gets one item per follower until the engine can pass a waited
	 * sub-flow's INPUT items on (lane iafc-iq-sync-fixes item 14).
	 *
	 * @var array<string, string>
	 */
	private const ORDERED_AFTER_A_SUB_FLOW = [
		'jira-issues-poll/relations' => 'item 14',
		'jira-webhook/relations'     => 'item 14',
	];

	/**
	 * Every package flow file.
	 *
	 * @return array<string, array{string}>
	 */
	public static function flows(): array {
		$cases = [];
		foreach (glob(dirname(__DIR__, 3).'/configurations/*/flows/*.json') as $file) {
			$cases[basename(dirname($file, 2)).'/'.basename($file)] = [$file];
		}

		return $cases;
	}//end flows()

	/**
	 * A flow's nodes by id and its edges.
	 *
	 * @param string $file The flow file.
	 *
	 * @return array{array<string, array<string, mixed>>, list<array<string, string>>}
	 */
	private static function graph(string $file): array {
		$flow  = json_decode((string) file_get_contents($file), true);
		$nodes = [];
		foreach ((array) ($flow['nodes'] ?? []) as $node) {
			$nodes[(string) $node['id']] = $node;
		}

		return [$nodes, array_values((array) ($flow['edges'] ?? []))];
	}//end graph()

	/**
	 * No sub-flow step takes another sub-flow's output, except the listed ordering-dependent ones.
	 *
	 * @param string $file The flow file.
	 *
	 * @return void
	 */
	#[DataProvider('flows')]
	public function testNoSubFlowIsFedByAnotherSubFlowsOutput(string $file): void {
		[$nodes, $edges] = self::graph(file: $file);
		$flow = basename($file, '.json');
		foreach ($edges as $edge) {
			$from = ($nodes[$edge['from']]['type'] ?? '');
			$to   = ($nodes[$edge['to']]['type'] ?? '');
			if ($from === 'openregister.sub-flow' && $to === 'openregister.sub-flow') {
				self::assertArrayHasKey(
					$flow.'/'.$edge['to'],
					self::ORDERED_AFTER_A_SUB_FLOW,
					$flow.': '.$edge['to'].' gets '.$edge['from'].'\'s output items, not the source items'
				);
			}
		}

		self::assertTrue(true);
	}//end testNoSubFlowIsFedByAnotherSubFlowsOutput()

	/**
	 * Tempo leave gets each page's worklogs, and the poll is marked done only after every page.
	 *
	 * In the poll the upsert passes its own input items on (`keepItems`), so the leave
	 * step gets the page's worklogs, not the upsert's output.
	 *
	 * @return void
	 */
	public function testTempoLeaveGetsTheWorklogsAndThePollWaitsForBoth(): void {
		$root = dirname(__DIR__, 3).'/configurations/atlassian-jira-tempo/flows/';

		[$nodes, $edges] = self::graph(file: $root.'tempo-worklogs-poll.json');
		$body = array_column($nodes['pages']['config']['body'], null, 'id');
		self::assertSame(expected: ['worklogs', 'upsert', 'leave'], actual: array_keys($body));
		self::assertTrue(condition: $body['upsert']['config']['keepItems'], message: 'the leave step gets the worklogs, not the upsert\'s output');
		self::assertFalse(condition: $body['leave']['config']['fanOut'], message: 'the leave of a page is recomputed once per page');
		self::assertSame(expected: ['pages'], actual: self::sortedSources(edges: $edges, target: 'now'));

		[$nodes, $edges] = self::graph(file: $root.'tempo-webhook.json');
		self::assertSame(['tidy'], self::sortedSources(edges: $edges, target: 'leave'));
		self::assertTrue($nodes['upsert']['exit'] ?? false, 'upsert ends its branch');
		self::assertTrue($nodes['leave']['exit'] ?? false, 'leave ends its branch');
	}//end testTempoLeaveGetsTheWorklogsAndThePollWaitsForBoth()

	/**
	 * The nodes with an edge to a target, sorted.
	 *
	 * @param list<array<string, string>> $edges  The edges.
	 * @param string                      $target The target node.
	 *
	 * @return list<string>
	 */
	private static function sortedSources(array $edges, string $target): array {
		$sources = [];
		foreach ($edges as $edge) {
			if ($edge['to'] === $target) {
				$sources[] = $edge['from'];
			}
		}

		sort($sources);
		return $sources;
	}//end sortedSources()
}//end class

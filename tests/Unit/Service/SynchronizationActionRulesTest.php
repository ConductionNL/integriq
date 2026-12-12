<?php

/**
 * Unit tests for SynchronizationActionRules: which rules a generated flow can
 * express, the refusals for the rest, and the fetch-file steps.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\SynchronizationActionRules;
use OCA\Integriq\Service\SynchronizationLookupInterface;
use OCA\Integriq\Service\SynchronizationSemanticRefusals;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Fetch-file rules after the write are expressed; every other rule is refused by name.
 */
#[CoversClass(SynchronizationActionRules::class)]
final class SynchronizationActionRulesTest extends TestCase {

	/**
	 * The rules by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private const RULES = [
		'r-fetch-late'  => ['type' => 'fetch_file', 'timing' => 'after', 'order' => 5],
		'r-fetch-early' => ['type' => 'fetch_file', 'timing' => 'after', 'order' => 1],
		'r-untyped'     => ['type' => '  ', 'timing' => 'after'],
		'r-mapping'     => ['type' => 'mapping', 'timing' => 'before'],
		'r-before'      => ['type' => 'fetch_file', 'timing' => 'before'],
		'r-untimed'     => ['type' => 'fetch_file'],
	];

	/**
	 * The rules over a lookup of RULES, with a pass-through translator.
	 *
	 * @return SynchronizationActionRules
	 */
	private function rules(): SynchronizationActionRules {
		$lookup = $this->createMock(SynchronizationLookupInterface::class);
		$lookup->method('findRule')->willReturnCallback(static fn (string $id): ?array => (self::RULES[$id] ?? null));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$semantic = $this->createMock(SynchronizationSemanticRefusals::class);
		$semantic->method('refusalsFor')->willReturn([]);

		return new SynchronizationActionRules(synchronizations: $lookup, l10n: $l10n, semantic: $semantic);
	}//end rules()

	/**
	 * Every rule without an equivalent is refused by name; a blank type or timing reads (none).
	 *
	 * @return void
	 */
	public function testRulesWithoutAnEquivalentAreRefusedByName(): void {
		$reasons = $this->rules()->refusalsFor(
			synchronization: ['actions' => ['r-fetch-late', 'r-untyped', 'r-mapping', 'r-before', 'r-untimed', 'r-gone']]
		);

		$this->assertSame(
			[
				'actions: rule "r-untyped" is of type "(none)" and no generated step evaluates it.',
				'actions: rule "r-mapping" is of type "mapping" and no generated step evaluates it.',
				'actions: fetch-file rule "r-before" has timing "before"; only "after" has an equivalent, because the '
				. 'object its files attach to does not exist before the write.',
				'actions: fetch-file rule "r-untimed" has timing "(none)"; only "after" has an equivalent, because the '
				. 'object its files attach to does not exist before the write.',
				'actions: rule "r-gone" could not be resolved, so what it does cannot be established.',
			],
			$reasons
		);
	}//end testRulesWithoutAnEquivalentAreRefusedByName()

	/**
	 * Steps follow the rules' own order; unresolved, blank and non-scalar entries add none.
	 *
	 * @return void
	 */
	public function testStepsFollowTheRulesOwnOrder(): void {
		$steps = $this->rules()->stepsFor(
			synchronization: ['actions' => ['r-fetch-late', ['nested'], ' ', 'r-gone', 'r-fetch-early']],
			reference: 'sync-1'
		);

		$this->assertSame(
			[
				[
					'id' => 'fetch-file-1',
					'type' => FlowNodeIds::FETCH_FILE,
					'config' => ['rule' => 'r-fetch-early', 'objectIdPath' => 'syncedId', 'synchronization' => 'sync-1'],
				],
				[
					'id' => 'fetch-file-2',
					'type' => FlowNodeIds::FETCH_FILE,
					'config' => ['rule' => 'r-fetch-late', 'objectIdPath' => 'syncedId', 'synchronization' => 'sync-1'],
				],
			],
			$steps
		);
	}//end testStepsFollowTheRulesOwnOrder()
}//end class

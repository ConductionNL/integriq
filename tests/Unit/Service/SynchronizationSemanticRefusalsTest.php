<?php

/**
 * Unit tests for SynchronizationSemanticRefusals.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SynchronizationSemanticRefusals;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The reasons a synchronization cannot run as a generated flow, judged
 * from its declaration alone.
 */
#[CoversClass(SynchronizationSemanticRefusals::class)]
class SynchronizationSemanticRefusalsTest extends TestCase {

	/**
	 * The refusal for an engine without step conditions.
	 */
	private const NO_STEP_CONDITIONS = 'conditions: this OpenRegister does not apply step conditions yet, so the gate would be ignored.';

	/**
	 * The class under test, with translations that fill in their parameters.
	 *
	 * @var SynchronizationSemanticRefusals
	 */
	private SynchronizationSemanticRefusals $refusals;

	/**
	 * Build the class under test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$l10n = $this->createStub(type: IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$this->refusals = new SynchronizationSemanticRefusals(l10n: $l10n);
	}//end setUp()

	/**
	 * The refusals for a declaration, without the one that only depends on
	 * the installed OpenRegister.
	 *
	 * @param array<string,mixed> $synchronization The synchronization.
	 *
	 * @return array<int,string>
	 */
	private function refusalsFor(array $synchronization): array {
		return array_values(
			array_filter(
				$this->refusals->refusalsFor(synchronization: $synchronization),
				static fn (string $reason): bool => $reason !== self::NO_STEP_CONDITIONS
			)
		);
	}//end refusalsFor()

	/**
	 * A plain full synchronization has nothing to refuse.
	 *
	 * @return void
	 */
	public function testAPlainFullSynchronizationIsNotRefused(): void {
		$this->assertSame(
			expected: [],
			actual: $this->refusals->refusalsFor(synchronization: ['syncMode' => 'full', 'sourceConfig' => ['idPosition' => 'id']])
		);
		$this->assertSame(expected: [], actual: $this->refusals->refusalsFor(synchronization: []));
		$this->assertSame(expected: [], actual: $this->refusals->refusalsFor(synchronization: ['syncMode' => '  ']));
	}//end testAPlainFullSynchronizationIsNotRefused()

	/**
	 * An incremental mode is refused and named.
	 *
	 * @return void
	 */
	public function testAnIncrementalModeIsRefused(): void {
		$this->assertSame(
			expected: ['syncMode "incremental": no step carries the cursor watermark, and the stale sweep refuses an incremental pass.'],
			actual: $this->refusals->refusalsFor(synchronization: ['syncMode' => ' incremental '])
		);
	}//end testAnIncrementalModeIsRefused()

	/**
	 * Follow-ups and a message schema on either side are refused, in that order.
	 *
	 * @return void
	 */
	public function testFollowUpsAndMessageSchemasAreRefused(): void {
		$this->assertSame(
			expected: [
				'followUps: this synchronization declares them and no generated step evaluates them.',
				'sourceConfig.validation: the message schema is checked in the legacy run only, and no generated step checks it.',
				'targetConfig.validation: the message schema is checked in the legacy run only, and no generated step checks it.',
			],
			actual: $this->refusals->refusalsFor(
				synchronization: [
					'followUps'    => ['next-sync'],
					'sourceConfig' => ['validation' => ['messageSchema' => 'order.json']],
					'targetConfig' => ['validation.messageSchema' => 'order.json'],
				]
			)
		);
	}//end testFollowUpsAndMessageSchemasAreRefused()

	/**
	 * An empty or non-string message schema declares nothing.
	 *
	 * @return void
	 */
	public function testABlankMessageSchemaIsNotRefused(): void {
		$this->assertSame(
			expected: [],
			actual: $this->refusals->refusalsFor(
				synchronization: [
					'followUps'    => [],
					'sourceConfig' => ['validation' => ['messageSchema' => '  ']],
					'targetConfig' => ['validation.messageSchema' => ['not' => 'a string']],
				]
			)
		);
	}//end testABlankMessageSchemaIsNotRefused()

	/**
	 * Conditions that read the item translate, and only the engine check can refuse them.
	 *
	 * @return void
	 */
	public function testTranslatableConditionsAreNotRefused(): void {
		$synchronization = ['conditions' => ['==' => [['var' => 'status'], 'open']]];

		$this->assertSame(expected: [], actual: $this->refusalsFor(synchronization: $synchronization));
		$this->assertSame(
			expected: class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowStepCondition') === false,
			actual: in_array(
				self::NO_STEP_CONDITIONS,
				$this->refusals->refusalsFor(synchronization: $synchronization),
				true
			)
		);
	}//end testTranslatableConditionsAreNotRefused()

	/**
	 * Conditions in a shape no step can read are refused.
	 *
	 * @return void
	 */
	public function testUnreadableConditionsAreRefused(): void {
		$this->assertSame(
			expected: ['conditions: not a JsonLogic expression or a list of them, so no step can evaluate them.'],
			actual: $this->refusalsFor(synchronization: ['conditions' => ['status', 'open']])
		);
	}//end testUnreadableConditionsAreRefused()

	/**
	 * Conditions on paths the flow item lacks, scope operators and extra data
	 * fetched first are each refused.
	 *
	 * @return void
	 */
	public function testConditionPathsScopesAndExtraDataAreRefused(): void {
		$this->assertSame(
			expected: [
				'conditions read "flowToken.id", which the generated flow item does not carry.',
				'conditions use some, which rebind what "var" means inside them, so the paths cannot be rewritten onto the flow item.',
				'sourceConfig.fetchExtraDataBeforeConditions: the conditions judge extra data that no generated step fetches.',
			],
			actual: $this->refusalsFor(
				synchronization: [
					'conditions'   => [
						'and' => [
							['==' => [['var' => 'flowToken.id'], 'x']],
							['some' => [['var' => 'lines'], ['==' => [['var' => 'qty'], 0]]]],
						],
					],
					'sourceConfig' => ['fetchExtraDataBeforeConditions' => 'true'],
				]
			)
		);
	}//end testConditionPathsScopesAndExtraDataAreRefused()

	/**
	 * Extra data fetched first is no refusal without conditions.
	 *
	 * @return void
	 */
	public function testExtraDataWithoutConditionsIsNotRefused(): void {
		$this->assertSame(
			expected: [],
			actual: $this->refusals->refusalsFor(synchronization: ['sourceConfig' => ['fetchExtraDataBeforeConditions' => true]])
		);
	}//end testExtraDataWithoutConditionsIsNotRefused()

	/**
	 * Sub-objects and a required approval are refused.
	 *
	 * @return void
	 */
	public function testSubObjectsAndApprovalAreRefused(): void {
		$this->assertSame(
			expected: [
				'sourceConfig.subObjects: nested objects are written and contracted by the legacy engine only.',
				'sourceConfig.requiresApproval: the write would bypass the approval gate the synchronization requires.',
			],
			actual: $this->refusals->refusalsFor(
				synchronization: ['sourceConfig' => ['subObjects' => ['lines' => []], 'requiresApproval' => true]]
			)
		);
	}//end testSubObjectsAndApprovalAreRefused()

	/**
	 * Reference maps shaped like the written object are read by the
	 * reference step; a list or dotted top-level keys are refused.
	 *
	 * @return void
	 */
	public function testOnlyUnreadableReferenceMapsAreRefused(): void {
		$this->assertSame(
			expected: [],
			actual: $this->refusals->refusalsFor(
				synchronization: ['sourceConfig' => ['originIdsToReplace' => ['owner' => 'contacts'], 'idsToReplaceWithTargetIdsBeforeRules' => []]]
			)
		);

		$this->assertSame(
			expected: [
				'sourceConfig.originIdsToReplace: not an object shaped like the written object, so the reference step cannot read it.',
				'sourceConfig.idsToReplaceWithTargetIdsBeforeRules: not an object shaped like the written object, so the reference step cannot read it.',
			],
			actual: $this->refusals->refusalsFor(
				synchronization: [
					'sourceConfig' => [
						'originIdsToReplace'                         => ['owner', 'author'],
						'idsToReplaceWithTargetIdsBeforeRules.owner' => 'contacts',
					],
				]
			)
		);

		$this->assertSame(
			expected: ['sourceConfig.originIdsToReplace: not an object shaped like the written object, so the reference step cannot read it.'],
			actual: $this->refusals->refusalsFor(synchronization: ['sourceConfig' => ['originIdsToReplace' => 'owner']])
		);
	}//end testOnlyUnreadableReferenceMapsAreRefused()
}//end class

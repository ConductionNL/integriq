<?php

/**
 * Unit tests for FlowTokenConditionTranslator.
 *
 * A migrated branch condition is evaluated by OpenRegister's engine against
 * `{json, binary, itemIndex, itemCount, context, subject}`, not against the
 * runner's FlowToken slots, so a condition copied verbatim is false on every
 * run. These pin where each slot lands for each feed, and that a slot with
 * no counterpart is named rather than approximated.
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
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use JWadhams\JsonLogic;
use OCA\Integriq\Service\FlowTokenConditionTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\FlowTokenConditionTranslator::class)]
class FlowTokenConditionTranslatorTest extends TestCase {

	/**
	 * The translator under test.
	 *
	 * @var FlowTokenConditionTranslator
	 */
	private FlowTokenConditionTranslator $translator;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->translator = new FlowTokenConditionTranslator();

	}//end setUp()

	/**
	 * After a mapping step both result slots are the item's record.
	 *
	 * @return void
	 */
	public function testAfterAMappingBothResultSlotsReadTheRecord(): void {
		$condition = ['and' => [
			['==' => [['var' => 'syncOutputAmended.status'], 'open']],
			['>' => [['var' => ['syncInputAmended.amount', 0]], 10]],
		]];

		$this->assertSame(expected: [], actual: $this->translator->problemsIn(condition: $condition, feed: 'mapping'));
		$this->assertSame(
			expected: ['and' => [
				['==' => [['var' => 'json.status'], 'open']],
				['>' => [['var' => ['json.amount', 0]], 10]],
			]],
			actual: $this->translator->translate(logic: $condition, feed: 'mapping')
		);

	}//end testAfterAMappingBothResultSlotsReadTheRecord()

	/**
	 * After a call step the result is the node's response, with the runner's
	 * `statusCode` written as `status`.
	 *
	 * @return void
	 */
	public function testAfterACallTheResultIsTheNodesResponse(): void {
		$condition = ['and' => [
			['==' => [['var' => 'syncOutputAmended.statusCode'], 200]],
			['==' => [['var' => 'syncInputAmended.body.items.0.id'], 'a']],
		]];

		$this->assertSame(expected: [], actual: $this->translator->problemsIn(condition: $condition, feed: 'call'));
		$this->assertSame(
			expected: ['and' => [
				['==' => [['var' => 'json.response.status'], 200]],
				['==' => [['var' => 'json.response.body.items.0.id'], 'a']],
			]],
			actual: $this->translator->translate(logic: $condition, feed: 'call')
		);

	}//end testAfterACallTheResultIsTheNodesResponse()

	/**
	 * The translated condition holds on the engine's item exactly when the
	 * legacy one held on the runner's token, for the same result.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-a-condition-after-a-call-reads-the-nodes-response
	 */
	public function testTheTranslatedConditionAgreesWithTheRunner(): void {
		$condition = ['==' => [['var' => 'syncOutputAmended.statusCode'], 404]];
		$translated = $this->translator->translate(logic: $condition, feed: 'call');

		foreach ([404 => true, 200 => false] as $status => $expected) {
			$token = [
				'syncOutputAmended' => ['statusCode' => $status, 'body' => []],
				'syncInputAmended' => [],
				'requestOriginal' => [],
				'requestAmended' => [],
			];
			$item = [
				'json' => ['response' => ['status' => $status, 'body' => []]],
				'binary' => [],
				'itemIndex' => 0,
				'itemCount' => 1,
				'context' => [],
				'subject' => null,
			];

			$this->assertSame(expected: $expected, actual: (bool)JsonLogic::apply($condition, $token), message: 'runner, status ' . $status);
			$this->assertSame(expected: $expected, actual: (bool)JsonLogic::apply($translated, $item), message: 'engine, status ' . $status);
		}

	}//end testTheTranslatedConditionAgreesWithTheRunner()

	/**
	 * Before any step ran the input is the record; the output slot was still
	 * empty in the runner, so reading it is refused.
	 *
	 * @return void
	 */
	public function testBeforeAnyStepTheInputIsTheRecordAndTheOutputIsRefused(): void {
		$this->assertSame(
			expected: ['var' => 'json.kind'],
			actual: $this->translator->translate(logic: ['var' => 'syncInputAmended.kind'], feed: FlowTokenConditionTranslator::FEED_INPUT)
		);

		$problems = $this->translator->problemsIn(condition: ['var' => 'syncOutputAmended.kind'], feed: FlowTokenConditionTranslator::FEED_INPUT);
		$this->assertCount(expectedCount: 1, haystack: $problems);
		$this->assertStringContainsString(needle: 'before any step has run', haystack: $problems[0]);

	}//end testBeforeAnyStepTheInputIsTheRecordAndTheOutputIsRefused()

	/**
	 * What has no counterpart on the item is named, one phrase per problem.
	 *
	 * @return void
	 */
	public function testWhatHasNoCounterpartIsNamed(): void {
		$cases = [
			'request slot' => [['var' => 'requestOriginal.headers.x'], 'mapping', 'the request the run was started for'],
			'call key' => [['var' => 'syncOutputAmended.size'], 'call', 'does not write'],
			'whole call result' => [['var' => 'syncOutputAmended'], 'call', 'does not write'],
			'synchronization result' => [['var' => 'syncOutputAmended.result'], 'synchronization', 'the synchronization step'] ,
			'event result' => [['var' => 'syncOutputAmended.emitted'], 'event', 'the event step'],
			'paths disagree' => [['var' => 'syncOutputAmended.x'], null, 'different step results'],
			'engine root' => [['var' => 'json.x'], 'mapping', 'the engine\'s own `json`'],
			'whole document' => [['var' => ''], 'mapping', 'reads nothing in the runner'],
			'scope operator' => [['some' => [['var' => 'syncOutputAmended.list'], ['==' => [['var' => ''], 1]]]], 'mapping', 'the `some` operator'],
			'missing' => [['missing' => ['syncOutputAmended.a']], 'mapping', 'the `missing` operator'],
		];

		foreach ($cases as $name => [$condition, $feed, $needle]) {
			$problems = $this->translator->problemsIn(condition: $condition, feed: $feed);
			$this->assertNotSame(expected: [], actual: $problems, message: $name);
			$this->assertStringContainsString(needle: $needle, haystack: implode(' | ', $problems), message: $name);
		}

	}//end testWhatHasNoCounterpartIsNamed()

	/**
	 * A path the runner's document never had reads nothing on the engine's
	 * item either, so it is kept as written.
	 *
	 * @return void
	 */
	public function testAPathNeitherDocumentHasIsKeptVerbatim(): void {
		$condition = ['!' => ['var' => 'x']];

		$this->assertSame(expected: [], actual: $this->translator->problemsIn(condition: $condition, feed: null));
		$this->assertSame(expected: $condition, actual: $this->translator->translate(logic: $condition, feed: null));
		$this->assertSame(expected: 'literal', actual: $this->translator->translate(logic: 'literal', feed: 'mapping'));

	}//end testAPathNeitherDocumentHasIsKeptVerbatim()

	/**
	 * Each problem is reported once, however often the path occurs.
	 *
	 * @return void
	 */
	public function testAProblemIsReportedOnce(): void {
		$condition = ['or' => [['var' => 'requestAmended.a'], ['var' => 'requestAmended.a']]];

		$this->assertCount(expectedCount: 1, haystack: $this->translator->problemsIn(condition: $condition, feed: 'mapping'));

	}//end testAProblemIsReportedOnce()
}//end class

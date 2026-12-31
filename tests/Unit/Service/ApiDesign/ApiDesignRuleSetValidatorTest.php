<?php

/**
 * Unit tests: a custom rule set is refused with every problem named, rule by rule.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ApiDesign
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-api-design-rules-check/specs/api-design-rules/spec.md#requirement-an-api-description-is-checked-against-rule-sets-req-adrc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign;

use OCA\Integriq\Service\ApiDesign\ApiDesignRuleSetValidator;
use OCA\Integriq\Service\ApiDesign\Check\RuleCheckInterface;
use OCA\Integriq\Service\ApiDesign\JsonPathSelector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The validator against a real selector and a mocked check.
 */
#[CoversClass(ApiDesignRuleSetValidator::class)]
#[UsesClass(JsonPathSelector::class)]
class ApiDesignRuleSetValidatorTest extends TestCase {

	/**
	 * The one check the validator knows of.
	 *
	 * @var RuleCheckInterface&MockObject
	 */
	private RuleCheckInterface&MockObject $check;

	/**
	 * The validator under test.
	 *
	 * @var ApiDesignRuleSetValidator
	 */
	private ApiDesignRuleSetValidator $validator;

	protected function setUp(): void {
		$this->check     = $this->createMock(RuleCheckInterface::class);
		$this->validator = new ApiDesignRuleSetValidator(selector: new JsonPathSelector(), checks: ['truthy' => $this->check, 'enum' => $this->check]);
	}//end setUp()

	/**
	 * A rule that passes every metadata test.
	 *
	 * @param array<string, mixed> $extra Members to add or override.
	 *
	 * @return array<string, mixed>
	 */
	private static function rule(array $extra=[]): array {
		return array_merge(['id' => 'r', 'severity' => 'warning', 'url' => 'https://x/#r', 'given' => '$', 'then' => ['function' => 'truthy']], $extra);
	}//end rule()

	public function testAValidRuleSetHasNoProblemsAndTheCheckSeesItsOptions(): void {
		$this->check->expects($this->once())
			->method('invalidOptions')
			->with(['values' => ['a']])
			->willReturn(null);

		$ruleSet = ['name' => 'set', 'version' => '1.0', 'rules' => [self::rule(['then' => ['function' => 'truthy', 'functionOptions' => ['values' => ['a']]]])]];

		$this->assertSame([], $this->validator->problemsOf(ruleSet: $ruleSet));
	}//end testAValidRuleSetHasNoProblemsAndTheCheckSeesItsOptions()

	public function testTheChecksOwnRefusalIsReportedUnderTheRule(): void {
		$this->check->expects($this->once())->method('invalidOptions')->with([])->willReturn('options are bad');

		$problems = $this->validator->problemsOf(ruleSet: ['name' => 'set', 'version' => '1', 'rules' => [self::rule()]]);

		$this->assertSame(['Rule r: options are bad'], $problems);
	}//end testTheChecksOwnRefusalIsReportedUnderTheRule()

	public function testABlankOrNonTextHeaderIsAProblem(): void {
		$this->check->method('invalidOptions')->willReturn(null);

		$problems = $this->validator->problemsOf(ruleSet: ['name' => 42, 'version' => '  ', 'rules' => [self::rule()]]);

		$this->assertSame(['The rule set has no name.', 'The rule set has no version.'], $problems);
	}//end testABlankOrNonTextHeaderIsAProblem()

	/**
	 * Rule lists that are not a non-empty list.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function noRules(): array {
		return [
			'absent' => [['name' => 'n', 'version' => '1']],
			'not a list of anything' => [['name' => 'n', 'version' => '1', 'rules' => 'rule']],
			'empty' => [['name' => 'n', 'version' => '1', 'rules' => []]],
			'keyed, not a list' => [['name' => 'n', 'version' => '1', 'rules' => ['a' => self::rule()]]],
		];
	}//end noRules()

	/**
	 *
	 * @param array<string, mixed> $ruleSet The rule set.
	 */
	#[DataProvider('noRules')]
	public function testARuleSetWithoutAListOfRulesStopsThere(array $ruleSet): void {
		$this->check->expects($this->never())->method('invalidOptions');

		$this->assertSame(['The rule set has no rules.'], $this->validator->problemsOf(ruleSet: $ruleSet));
	}//end testARuleSetWithoutAListOfRulesStopsThere()

	public function testTheHeaderProblemsComeBeforeTheMissingRules(): void {
		$this->assertSame(
			['The rule set has no name.', 'The rule set has no version.', 'The rule set has no rules.'],
			$this->validator->problemsOf(ruleSet: [])
		);
	}//end testTheHeaderProblemsComeBeforeTheMissingRules()

	public function testARuleThatIsNotAnObjectIsLabelledByItsPosition(): void {
		$this->check->method('invalidOptions')->willReturn(null);

		$problems = $this->validator->problemsOf(ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [self::rule(), 'oops']]);

		$this->assertSame(
			[
				'Rule #1: it has no id',
				'Rule #1: its severity is not error, warning or info',
				'Rule #1: it has no https link to the rule text',
				'Rule #1: it selects nothing (given)',
				'Rule #1: it checks nothing (then)',
			],
			$problems
		);
	}//end testARuleThatIsNotAnObjectIsLabelledByItsPosition()

	public function testAnEmptyIdIsAProblemAndTwoRulesWithoutIdAreNotDuplicates(): void {
		$this->check->method('invalidOptions')->willReturn(null);

		$problems = $this->validator->problemsOf(
			ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [self::rule(['id' => '']), self::rule(['id' => null])]]
		);

		$this->assertSame(['Rule : it has no id', 'Rule #1: it has no id'], $problems);
	}//end testAnEmptyIdIsAProblemAndTwoRulesWithoutIdAreNotDuplicates()

	public function testADuplicateIdIsReportedOnceForTheSecondRule(): void {
		$this->check->method('invalidOptions')->willReturn(null);

		$problems = $this->validator->problemsOf(ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [self::rule(), self::rule(), self::rule(['id' => 's'])]]);

		$this->assertSame(['Rule r appears twice.'], $problems);
	}//end testADuplicateIdIsReportedOnceForTheSecondRule()

	public function testAManualRuleIsOnlyCheckedForItsMetadata(): void {
		$this->check->expects($this->never())->method('invalidOptions');

		$manual = ['id' => 'm', 'severity' => 'info', 'url' => 'http://x', 'manual' => true];

		$this->assertSame(
			['Rule m: it has no https link to the rule text'],
			$this->validator->problemsOf(ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [$manual]])
		);
	}//end testAManualRuleIsOnlyCheckedForItsMetadata()

	public function testATruthyButNotTrueManualFlagStillNeedsGivenAndThen(): void {
		$problems = $this->validator->problemsOf(
			ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [['id' => 'm', 'severity' => 'info', 'url' => 'https://x', 'manual' => 'yes']]]
		);

		$this->assertSame(['Rule m: it selects nothing (given)', 'Rule m: it checks nothing (then)'], $problems);
	}//end testATruthyButNotTrueManualFlagStillNeedsGivenAndThen()

	public function testEveryGivenIsTriedAndEachBrokenOneNamed(): void {
		$this->check->method('invalidOptions')->willReturn(null);

		$problems = $this->validator->problemsOf(
			ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [self::rule(['given' => ['$.paths', 'paths', '$.a[0]']])]]
		);

		$this->assertSame(
			['Rule r: A selector starts with $: paths', 'Rule r: Unsupported selector step at "[0]"'],
			$problems
		);
	}//end testEveryGivenIsTriedAndEachBrokenOneNamed()

	public function testAnUnknownCheckNamesTheKnownOnes(): void {
		$this->check->expects($this->once())->method('invalidOptions')->willReturn(null);

		$problems = $this->validator->problemsOf(
			ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [self::rule(['then' => [['function' => 'spectral'], ['field' => 'x'], ['function' => 'enum']]])]]
		);

		$this->assertSame(
			['Rule r: check "spectral" is not one of truthy, enum', 'Rule r: check "" is not one of truthy, enum'],
			$problems
		);
	}//end testAnUnknownCheckNamesTheKnownOnes()

	public function testThensOfReadsOneObjectAListOrNothing(): void {
		$one = ['function' => 'truthy'];

		$this->assertSame([$one], $this->validator->thensOf(rule: ['then' => $one]));
		$this->assertSame([$one, ['function' => 'enum']], $this->validator->thensOf(rule: ['then' => [$one, 'junk', 7, ['function' => 'enum']]]));
		$this->assertSame([], $this->validator->thensOf(rule: []));
		$this->assertSame([], $this->validator->thensOf(rule: ['then' => []]));
		$this->assertSame([], $this->validator->thensOf(rule: ['then' => 'truthy']));
		$this->assertSame([], $this->validator->thensOf(rule: ['then' => ['junk']]));
	}//end testThensOfReadsOneObjectAListOrNothing()

	public function testAListOfOnlyNonObjectThensChecksNothing(): void {
		$this->check->expects($this->never())->method('invalidOptions');

		$this->assertSame(
			['Rule r: it checks nothing (then)'],
			$this->validator->problemsOf(ruleSet: ['name' => 'n', 'version' => '1', 'rules' => [self::rule(['then' => ['truthy']])]])
		);
	}//end testAListOfOnlyNonObjectThensChecksNothing()
}//end class

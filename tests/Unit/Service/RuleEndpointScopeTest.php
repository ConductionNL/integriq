<?php

/**
 * Tests for deriving an object trigger's scope from an endpoint.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\MigrationSubject;
use OCA\Integriq\Service\RuleEndpointScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * An endpoint gives a trigger its event (from the method), its register and schema
 * (from `targetId`), and only when it lists the rule.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
#[CoversClass(RuleEndpointScope::class)]
#[UsesClass(MigrationSubject::class)]
final class RuleEndpointScopeTest extends TestCase {
	/**
	 * The scope under test.
	 *
	 * @var RuleEndpointScope
	 */
	private RuleEndpointScope $scope;

	/**
	 * Build the scope with the real identifier reader.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->scope = new RuleEndpointScope(subject: new MigrationSubject());
	}//end setUp()

	/**
	 * Each write method produces its object event, in any case and with spaces; a read produces none.
	 *
	 * @return void
	 */
	public function testEachWriteMethodHasItsEventAndAReadHasNone(): void {
		$this->assertSame(expected: 'object.created', actual: $this->scope->eventOf(endpoint: ['method' => ' post ']));
		$this->assertSame(expected: 'object.updated', actual: $this->scope->eventOf(endpoint: ['method' => 'PUT']));
		$this->assertSame(expected: 'object.updated', actual: $this->scope->eventOf(endpoint: ['method' => 'patch']));
		$this->assertSame(expected: 'object.deleted', actual: $this->scope->eventOf(endpoint: ['method' => 'DELETE']));
		$this->assertNull(actual: $this->scope->eventOf(endpoint: ['method' => 'GET']));
		$this->assertNull(actual: $this->scope->eventOf(endpoint: []));
		$this->assertSame(expected: ['POST', 'PUT', 'PATCH', 'DELETE'], actual: $this->scope->writeMethods());
	}//end testEachWriteMethodHasItsEventAndAReadHasNone()

	/**
	 * The method is upper-cased and trimmed, the target type trimmed, and both are empty when missing.
	 *
	 * @return void
	 */
	public function testTheMethodAndTargetTypeAreNormalised(): void {
		$this->assertSame(expected: 'PATCH', actual: $this->scope->methodOf(endpoint: ['method' => " patch\n"]));
		$this->assertSame(expected: '', actual: $this->scope->methodOf(endpoint: []));
		$this->assertSame(expected: 'register/schema', actual: $this->scope->targetTypeOf(endpoint: ['targetType' => ' register/schema ']));
		$this->assertSame(expected: '', actual: $this->scope->targetTypeOf(endpoint: []));
		$this->assertSame(expected: 'register/schema', actual: RuleEndpointScope::SUPPORTED_TARGET_TYPE);
	}//end testTheMethodAndTargetTypeAreNormalised()

	/**
	 * A target id is a pair only as exactly two non-empty halves without a further slash.
	 *
	 * @return void
	 */
	public function testATargetIdIsAPairOfTwoNonEmptyHalves(): void {
		$this->assertSame(expected: ['zaken', 'zaak'], actual: $this->scope->targetPairOf(endpoint: ['targetId' => ' zaken/zaak ']));
		foreach (['', 'zaken', 'zaken/', '/zaak', 'a/b/c', 'zaken//zaak'] as $targetId) {
			$this->assertSame(expected: ['', ''], actual: $this->scope->targetPairOf(endpoint: ['targetId' => $targetId]), message: $targetId);
		}

		$this->assertSame(expected: ['', ''], actual: $this->scope->targetPairOf(endpoint: []));
	}//end testATargetIdIsAPairOfTwoNonEmptyHalves()

	/**
	 * An endpoint runs a rule that it lists under any of the rule's identifiers, and none it does not list.
	 *
	 * @return void
	 */
	public function testAnEndpointRunsOnlyTheRulesItLists(): void {
		$rule = ['uuid' => 'u-1', 'slug' => 'my-rule', 'id' => 7];

		$this->assertTrue(condition: $this->scope->runsRule(rule: $rule, endpoint: ['rules' => [' my-rule ']]));
		$this->assertTrue(condition: $this->scope->runsRule(rule: $rule, endpoint: ['rules' => [7]]));
		$this->assertTrue(condition: $this->scope->runsRule(rule: $rule, endpoint: ['rules' => ['other', 'u-1']]));
		$this->assertFalse(condition: $this->scope->runsRule(rule: $rule, endpoint: ['rules' => ['other']]));
		$this->assertFalse(condition: $this->scope->runsRule(rule: $rule, endpoint: ['rules' => [['u-1']]]));
		$this->assertFalse(condition: $this->scope->runsRule(rule: $rule, endpoint: []));
		$this->assertFalse(condition: $this->scope->runsRule(rule: [], endpoint: ['rules' => ['u-1']]));
	}//end testAnEndpointRunsOnlyTheRulesItLists()
}//end class

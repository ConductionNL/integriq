<?php

/**
 * Unit tests: each check of the rule format passes and fails what it should.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ApiDesign\Check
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

namespace OCA\Integriq\Tests\Unit\Service\ApiDesign\Check;
use OCA\Integriq\Service\ApiDesign\Check\CasingCheck;
use OCA\Integriq\Service\ApiDesign\Check\EnumCheck;
use OCA\Integriq\Service\ApiDesign\Check\FalsyCheck;
use OCA\Integriq\Service\ApiDesign\Check\LengthCheck;
use OCA\Integriq\Service\ApiDesign\Check\PatternCheck;
use OCA\Integriq\Service\ApiDesign\Check\SchemaCheck;
use OCA\Integriq\Service\ApiDesign\Check\TruthyCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One test per check type, each with a passing and a failing value.
 */
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\TruthyCheck::class)]
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\FalsyCheck::class)]
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\PatternCheck::class)]
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\EnumCheck::class)]
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\CasingCheck::class)]
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\SchemaCheck::class)]
#[CoversClass(\OCA\Integriq\Service\ApiDesign\Check\LengthCheck::class)]
class RuleChecksTest extends TestCase {

	public function testTruthyNeedsAPresentNonEmptyValue(): void {
		$check = new TruthyCheck();

		$this->assertSame('truthy', $check->name());
		$this->assertNull($check->check(value: ['name' => 'x'], present: true, options: []));
		$this->assertSame('is missing or empty', $check->check(value: null, present: false, options: []));
		$this->assertSame('is missing or empty', $check->check(value: '', present: true, options: []));
		$this->assertSame('is missing or empty', $check->check(value: [], present: true, options: []));
	}//end testTruthyNeedsAPresentNonEmptyValue()

	public function testFalsyRefusesAPresentValue(): void {
		$check = new FalsyCheck();

		$this->assertNull($check->check(value: null, present: false, options: []));
		$this->assertNull($check->check(value: false, present: true, options: []));
		$this->assertSame('is present', $check->check(value: 'x', present: true, options: []));
	}//end testFalsyRefusesAPresentValue()

	public function testPatternMatchAndNotMatch(): void {
		$check = new PatternCheck();

		$this->assertNull($check->check(value: '/zaken', present: true, options: ['notMatch' => '.+\/$']));
		$this->assertSame('"/zaken/" matches .+\/$', $check->check(value: '/zaken/', present: true, options: ['notMatch' => '.+\/$']));
		$this->assertSame('"2.0" does not match ^3', $check->check(value: '2.0', present: true, options: ['match' => '^3']));
		$this->assertNull($check->check(value: 'ABC', present: true, options: ['match' => '/^abc$/i']));
		$this->assertNull($check->check(value: null, present: false, options: ['match' => '^3']), 'an absent field is not checked');
		$this->assertSame('is not a text value', $check->check(value: ['x'], present: true, options: ['match' => 'x']));
	}//end testPatternMatchAndNotMatch()

	public function testPatternRefusesUnusableOptions(): void {
		$check = new PatternCheck();

		$this->assertSame('pattern needs match or notMatch', $check->invalidOptions(options: []));
		$this->assertSame('pattern match is not a valid regular expression', $check->invalidOptions(options: ['match' => '(']));
		$this->assertNull($check->invalidOptions(options: ['notMatch' => '^http://']));
	}//end testPatternRefusesUnusableOptions()

	public function testEnumAllowsOnlyTheListedValues(): void {
		$check   = new EnumCheck();
		$options = ['values' => ['get', 'post']];

		$this->assertNull($check->check(value: 'get', present: true, options: $options));
		$this->assertSame('"head" is not one of get, post', $check->check(value: 'head', present: true, options: $options));
		$this->assertSame('enum needs a non-empty values list', $check->invalidOptions(options: ['values' => []]));
	}//end testEnumAllowsOnlyTheListedValues()

	public function testCasingByType(): void {
		$check = new CasingCheck();

		$this->assertNull($check->check(value: 'zaakType', present: true, options: ['type' => 'camel']));
		$this->assertSame('"zaak_type" is not camel case', $check->check(value: 'zaak_type', present: true, options: ['type' => 'camel']));
		$this->assertNull($check->check(value: 'zaak-typen', present: true, options: ['type' => 'kebab']));
		$this->assertSame('"ZaakTypen" is not kebab case', $check->check(value: 'ZaakTypen', present: true, options: ['type' => 'kebab']));
		$this->assertNull($check->check(value: 'API_VERSION', present: true, options: ['type' => 'macro']));
		$this->assertStringStartsWith('casing type must be one of', (string) $check->invalidOptions(options: ['type' => 'title']));
	}//end testCasingByType()

	public function testSchemaReadsTypeRequiredPropertiesAndAnyOf(): void {
		$check   = new SchemaCheck();
		$contact = ['schema' => ['type' => 'object', 'required' => ['email', 'name']]];
		$either  = ['schema' => ['anyOf' => [['required' => ['application/problem+json']], ['required' => ['application/problem+xml']]]]];

		$this->assertNull($check->check(value: ['email' => 'a', 'name' => 'b'], present: true, options: $contact));
		$this->assertSame('lacks name', $check->check(value: ['email' => 'a'], present: true, options: $contact));
		$this->assertSame('is missing', $check->check(value: null, present: false, options: $contact));
		$this->assertSame('is not of type object', $check->check(value: 'x', present: true, options: $contact));
		$this->assertNull($check->check(value: ['application/problem+xml' => []], present: true, options: $either));
		$this->assertSame(
			'lacks application/problem+json and lacks application/problem+xml',
			$check->check(value: ['application/json' => []], present: true, options: $either)
		);
		$this->assertSame(
			'is too short at /name',
			$check->check(value: ['name' => ''], present: true, options: ['schema' => ['properties' => ['name' => ['minLength' => 1]]]])
		);
	}//end testSchemaReadsTypeRequiredPropertiesAndAnyOf()

	public function testSchemaRefusesAKeywordItDoesNotRead(): void {
		$check = new SchemaCheck();

		$this->assertSame('schema keyword "oneOf" is not supported', $check->invalidOptions(options: ['schema' => ['anyOf' => [['oneOf' => []]]]]));
		$this->assertSame('schema needs a schema object', $check->invalidOptions(options: []));
		$this->assertNull($check->invalidOptions(options: ['schema' => ['type' => 'object', 'required' => ['400']]]));
	}//end testSchemaRefusesAKeywordItDoesNotRead()

	public function testLengthOfTextListsAndObjects(): void {
		$check = new LengthCheck();

		$this->assertNull($check->check(value: 'Besluiten', present: true, options: ['min' => 1, 'max' => 20]));
		$this->assertSame('is shorter than 1', $check->check(value: '', present: true, options: ['min' => 1]));
		$this->assertSame('is longer than 2', $check->check(value: [1, 2, 3], present: true, options: ['max' => 2]));
		$this->assertSame('has no length', $check->check(value: true, present: true, options: ['min' => 1]));
		$this->assertSame('length needs min or max', $check->invalidOptions(options: []));
	}//end testLengthOfTextListsAndObjects()

	public function testEveryCheckIsRegisteredUnderItsOwnName(): void {
		$this->assertSame('casing', (new CasingCheck())->name());
		$this->assertSame('enum', (new EnumCheck())->name());
		$this->assertSame('falsy', (new FalsyCheck())->name());
		$this->assertSame('length', (new LengthCheck())->name());
		$this->assertSame('pattern', (new PatternCheck())->name());
		$this->assertSame('schema', (new SchemaCheck())->name());
	}//end testEveryCheckIsRegisteredUnderItsOwnName()

	public function testAnAbsentValueIsNotCheckedForCasingOrLength(): void {
		$this->assertNull((new CasingCheck())->check(value: null, present: false, options: ['type' => 'camel']));
		$this->assertNull((new LengthCheck())->check(value: null, present: false, options: ['min' => 1]));
	}//end testAnAbsentValueIsNotCheckedForCasingOrLength()

	public function testUsableOptionsAreAccepted(): void {
		$this->assertNull((new CasingCheck())->invalidOptions(options: ['type' => 'kebab']));
		$this->assertNull((new EnumCheck())->invalidOptions(options: ['values' => ['get']]));
		$this->assertSame('enum needs a non-empty values list', (new EnumCheck())->invalidOptions(options: ['values' => 'get']));
		$this->assertNull((new TruthyCheck())->invalidOptions(options: ['anything' => 1]));
		$this->assertNull((new FalsyCheck())->invalidOptions(options: ['anything' => 1]));
	}//end testUsableOptionsAreAccepted()

	public function testLengthBoundsMustBeNumbers(): void {
		$check = new LengthCheck();

		$this->assertNull($check->invalidOptions(options: ['min' => 1]));
		$this->assertNull($check->invalidOptions(options: ['min' => '2', 'max' => 3.5]));
		$this->assertSame('length min and max are numbers', $check->invalidOptions(options: ['min' => 'one']));
		$this->assertSame('length min and max are numbers', $check->invalidOptions(options: ['min' => 1, 'max' => [3]]));
	}//end testLengthBoundsMustBeNumbers()

	public function testAPatternThatIsNotTextIsInvalid(): void {
		$this->assertSame('pattern notMatch is not a valid regular expression', (new PatternCheck())->invalidOptions(options: ['notMatch' => ['^a']]));
	}//end testAPatternThatIsNotTextIsInvalid()

	public function testSchemaOptionsRefuseNonObjectMembersAndNestedUnsupportedKeywords(): void {
		$check = new SchemaCheck();

		$this->assertSame('schema members are objects', $check->invalidOptions(options: ['schema' => ['properties' => ['name' => 'string']]]));
		$this->assertSame('schema members are objects', $check->invalidOptions(options: ['schema' => ['anyOf' => ['x']]]));
		$this->assertSame(
			'schema keyword "format" is not supported',
			$check->invalidOptions(options: ['schema' => ['properties' => ['a' => ['type' => 'string'], 'b' => ['format' => 'uri']]]])
		);
		$this->assertNull($check->invalidOptions(options: ['schema' => ['properties' => ['a' => ['enum' => ['x'], 'pattern' => '^x']], 'anyOf' => [['minLength' => 1]]]]));
		$this->assertSame('schema keyword "0" is not supported', $check->invalidOptions(options: ['schema' => ['type']]));
	}//end testSchemaOptionsRefuseNonObjectMembersAndNestedUnsupportedKeywords()

	public function testSchemaEnumAndPattern(): void {
		$check = new SchemaCheck();

		$this->assertSame('is not an allowed value', $check->check(value: 'c', present: true, options: ['schema' => ['enum' => ['a', 'b']]]));
		$this->assertNull($check->check(value: 'b', present: true, options: ['schema' => ['enum' => ['a', 'b']]]));
		$this->assertSame(
			'does not match ^v\\d at /version',
			$check->check(value: ['version' => 'x1'], present: true, options: ['schema' => ['properties' => ['version' => ['pattern' => '^v\\d']]]])
		);
		$this->assertNull($check->check(value: ['version' => 'v1'], present: true, options: ['schema' => ['properties' => ['version' => ['pattern' => '^v\\d']]]]));
		$this->assertNull(
			$check->check(value: ['other' => 1], present: true, options: ['schema' => ['properties' => ['version' => ['type' => 'string']]]]),
			'a property the value lacks is not checked'
		);
		$this->assertNull($check->check(value: 5, present: true, options: ['schema' => ['minLength' => 3, 'pattern' => 'x', 'required' => ['a']]]), 'text and member keywords ignore other values');
	}//end testSchemaEnumAndPattern()

	/**
	 * Values against each schema type.
	 *
	 * @return array<string, array{0: string, 1: mixed, 2: bool}>
	 */
	public static function typedValues(): array {
		return [
			'object' => ['object', ['a' => 1], true],
			'empty object' => ['object', [], true],
			'list is no object' => ['object', [1], false],
			'array' => ['array', [1, 2], true],
			'map is no array' => ['array', ['a' => 1], false],
			'string' => ['string', 'x', true],
			'int is no string' => ['string', 1, false],
			'integer' => ['integer', 3, true],
			'float is no integer' => ['integer', 3.0, false],
			'int is a number' => ['number', 3, true],
			'float is a number' => ['number', 3.5, true],
			'text is no number' => ['number', '3', false],
			'boolean' => ['boolean', false, true],
			'int is no boolean' => ['boolean', 0, false],
			'null' => ['null', null, true],
			'empty text is not null' => ['null', '', false],
			'unknown type' => ['date', '2026-01-01', false],
		];
	}//end typedValues()

	#[DataProvider('typedValues')]
	public function testSchemaTypes(string $type, mixed $value, bool $fits): void {
		$result = (new SchemaCheck())->check(value: $value, present: true, options: ['schema' => ['type' => $type]]);

		$this->assertSame($fits ? null : 'is not of type '.$type, $result);
	}//end testSchemaTypes()
}//end class

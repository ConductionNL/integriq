<?php

/**
 * Integriq — the feed selection validator names each problem of fields, filter and scope.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Feed
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/gateway-declared-data-feeds/specs/declared-data-feeds/spec.md#requirement-an-app-declares-its-data-feeds-in-a-file-req-ddf-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Feed;

use OCA\Integriq\Service\Feed\FeedSelectionValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each check of FeedSelectionValidator, with the exact messages it answers.
 */
#[CoversClass(FeedSelectionValidator::class)]
class FeedSelectionValidatorTest extends TestCase {

	/**
	 * The validator under test.
	 *
	 * @var FeedSelectionValidator
	 */
	private FeedSelectionValidator $validator;

	/**
	 * Build the validator.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->validator = new FeedSelectionValidator();
	}//end setUp()

	/**
	 * Field lists and the problems they have.
	 *
	 * @return array<string, array{mixed, array<int, string>}>
	 */
	public static function fieldLists(): array {
		return [
			'good' => [['id', 'amount', '_x1'], []],
			'not a list' => [['a' => 'id'], ['feeds[0].fields must be a non-empty list']],
			'empty' => [[], ['feeds[0].fields must be a non-empty list']],
			'a string' => ['id', ['feeds[0].fields must be a non-empty list']],
			'a bad name' => [['id', '1st'], ['feeds[0].fields holds "1st", which is not a field name']],
			'a non-scalar' => [['id', ['x']], ['feeds[0].fields holds "array", which is not a field name', 'feeds[0].fields lists a field twice']],
			'a number' => [['id', 7], ['feeds[0].fields holds "7", which is not a field name']],
			'a duplicate' => [['id', 'amount', 'id'], ['feeds[0].fields lists a field twice']],
		];
	}//end fieldLists()

	/**
	 * fieldErrors() answers one message per problem.
	 *
	 * @param mixed              $fields   The field list.
	 * @param array<int, string> $expected The problems.
	 *
	 * @return void
	 */
	#[DataProvider('fieldLists')]
	public function testFieldErrors(mixed $fields, array $expected): void {
		$this->assertSame($expected, $this->validator->fieldErrors(fields: $fields, where: 'feeds[0]'));
	}//end testFieldErrors()

	/**
	 * Filters and the problems they have.
	 *
	 * @return array<string, array{mixed, array<int, string>}>
	 */
	public static function filters(): array {
		return [
			'empty object' => [[], []],
			'scalars' => [['status' => 'posted', 'year' => 2026, 'rate' => 1.5, 'open' => false], []],
			'a list' => [['posted'], ['feeds[1].filter must be an object']],
			'a string' => ['posted', ['feeds[1].filter must be an object']],
			'non-scalar values' => [
				['status' => null, 'tags' => ['a'], 'ok' => 'x'],
				['feeds[1].filter.status must be a string, number or boolean', 'feeds[1].filter.tags must be a string, number or boolean'],
			],
		];
	}//end filters()

	/**
	 * filterErrors() accepts exactly the scalars, in an object.
	 *
	 * @param mixed              $filter   The filter.
	 * @param array<int, string> $expected The problems.
	 *
	 * @return void
	 */
	#[DataProvider('filters')]
	public function testFilterErrors(mixed $filter, array $expected): void {
		$this->assertSame($expected, $this->validator->filterErrors(filter: $filter, where: 'feeds[1]'));
	}//end testFilterErrors()

	/**
	 * Scopes and the problems they have.
	 *
	 * @return array<string, array{mixed, array<int, string>}>
	 */
	public static function scopes(): array {
		return [
			'good' => [['parameter' => 'administrationId', 'field' => 'adminId'], []],
			'not an object' => ['administrationId', ['feeds[2].scope must be an object']],
			'empty' => [[], ['feeds[2].scope.parameter must be a field name', 'feeds[2].scope.field must be a field name']],
			'bad names and an unknown key' => [
				['parameter' => 'a-b', 'field' => 3, 'extra' => true],
				['feeds[2].scope.parameter must be a field name', 'feeds[2].scope.field must be a field name', 'feeds[2].scope has an unknown key "extra"'],
			],
		];
	}//end scopes()

	/**
	 * scopeErrors() checks both names and refuses unknown keys.
	 *
	 * @param mixed              $scope    The scope.
	 * @param array<int, string> $expected The problems.
	 *
	 * @return void
	 */
	#[DataProvider('scopes')]
	public function testScopeErrors(mixed $scope, array $expected): void {
		$this->assertSame($expected, $this->validator->scopeErrors(scope: $scope, where: 'feeds[2]'));
	}//end testScopeErrors()

	/**
	 * unknownKeyErrors() names every key that is not known, numeric ones included.
	 *
	 * @return void
	 */
	public function testUnknownKeyErrors(): void {
		$this->assertSame([], $this->validator->unknownKeyErrors(data: ['a' => 1, 'b' => 2], known: ['a', 'b', 'c'], prefix: 'x '));
		$this->assertSame(
			['the file has an unknown key "z"', 'the file has an unknown key "0"'],
			$this->validator->unknownKeyErrors(data: ['a' => 1, 'z' => 2, 0 => 3], known: ['a'], prefix: 'the file has an ')
		);
	}//end testUnknownKeyErrors()
}//end class

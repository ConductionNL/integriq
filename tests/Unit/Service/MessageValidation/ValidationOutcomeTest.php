<?php

/**
 * Unit tests for ValidationOutcome.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\MessageValidation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/message-schema-validation/spec.md#requirement-xml-is-validated-without-network-access-req-msv-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\MessageValidation;

use OCA\Integriq\Service\MessageValidation\ValidationOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The result of checking a message against its schema.
 */
#[CoversClass(ValidationOutcome::class)]
final class ValidationOutcomeTest extends TestCase {

	/**
	 * A valid outcome has no errors and no paths.
	 *
	 * @return void
	 */
	public function testValidHasNoErrors(): void {
		$outcome = ValidationOutcome::valid();

		$this->assertTrue(condition: $outcome->isValid());
		$this->assertSame(expected: [], actual: $outcome->errors());
		$this->assertSame(expected: [], actual: $outcome->paths());
	}//end testValidHasNoErrors()

	/**
	 * A single failure carries its message and the root path unless one is given.
	 *
	 * @return void
	 */
	public function testFailureCarriesMessageAndPath(): void {
		$root = ValidationOutcome::failure(message: 'Not well-formed');
		$deep = ValidationOutcome::failure(message: 'Missing', path: '/a/b');

		$this->assertFalse(condition: $root->isValid());
		$this->assertSame(expected: [['path' => '/', 'message' => 'Not well-formed']], actual: $root->errors());
		$this->assertSame(expected: [['path' => '/a/b', 'message' => 'Missing']], actual: $deep->errors());
	}//end testFailureCarriesMessageAndPath()

	/**
	 * A failed outcome keeps its errors and renumbers them from zero.
	 *
	 * @return void
	 */
	public function testFailedKeepsTheGivenErrorsReindexed(): void {
		$outcome = ValidationOutcome::failed(errors: [
			5 => ['path' => '/x', 'message' => 'one'],
			9 => ['path' => '/y', 'message' => 'two'],
		]);

		$this->assertFalse(condition: $outcome->isValid());
		$this->assertSame(
			expected: [['path' => '/x', 'message' => 'one'], ['path' => '/y', 'message' => 'two']],
			actual: $outcome->errors()
		);
	}//end testFailedKeepsTheGivenErrorsReindexed()

	/**
	 * A failure reported without any error still fails, with a generic message.
	 *
	 * @return void
	 */
	public function testFailedWithoutErrorsStillFails(): void {
		$outcome = ValidationOutcome::failed(errors: []);

		$this->assertFalse(condition: $outcome->isValid());
		$this->assertSame(
			expected: [['path' => '/', 'message' => 'The message could not be checked']],
			actual: $outcome->errors()
		);
	}//end testFailedWithoutErrorsStillFails()

	/**
	 * The first errors are cut at the limit, and a negative limit gives none.
	 *
	 * @return void
	 */
	public function testFirstErrorsCutsAtTheLimit(): void {
		$outcome = ValidationOutcome::failed(errors: [
			['path' => '/a', 'message' => '1'],
			['path' => '/b', 'message' => '2'],
			['path' => '/c', 'message' => '3'],
		]);

		$this->assertCount(expectedCount: 2, haystack: $outcome->firstErrors(limit: 2));
		$this->assertSame(expected: '/b', actual: $outcome->firstErrors(limit: 2)[1]['path']);
		$this->assertCount(expectedCount: 3, haystack: $outcome->firstErrors(limit: 10));
		$this->assertSame(expected: [], actual: $outcome->firstErrors(limit: 0));
		$this->assertSame(expected: [], actual: $outcome->firstErrors(limit: -4));
	}//end testFirstErrorsCutsAtTheLimit()

	/**
	 * The paths list each failing path once, in order of first appearance.
	 *
	 * @return void
	 */
	public function testPathsAreUniqueAndOrdered(): void {
		$outcome = ValidationOutcome::failed(errors: [
			['path' => '/b', 'message' => '1'],
			['path' => '/a', 'message' => '2'],
			['path' => '/b', 'message' => '3'],
		]);

		$this->assertSame(expected: ['/b', '/a'], actual: $outcome->paths());
	}//end testPathsAreUniqueAndOrdered()
}//end class

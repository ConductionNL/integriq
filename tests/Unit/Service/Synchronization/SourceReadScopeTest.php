<?php

/**
 * A source read scope adds nothing to a synchronization unless a step gives it variables or a cursor key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-one-synchronization-reads-many-scopes-each-with-its-own-cursor-req-fng-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\SourceReadScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The defaults and the values of one read scope.
 */
#[CoversClass(SourceReadScope::class)]
final class SourceReadScopeTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testTheDefaultScopeUsesTheSynchronizationsOwnCursor(): void {
		$scope = new SourceReadScope();

		$this->assertSame(expected: [], actual: $scope->variables);
		$this->assertSame(expected: '', actual: $scope->cursorKey);
	}//end testTheDefaultScopeUsesTheSynchronizationsOwnCursor()

	public function testAScopeCarriesItsVariablesAndCursorKey(): void {
		$scope = new SourceReadScope(variables: ['repository' => 'acme/app'], cursorKey: 'acme/app');

		$this->assertSame(expected: ['repository' => 'acme/app'], actual: $scope->variables);
		$this->assertSame(expected: 'acme/app', actual: $scope->cursorKey);
	}//end testAScopeCarriesItsVariablesAndCursorKey()
}//end class

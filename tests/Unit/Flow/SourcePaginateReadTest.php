<?php

/**
 * Tests for SourcePaginateRead, the settings of one source-paginate read.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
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

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourcePaginateRead;
use OCA\Integriq\Service\Synchronization\SourceReadScope;
use OCA\OpenRegister\Service\Flow\FlowPageCursor;
use PHPUnit\Framework\TestCase;

/**
 * A read for another scope keeps every setting of the original read and only changes its scope.
 */
final class SourcePaginateReadTest extends TestCase {
	/**
	 * forScope copies every setting, swaps the scope and leaves the original untouched.
	 *
	 * @return void
	 */
	public function testForScopeKeepsEverySettingAndSwapsTheScope(): void {
		$cursor   = new FlowPageCursor(current: ['page' => 2]);
		$original = new SourcePaginateRead(
			reference: 'sync-1',
			pageSize: 25,
			maxPages: 4,
			outputKey: 'records',
			stepId: 'step-1',
			context: ['mode' => 'run'],
			cursor: $cursor,
			scope: new SourceReadScope(variables: ['year' => 2025], cursorKey: '2025')
		);
		$scope    = new SourceReadScope(variables: ['year' => 2026], cursorKey: '2026');

		$scoped = $original->forScope(scope: $scope);

		self::assertNotSame($original, $scoped);
		self::assertSame(
			['sync-1', 25, 4, 'records', 'step-1', ['mode' => 'run']],
			[$scoped->reference, $scoped->pageSize, $scoped->maxPages, $scoped->outputKey, $scoped->stepId, $scoped->context]
		);
		self::assertSame($cursor, $scoped->cursor);
		self::assertSame($scope, $scoped->scope);
		self::assertSame('2025', $original->scope?->cursorKey);
	}//end testForScopeKeepsEverySettingAndSwapsTheScope()
}//end class

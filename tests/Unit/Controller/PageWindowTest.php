<?php

/**
 * Unit tests for PageWindow.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\PageWindow;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the limit and offset of a list request are kept inside safe bounds.
 */
#[CoversClass(PageWindow::class)]
class PageWindowTest extends TestCase {

	/**
	 * Request parameters with the window they must give, with the default limit of 50.
	 *
	 * @return array<string, array{array<string, mixed>, array{limit: int, offset: int}}>
	 */
	public static function requests(): array {
		return [
			'no parameters give the default window'  => [[], ['limit' => 50, 'offset' => 0]],
			'a given window is kept'                 => [['limit' => '20', 'offset' => '40'], ['limit' => 20, 'offset' => 40]],
			'the limit is capped at the maximum'     => [['limit' => '501'], ['limit' => 500, 'offset' => 0]],
			'the maximum itself is allowed'          => [['limit' => '500'], ['limit' => 500, 'offset' => 0]],
			'a zero limit becomes one'               => [['limit' => '0'], ['limit' => 1, 'offset' => 0]],
			'a negative limit becomes one'           => [['limit' => '-5'], ['limit' => 1, 'offset' => 0]],
			'a negative offset becomes zero'         => [['offset' => '-10'], ['limit' => 50, 'offset' => 0]],
			'text parameters count as zero'          => [['limit' => 'many', 'offset' => 'far'], ['limit' => 1, 'offset' => 0]],
		];

	}//end requests()

	/**
	 * The window follows the request, clamped to its bounds.
	 *
	 * @param array<string, mixed>           $params   The request parameters.
	 * @param array{limit: int, offset: int} $expected The window it must give.
	 *
	 * @return void
	 */
	#[DataProvider('requests')]
	public function testFromRequestClampsLimitAndOffset(array $params, array $expected): void {
		$request = $this->createStub(type: IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default=null): mixed => ($params[$key] ?? $default)
		);

		$this->assertSame(expected: $expected, actual: PageWindow::fromRequest(request: $request));

	}//end testFromRequestClampsLimitAndOffset()

	/**
	 * The caller's default limit applies when the request names none, and is clamped too.
	 *
	 * @return void
	 */
	public function testFromRequestUsesTheCallersDefaultLimit(): void {
		$request = $this->createStub(type: IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, mixed $default=null): mixed => $default
		);

		$this->assertSame(
			expected: ['limit' => 25, 'offset' => 0],
			actual: PageWindow::fromRequest(request: $request, defaultLimit: 25)
		);
		$this->assertSame(
			expected: ['limit' => 500, 'offset' => 0],
			actual: PageWindow::fromRequest(request: $request, defaultLimit: 9999)
		);

	}//end testFromRequestUsesTheCallersDefaultLimit()
}//end class

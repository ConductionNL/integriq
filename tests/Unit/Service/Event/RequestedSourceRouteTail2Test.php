<?php

/**
 * Tail unit tests for RequestedSourceRoute::target().
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Event;

use InvalidArgumentException;
use OCA\Integriq\Service\Event\RequestedSourceRoute;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The refusals of target(): no target, no Source, and a disabled Source.
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */
#[CoversClass(RequestedSourceRoute::class)]
class RequestedSourceRouteTail2Test extends TestCase {

	/**
	 * A delivery event naming a Source and a requesting app.
	 *
	 * @param array<string, mixed> $payload The payload.
	 * @param string $app The requesting app.
	 *
	 * @return array<string, mixed>
	 */
	private static function event(array $payload, string $app = 'opencatalogi'): array {
		return ['data' => ['payload' => $payload, 'delivery' => ['sourceApp' => $app]]];

	}//end event()

	/**
	 * A payload without a target Source is refused.
	 *
	 * @return void
	 */
	public function testPayloadWithoutTargetIsRefused(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->expects($this->never())->method('find');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('the delivery names no target Source and requesting app');

		(new RequestedSourceRoute(objectService: $objectService))->target(self::event(payload: ['body' => []]));

	}//end testPayloadWithoutTargetIsRefused()

	/**
	 * A missing requesting app is refused even with a target.
	 *
	 * @return void
	 */
	public function testMissingRequestingAppIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('names no target Source');

		(new RequestedSourceRoute(objectService: ObjectServiceMockBuilder::make($this)))
			->target(self::event(payload: ['targetSource' => 'src-1'], app: ''));

	}//end testMissingRequestingAppIsRefused()

	/**
	 * A lookup that throws reads as a Source that does not exist.
	 *
	 * @return void
	 */
	public function testLookupFailureReadsAsMissingSource(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('find')->willThrowException(new RuntimeException('gone'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('the Source src-1 does not exist');

		(new RequestedSourceRoute(objectService: $objectService))
			->target(self::event(payload: ['targetSource' => ' src-1 ']));

	}//end testLookupFailureReadsAsMissingSource()

	/**
	 * A lookup that answers null reads as a Source that does not exist.
	 *
	 * @return void
	 */
	public function testNullLookupReadsAsMissingSource(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('find')->willReturn(null);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('the Source src-2 does not exist');

		(new RequestedSourceRoute(objectService: $objectService))
			->target(self::event(payload: ['targetSource' => 'src-2']));

	}//end testNullLookupReadsAsMissingSource()

	/**
	 * A disabled Source of the requesting app is refused.
	 *
	 * @return void
	 */
	public function testDisabledSourceIsRefused(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('find')->willReturn(
			ObjectServiceMockBuilder::objectEntity(
				$this,
				['isEnabled' => false, 'configuration' => ['requestedBy' => ['app' => 'opencatalogi']]],
				'src-3'
			)
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('the Source src-3 is disabled');

		(new RequestedSourceRoute(objectService: $objectService))
			->target(self::event(payload: ['targetSource' => 'src-3']));

	}//end testDisabledSourceIsRefused()
}//end class

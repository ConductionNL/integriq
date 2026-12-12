<?php

/**
 * Unit tests for LastContactQuery against malformed read answers.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound;

use OCA\Integriq\Outbound\LastContactQuery;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A results value that is not a list reads as no messages: never contacted.
 */
#[CoversClass(LastContactQuery::class)]
final class LastContactQueryShapeTest extends TestCase {

	public function testANonListResultIsNeverContacted(): void {
		$objects = $this->createMock(ORObjectService::class);
		$objects->expects($this->once())->method('findAll')->willReturn(['results' => 'not a list']);

		$answer = (new LastContactQuery($objects))->lastContact('zaak/1', 'jan@example.org');

		self::assertSame(['contacted' => false, 'at' => null, 'message' => null], $answer);
	}//end testANonListResultIsNeverContacted()
}//end class

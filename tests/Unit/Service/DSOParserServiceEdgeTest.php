<?php

/**
 * Edge cases of the DSO parser: offset dates, junk entries and unknown geometry.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DSOParserService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers the fallback branches of DSOParserService.
 */
#[CoversClass(DSOParserService::class)]
final class DSOParserServiceEdgeTest extends TestCase {

	/**
	 * A date-time with a UTC offset is a valid ISO date.
	 *
	 * @return void
	 */
	public function testOffsetDateTimeIsValid(): void {
		$parser = new DSOParserService($this->createMock(LoggerInterface::class));

		$this->assertTrue($parser->validateISODate('2026-10-08T10:15:00+02:00'));
	}//end testOffsetDateTimeIsValid()

	/**
	 * Junk activities and attachments are skipped, a nameless attachment is numbered,
	 * the project description is kept and an unknown geometry is logged and dropped.
	 *
	 * @return void
	 */
	public function testParseRequestSkipsJunkAndKeepsDescription(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('info')
			->with('DSO: GML conversion not fully implemented for complex geometries');
		$parser = new DSOParserService($logger);

		$request = $parser->parseRequest(
			[
				'projectbeschrijving' => 'Dakkapel',
				'activiteiten' => ['not an activity', ['activityId' => 'A1']],
				'bijlagen' => ['junk', ['url' => 'https://x.invalid/']],
				'locatie' => ['gmlGeometrie' => '<gml:Polygon/>'],
			]
		);

		$this->assertSame('Dakkapel', $request['projectbeschrijving']);
		$this->assertCount(1, $request['activiteiten']);
		$this->assertSame('A1', $request['activiteiten'][0]['activityId']);
		$this->assertSame([['name' => 'bijlage-2', 'url' => 'https://x.invalid/']], $request['bijlagen']);
		$this->assertNull($request['locatie']['geometrie']);
	}//end testParseRequestSkipsJunkAndKeepsDescription()

	/**
	 * Attachments that are not a list parse to none.
	 *
	 * @return void
	 */
	public function testNonListAttachmentsParseToNone(): void {
		$parser = new DSOParserService($this->createMock(LoggerInterface::class));

		$this->assertSame([], $parser->parseRequest(['bijlagen' => 'one.pdf'])['bijlagen']);
	}//end testNonListAttachmentsParseToNone()
}//end class

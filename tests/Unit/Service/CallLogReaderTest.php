<?php

/**
 * CallLogReader: source configuration and call log reads.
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

use OCA\Integriq\Service\CallLogReader;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Every shape the reader normalises.
 */
#[CoversClass(CallLogReader::class)]
final class CallLogReaderTest extends TestCase {

	/**
	 * An entity with data.
	 *
	 * @param array<string,mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);

		return $entity;
	}//end entity()

	/**
	 * A JSON string configuration is decoded; a scalar or broken one is empty.
	 *
	 * @return void
	 */
	public function testSourceConfigShapes(): void {
		$reader = new CallLogReader();

		$this->assertSame(['a' => 1], $reader->sourceConfig(source: self::entity(['configuration' => '{"a":1}'])));
		$this->assertSame([], $reader->sourceConfig(source: self::entity(['configuration' => 'not json'])));
		$this->assertSame([], $reader->sourceConfig(source: self::entity(['configuration' => 5])));
		$this->assertSame(['b' => 2], $reader->sourceConfig(source: self::entity(['configuration' => ['b' => 2]])));
	}//end testSourceConfigShapes()

	/**
	 * No call log reads as status 0 and no body; a JSON body is decoded, other text kept.
	 *
	 * @return void
	 */
	public function testStatusAndBody(): void {
		$reader = new CallLogReader();

		$this->assertSame(0, $reader->statusCode(callLog: null));
		$this->assertNull($reader->responseBody(callLog: null));
		$this->assertSame(201, $reader->statusCode(callLog: self::entity(['statusCode' => '201'])));
		$this->assertSame(['x' => true], $reader->responseBody(callLog: self::entity(['response' => ['body' => '{"x":true}']])));
		$this->assertSame('plain', $reader->responseBody(callLog: self::entity(['response' => ['body' => 'plain']])));
	}//end testStatusAndBody()
}//end class

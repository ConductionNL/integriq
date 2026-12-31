<?php

/**
 * Unit tests for FscServiceRef and SourceCallTarget: an FSC service reference and a resolved source-call target.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Fsc
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Fsc;

use OCA\Integriq\Flow\SourceCallTarget;
use OCA\Integriq\Service\Fsc\FscServiceRef;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Path encoding, descriptions and the log context.
 */
class ServiceRefAndTargetTest extends TestCase {

	public function testTheDirectoryPathEncodesBothParts(): void {
		$ref = new FscServiceRef(organisation: '0000/123 4', service: 'zaken api');
		$this->assertSame('/organisations/0000%2F123%204/services/zaken%20api', $ref->directoryPath());
		$this->assertSame('organisation "0000/123 4" and service "zaken api"', $ref->described());

	}//end testTheDirectoryPathEncodesBothParts()

	public function testASourceCallTargetNamesWhereItCalls(): void {
		$source = new ObjectEntity();
		$target = new SourceCallTarget(reference: 'zrc', source: $source, endpoint: '/zaken', method: 'POST', accepted: [200, 201], decode: 'json');
		$this->assertSame(['source' => 'zrc', 'endpoint' => '/zaken', 'method' => 'POST'], $target->where());
		$this->assertSame($source, $target->source);
		$this->assertSame([200, 201], $target->accepted);
		$this->assertSame('json', $target->decode);

	}//end testASourceCallTargetNamesWhereItCalls()
}//end class

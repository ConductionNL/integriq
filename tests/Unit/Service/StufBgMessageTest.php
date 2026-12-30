<?php

/**
 * Unit tests for StufBgMessage.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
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

use OCA\Integriq\Service\StufBgMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

#[CoversClass(\OCA\Integriq\Service\StufBgMessage::class)]
final class StufBgMessageTest extends TestCase {

	/**
	 * The message keeps its body and namespace map, with the resolved URIs empty until set.
	 *
	 * @return void
	 */
	public function testTheMessageKeepsItsBodyAndNamespaces(): void {
		$body = new SimpleXMLElement('<Body><npsLv01/></Body>');
		$message = new StufBgMessage(body: $body, namespaces: ['BG' => 'http://www.egem.nl/StUF/sector/bg/0310']);

		$this->assertSame($body, $message->body);
		$this->assertSame(['BG' => 'http://www.egem.nl/StUF/sector/bg/0310'], $message->namespaces);
		$this->assertSame('', $message->bgNs);
		$this->assertSame('', $message->stufNs);

	}//end testTheMessageKeepsItsBodyAndNamespaces()
}//end class

<?php

/**
 * The SCIM protocol helper hands out its discovery documents and query reader.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Directory
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Directory;

use OCA\Integriq\Directory\ScimDiscovery;
use OCA\Integriq\Directory\ScimProtocol;
use OCA\Integriq\Directory\ScimQuery;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Directory\ScimProtocol::class)]
class ScimProtocolTest extends TestCase {

	/**
	 * It bundles the discovery documents and the query reader and names the result ceiling.
	 *
	 * @return void
	 */
	public function testItBundlesDiscoveryAndQuery(): void {
		$protocol = new ScimProtocol(request: $this->createMock(IRequest::class));

		$this->assertInstanceOf(ScimDiscovery::class, $protocol->discovery());
		$this->assertInstanceOf(ScimQuery::class, $protocol->query());
		$this->assertSame(ScimDiscovery::MAX_RESULTS, $protocol->maxResults());
	}//end testItBundlesDiscoveryAndQuery()
}//end class

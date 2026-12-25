<?php

/**
 * Unit tests for SamlCurrentAddress.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp\Adapter;

use OCA\Integriq\Auth\Idp\Adapter\SamlCurrentAddress;
use OneLogin\Saml2\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pinning the toolkit's idea of the current address, and restoring it.
 */
#[CoversClass(SamlCurrentAddress::class)]
final class SamlCurrentAddressTest extends TestCase {

	/**
	 * An http address without a port pins port 80; the restore puts the request back.
	 *
	 * @return void
	 */
	public function testHttpAddressWithoutPortPinsPort80AndRestores(): void {
		$_SERVER['REQUEST_URI'] = '/original';
		$_SERVER['QUERY_STRING'] = 'a=1';

		$restore = (new SamlCurrentAddress())->pin(address: 'http://sp.example.com/acs');

		$this->assertSame(80, Utils::getSelfPort());
		$this->assertSame('sp.example.com', Utils::getSelfHost());
		$this->assertSame('/acs', $_SERVER['REQUEST_URI']);
		$this->assertArrayNotHasKey('QUERY_STRING', $_SERVER);

		$restore();

		$this->assertSame('/original', $_SERVER['REQUEST_URI']);
		$this->assertSame('a=1', $_SERVER['QUERY_STRING']);
		unset($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING']);
	}//end testHttpAddressWithoutPortPinsPort80AndRestores()

	/**
	 * An https address without a port pins 443, and the restore puts the toolkit's base path back.
	 *
	 * @return void
	 */
	public function testHttpsAddressPins443AndRestoresTheBasePath(): void {
		Utils::setBaseURLPath('/nextcloud');

		$restore = (new SamlCurrentAddress())->pin(address: 'https://sp.example.com/acs');
		$this->assertSame(expected: 443, actual: Utils::getSelfPort());

		$restore();

		$this->assertSame(expected: '/nextcloud/', actual: Utils::getBaseURLPath());
		Utils::setBaseURLPath('');
		unset($_SERVER['REQUEST_URI']);
	}//end testHttpsAddressPins443AndRestoresTheBasePath()
}//end class

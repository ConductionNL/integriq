<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EudiOfferShape;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The shapes of a credential offer: its callback, when it can be fetched and the offer body.
 */
#[CoversClass(EudiOfferShape::class)]
class EudiOfferShapeTest extends TestCase {

	/**
	 * Only a non-empty string callback address is returned.
	 *
	 * @return void
	 */
	public function testCallbackUrlIsReturnedOnlyWhenItIsANonEmptyString(): void {
		$shape = new EudiOfferShape();

		$this->assertSame('https://example.test/hook', $shape->callbackUrlOf(data: ['callbackUrl' => 'https://example.test/hook']));
		$this->assertNull($shape->callbackUrlOf(data: ['callbackUrl' => '']));
		$this->assertNull($shape->callbackUrlOf(data: ['callbackUrl' => 42]));
		$this->assertNull($shape->callbackUrlOf(data: []));
	}//end testCallbackUrlIsReturnedOnlyWhenItIsANonEmptyString()

	/**
	 * A fresh offer can be fetched; one already fetched, expired by date or revoked or expired by status cannot.
	 *
	 * @return void
	 */
	public function testAnOfferIsFetchableOnlyWhenFreshAndLive(): void {
		$shape = new EudiOfferShape();
		$past  = '2000-01-01T00:00:00+00:00';
		$later = '2999-01-01T00:00:00+00:00';

		$this->assertTrue($shape->isFetchable(data: []));
		$this->assertTrue($shape->isFetchable(data: ['status' => 'issued', 'expiresAt' => $later]));
		$this->assertFalse($shape->isFetchable(data: ['offerFetchedAt' => '2026-12-01T10:00:00+00:00']));
		$this->assertFalse($shape->isFetchable(data: ['expiresAt' => $past]));
		$this->assertFalse($shape->isFetchable(data: ['status' => 'revoked']));
		$this->assertFalse($shape->isFetchable(data: ['status' => 'expired']));
	}//end testAnOfferIsFetchableOnlyWhenFreshAndLive()

	/**
	 * The offer body names the issuer, the configuration and the pre-authorised code, with a PIN prompt only when required.
	 *
	 * @return void
	 */
	public function testCredentialOfferBodyCarriesTheCodeAndAsksForAPinOnlyWhenRequired(): void {
		$shape = new EudiOfferShape();
		$grant = 'urn:ietf:params:oauth:grant-type:pre-authorized_code';

		$plain = $shape->credentialOfferBody(data: ['format' => 'dc+sd-jwt'], code: 'abc');
		$this->assertSame('openconnector', $plain['credential_issuer']);
		$this->assertSame(['open-badges-3'], $plain['credential_configuration_ids']);
		$this->assertSame(['pre-authorized_code' => 'abc'], $plain['grants'][$grant]);

		$pin = $shape->credentialOfferBody(
			data: ['format' => 'other', 'txCodeRequired' => true, 'credentialConfigurationId' => 'my-config'],
			code: 'xyz'
		);
		$this->assertSame(['my-config'], $pin['credential_configuration_ids']);
		$this->assertSame('xyz', $pin['grants'][$grant]['pre-authorized_code']);
		$this->assertSame('numeric', $pin['grants'][$grant]['tx_code']['input_mode']);

		$diploma = $shape->credentialOfferBody(data: ['format' => 'jwt_vc_json'], code: 'c');
		$this->assertSame(['edci-diploma'], $diploma['credential_configuration_ids']);
	}//end testCredentialOfferBodyCarriesTheCodeAndAsksForAPinOnlyWhenRequired()

	/**
	 * The callback request is the raw body, a JSON content type, the signature header and a 15 second timeout.
	 *
	 * @return void
	 */
	public function testCallbackRequestSignsTheRawBody(): void {
		$request = (new EudiOfferShape())->callbackRequest(rawBody: '{"a":1}', signature: 'sig123');

		$this->assertSame('{"a":1}', $request['body']);
		$this->assertSame('application/json', $request['headers']['Content-Type']);
		$this->assertSame('sig123', $request['headers']['X-OpenConnector-Signature']);
		$this->assertSame(15, $request['timeout']);
	}//end testCallbackRequestSignsTheRawBody()
}//end class

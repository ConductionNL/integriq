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


declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EudiOfferShape;
use PHPUnit\Framework\TestCase;

/**
 * The shapes an EUDI credential offer takes: its callback, whether it can still be fetched, and its bodies.
 *
 * @covers \OCA\Integriq\Service\EudiOfferShape
 *
 * @spec openspec/specs/flow-sync-steps/spec.md
 */
class EudiOfferShapeTest extends TestCase {

	/**
	 * Only a non-empty string is a callback URL.
	 *
	 * @return void
	 */
	public function testOnlyANonEmptyStringIsACallbackUrl(): void {
		$shape = new EudiOfferShape();

		self::assertSame(expected: 'https://example.org/hook', actual: $shape->callbackUrlOf(data: ['callbackUrl' => 'https://example.org/hook']));
		self::assertNull(actual: $shape->callbackUrlOf(data: ['callbackUrl' => '']));
		self::assertNull(actual: $shape->callbackUrlOf(data: ['callbackUrl' => 42]));
		self::assertNull(actual: $shape->callbackUrlOf(data: []));
	}//end testOnlyANonEmptyStringIsACallbackUrl()

	/**
	 * An offer that is open and not expired can be fetched.
	 *
	 * @return void
	 */
	public function testAnOpenOfferCanBeFetched(): void {
		$shape  = new EudiOfferShape();
		$future = (new \DateTime('+1 day'))->format('c');

		self::assertSame(expected: true, actual: $shape->isFetchable(data: ['status' => 'created']));
		self::assertSame(expected: true, actual: $shape->isFetchable(data: ['status' => 'created', 'expiresAt' => $future]));
	}//end testAnOpenOfferCanBeFetched()

	/**
	 * An offer fetched before, expired by its date, or revoked or expired by its status cannot be fetched.
	 *
	 * @return void
	 */
	public function testAFetchedExpiredOrRevokedOfferCannotBeFetched(): void {
		$shape = new EudiOfferShape();
		$past  = (new \DateTime('-1 day'))->format('c');

		self::assertSame(expected: false, actual: $shape->isFetchable(data: ['offerFetchedAt' => '2026-12-01T10:00:00+00:00']));
		self::assertSame(expected: false, actual: $shape->isFetchable(data: ['expiresAt' => $past]));
		self::assertSame(expected: false, actual: $shape->isFetchable(data: ['status' => 'revoked']));
		self::assertSame(expected: false, actual: $shape->isFetchable(data: ['status' => 'expired']));
	}//end testAFetchedExpiredOrRevokedOfferCannotBeFetched()

	/**
	 * The offer body carries the pre-authorized code and, when a PIN is required, how to enter it.
	 *
	 * @return void
	 */
	public function testTheOfferBodyCarriesTheCodeAndThePinHint(): void {
		$shape = new EudiOfferShape();
		$key   = 'urn:ietf:params:oauth:grant-type:pre-authorized_code';

		$plain = $shape->credentialOfferBody(data: ['format' => 'dc+sd-jwt', 'credentialConfigurationId' => 'custom-id'], code: 'abc');
		self::assertSame(expected: 'openconnector', actual: $plain['credential_issuer']);
		self::assertSame(expected: ['custom-id'], actual: $plain['credential_configuration_ids']);
		self::assertSame(expected: ['pre-authorized_code' => 'abc'], actual: $plain['grants'][$key]);

		$pinned = $shape->credentialOfferBody(data: ['format' => 'dc+sd-jwt', 'txCodeRequired' => true], code: 'abc');
		self::assertSame(expected: 'numeric', actual: $pinned['grants'][$key]['tx_code']['input_mode']);
		self::assertSame(expected: 'abc', actual: $pinned['grants'][$key]['pre-authorized_code']);
	}//end testTheOfferBodyCarriesTheCodeAndThePinHint()

	/**
	 * Without a configuration id the format picks one.
	 *
	 * @return void
	 */
	public function testTheFormatPicksTheDefaultConfigurationId(): void {
		$shape = new EudiOfferShape();

		$sdJwt = $shape->credentialOfferBody(data: ['format' => 'dc+sd-jwt'], code: 'c');
		$other = $shape->credentialOfferBody(data: ['format' => 'jwt_vc_json'], code: 'c');

		self::assertSame(expected: ['open-badges-3'], actual: $sdJwt['credential_configuration_ids']);
		self::assertSame(expected: ['edci-diploma'], actual: $other['credential_configuration_ids']);
	}//end testTheFormatPicksTheDefaultConfigurationId()

	/**
	 * The callback request posts the raw body with its signature header and a 15 second timeout.
	 *
	 * @return void
	 */
	public function testTheCallbackRequestCarriesTheSignature(): void {
		$request = (new EudiOfferShape())->callbackRequest(rawBody: '{"a":1}', signature: 'sig');

		self::assertSame(
			expected: [
				'body'    => '{"a":1}',
				'headers' => ['Content-Type' => 'application/json', 'X-OpenConnector-Signature' => 'sig'],
				'timeout' => 15,
			],
			actual: $request
		);
	}//end testTheCallbackRequestCarriesTheSignature()
}//end class

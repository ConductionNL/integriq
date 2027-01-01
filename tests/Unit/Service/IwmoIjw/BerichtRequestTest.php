<?php

/**
 * Unit tests for BerichtRequest: the options a bericht is posted with.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IwmoIjw
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/iwmo-ijw-adapter/spec.md#scenario-the-rest-provider-sends-the-expected-bearer-auth-header
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IwmoIjw;

use OCA\Integriq\Service\IwmoIjw\BerichtRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A bericht request carries its URL, headers and envelope, and never throws on an error status.
 */
#[CoversClass(BerichtRequest::class)]
class BerichtRequestTest extends TestCase {

	/**
	 * A new request has the URL it was made with and no mTLS, auth, headers or envelope.
	 *
	 * @return void
	 */
	public function testANewRequestIsEmptyExceptForItsUrl(): void {
		$request = new BerichtRequest(url: 'https://gemeente.example/ijw');

		$this->assertSame(expected: 'https://gemeente.example/ijw', actual: $request->url);
		$this->assertFalse(condition: $request->useMtls);
		$this->assertSame(expected: [], actual: $request->authConfig);
		$this->assertSame(expected: [], actual: $request->headers);
		$this->assertSame(expected: '', actual: $request->envelopeXml);
	}//end testANewRequestIsEmptyExceptForItsUrl()

	/**
	 * The Guzzle options carry the headers, the envelope as the body, and ask for no exception on an error status.
	 *
	 * @return void
	 */
	public function testGuzzleOptionsCarryTheHeadersAndTheEnvelope(): void {
		$request              = new BerichtRequest(url: 'https://gemeente.example/ijw');
		$request->headers     = ['Authorization' => 'Bearer abc', 'Content-Type' => 'application/soap+xml'];
		$request->envelopeXml = '<Envelope><Body/></Envelope>';

		$this->assertSame(
			expected: [
				'headers'     => ['Authorization' => 'Bearer abc', 'Content-Type' => 'application/soap+xml'],
				'body'        => '<Envelope><Body/></Envelope>',
				'http_errors' => false,
			],
			actual: $request->guzzleOptions()
		);
	}//end testGuzzleOptionsCarryTheHeadersAndTheEnvelope()

	/**
	 * The options leave the URL and the mTLS settings out: the transport reads those itself.
	 *
	 * @return void
	 */
	public function testGuzzleOptionsDoNotCarryTheUrlOrTheMtlsSettings(): void {
		$request             = new BerichtRequest(url: 'https://gemeente.example/ijw');
		$request->useMtls    = true;
		$request->authConfig = ['mode' => 'mtls'];

		$options = $request->guzzleOptions();

		$this->assertSame(expected: ['headers', 'body', 'http_errors'], actual: array_keys($options));
		$this->assertFalse(condition: $options['http_errors']);
	}//end testGuzzleOptionsDoNotCarryTheUrlOrTheMtlsSettings()
}//end class

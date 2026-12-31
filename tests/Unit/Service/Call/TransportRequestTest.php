<?php

/**
 * Unit tests for TransportRequest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\TransportRequest;
use PHPUnit\Framework\TestCase;

/**
 * An outbound request carries its headers and options to Guzzle in one array.
 *
 * @spec openspec/specs/mtls-client-certificate-transport/spec.md#scenario-dsoclient-routes-through-the-mtls-transport-when-configured
 */
final class TransportRequestTest extends TestCase {

	/**
	 * A new request is a POST with no URL, headers or options, and keeps its auth settings.
	 *
	 * @return void
	 */
	public function testANewRequestStartsAsAnEmptyPost(): void {
		$request = new TransportRequest(authConfig: ['mode' => 'mtls'], useMtls: true);

		$this->assertSame(expected: 'POST', actual: $request->method);
		$this->assertSame(expected: '', actual: $request->url);
		$this->assertSame(expected: [], actual: $request->headers);
		$this->assertSame(expected: ['mode' => 'mtls'], actual: $request->authConfig);
		$this->assertTrue(condition: $request->useMtls);
		$this->assertSame(expected: ['headers' => []], actual: $request->guzzleOptions());
	}//end testANewRequestStartsAsAnEmptyPost()

	/**
	 * The headers sit under `headers` and the other options follow unchanged.
	 *
	 * @return void
	 */
	public function testGuzzleOptionsPutHeadersFirstThenTheOptions(): void {
		$request = new TransportRequest(authConfig: [], useMtls: false);
		$request->headers = ['Accept' => 'application/xml'];
		$request->options = ['cert' => '/tmp/client.pem', 'timeout' => 30];

		$options = $request->guzzleOptions();

		$this->assertSame(expected: ['headers', 'cert', 'timeout'], actual: array_keys(array: $options));
		$this->assertSame(expected: ['Accept' => 'application/xml'], actual: $options['headers']);
		$this->assertSame(expected: '/tmp/client.pem', actual: $options['cert']);
		$this->assertSame(expected: 30, actual: $options['timeout']);
	}//end testGuzzleOptionsPutHeadersFirstThenTheOptions()

	/**
	 * The headers of the request win over a `headers` entry among the options.
	 *
	 * @return void
	 */
	public function testTheRequestHeadersWinOverAHeadersOption(): void {
		$request = new TransportRequest(authConfig: [], useMtls: false);
		$request->headers = ['X-Real' => '1'];
		$request->options = ['headers' => ['X-Stray' => '1']];

		$this->assertSame(expected: ['headers' => ['X-Real' => '1']], actual: $request->guzzleOptions());
	}//end testTheRequestHeadersWinOverAHeadersOption()
}//end class

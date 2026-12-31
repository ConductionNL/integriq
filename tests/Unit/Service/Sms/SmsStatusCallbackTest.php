<?php

/**
 * Unit tests for SmsStatusCallback, the delivery report a provider posts back.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Sms
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sms;

use OCA\Integriq\Service\Sms\SmsStatusCallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The callback keeps what a signature check reads and finds a header by name
 * in any case.
 */
#[CoversClass(SmsStatusCallback::class)]
final class SmsStatusCallbackTest extends TestCase {

	/**
	 * The callback keeps the url, the raw body, the parameters and the key.
	 *
	 * @return void
	 */
	public function testItKeepsWhatASignatureCheckReads(): void {
		$callback = new SmsStatusCallback(
			url: 'https://nc.example/apps/integriq/api/sms/status',
			rawBody: 'id=abc&status=delivered',
			params: ['id' => 'abc', 'status' => 'delivered'],
			headers: ['x-signature' => 'sig'],
			signingKey: 'key-1',
		);

		$this->assertSame(expected: 'https://nc.example/apps/integriq/api/sms/status', actual: $callback->url);
		$this->assertSame(expected: 'id=abc&status=delivered', actual: $callback->rawBody);
		$this->assertSame(expected: ['id' => 'abc', 'status' => 'delivered'], actual: $callback->params);
		$this->assertSame(expected: 'key-1', actual: $callback->signingKey);
	}//end testItKeepsWhatASignatureCheckReads()

	/**
	 * A header is found whatever the case of the name asked for.
	 *
	 * @return void
	 */
	public function testAHeaderIsFoundByNameInAnyCase(): void {
		$callback = new SmsStatusCallback(url: 'u', rawBody: '', params: [], headers: ['x-messagebird-signature-jwt' => 'jwt-value']);

		$this->assertSame(expected: 'jwt-value', actual: $callback->header('X-MessageBird-Signature-JWT'));
		$this->assertSame(expected: 'jwt-value', actual: $callback->header('x-messagebird-signature-jwt'));
	}//end testAHeaderIsFoundByNameInAnyCase()

	/**
	 * A missing header reads as an empty string, and a callback without
	 * headers or key has none.
	 *
	 * @return void
	 */
	public function testAMissingHeaderIsEmpty(): void {
		$callback = new SmsStatusCallback(url: 'u', rawBody: '', params: []);

		$this->assertSame(expected: '', actual: $callback->header('X-Signature'));
		$this->assertSame(expected: [], actual: $callback->headers);
		$this->assertNull(actual: $callback->signingKey);
	}//end testAMissingHeaderIsEmpty()
}//end class

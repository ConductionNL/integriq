<?php

/**
 * Tests for NotifyCall, the values of one NotifyNL call.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Sms
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sms;

use OCA\Integriq\Service\Sms\NotifyCall;
use PHPUnit\Framework\TestCase;

/**
 * A call carries its method, path and optional JSON body unchanged.
 *
 * @spec openspec/specs/notifynl-sms-channel/spec.md#requirement-log-and-notifynl-rest-provider-bindings-req-002
 */
final class NotifyCallTest extends TestCase {
	/**
	 * A call keeps the method, path and body it was built with.
	 *
	 * @return void
	 */
	public function testACallKeepsItsMethodPathAndBody(): void {
		$body = ['phone_number' => '+31612345678', 'template_id' => 'tpl-1'];
		$call = new NotifyCall(method: 'POST', path: '/v2/notifications/sms', jsonBody: $body);

		$this->assertSame(expected: 'POST', actual: $call->method);
		$this->assertSame(expected: '/v2/notifications/sms', actual: $call->path);
		$this->assertSame(expected: $body, actual: $call->jsonBody);
	}//end testACallKeepsItsMethodPathAndBody()

	/**
	 * A call built without a body has none, so a status read sends no payload.
	 *
	 * @return void
	 */
	public function testACallWithoutABodyHasNone(): void {
		$call = new NotifyCall(method: 'GET', path: '/v2/notifications/abc');

		$this->assertNull(actual: $call->jsonBody);
	}//end testACallWithoutABodyHasNone()

	/**
	 * An empty body is kept as an empty list, not turned into no body.
	 *
	 * @return void
	 */
	public function testAnEmptyBodyIsNotTurnedIntoNoBody(): void {
		$call = new NotifyCall(method: 'POST', path: '/v2/notifications/email', jsonBody: []);

		$this->assertSame(expected: [], actual: $call->jsonBody);
	}//end testAnEmptyBodyIsNotTurnedIntoNoBody()
}//end class

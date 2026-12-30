<?php

/**
 * The value carriers of connection health and endpoint requests.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CertificateExpiry;
use OCA\Integriq\Service\ConnectionAlertNotice;
use OCA\Integriq\Service\ConnectionVerdict;
use OCA\Integriq\Service\Endpoint\ForwardedRequest;
use OCA\Integriq\Service\EndpointSchemaRequest;
use PHPUnit\Framework\TestCase;

/**
 * Each carrier hands back what it was built with, and its optional parts start empty.
 *
 * @covers \OCA\Integriq\Service\CertificateExpiry
 * @covers \OCA\Integriq\Service\ConnectionAlertNotice
 * @covers \OCA\Integriq\Service\ConnectionVerdict
 * @covers \OCA\Integriq\Service\Endpoint\ForwardedRequest
 * @covers \OCA\Integriq\Service\EndpointSchemaRequest
 */
class ConnectionAndEndpointCarriersTest extends TestCase {
	/**
	 * A certificate expiry has no renew link or unknown reason until set.
	 *
	 * @return void
	 */
	public function testCertificateExpiryStartsWithoutRenewUrlOrReason(): void {
		$expiry = new CertificateExpiry(keptIn: 'vault', notAfter: '2027-03-01');

		$this->assertSame(expected: 'vault', actual: $expiry->keptIn);
		$this->assertSame(expected: '2027-03-01', actual: $expiry->notAfter);
		$this->assertNull(actual: $expiry->renewUrl);
		$this->assertNull(actual: $expiry->unknownReason);

		$expiry->renewUrl = 'https://ca.example/renew';
		$this->assertSame(expected: 'https://ca.example/renew', actual: $expiry->renewUrl);
	}

	/**
	 * A certificate whose end date is unknown keeps a null end date.
	 *
	 * @return void
	 */
	public function testCertificateExpiryAllowsAnUnknownEndDate(): void {
		$expiry = new CertificateExpiry(keptIn: 'file', notAfter: null);

		$this->assertNull(actual: $expiry->notAfter);
	}

	/**
	 * A connection verdict is unchecked until a time is set on it.
	 *
	 * @return void
	 */
	public function testConnectionVerdictStartsUnchecked(): void {
		$verdict = new ConnectionVerdict(status: 'down', message: 'timeout');

		$this->assertSame(expected: 'down', actual: $verdict->status);
		$this->assertSame(expected: 'timeout', actual: $verdict->message);
		$this->assertNull(actual: $verdict->checkedAt);
	}

	/**
	 * An alert notice keeps its reason, channel and moment.
	 *
	 * @return void
	 */
	public function testConnectionAlertNoticeKeepsReasonChannelAndMoment(): void {
		$notice = new ConnectionAlertNotice(reason: 'down', channel: 'talk', now: 1798000000);

		$this->assertSame(expected: 'down', actual: $notice->reason);
		$this->assertSame(expected: 'talk', actual: $notice->channel);
		$this->assertSame(expected: 1798000000, actual: $notice->now);
	}

	/**
	 * A forwarded request keeps the upstream path, headers and raw body.
	 *
	 * @return void
	 */
	public function testForwardedRequestKeepsPathHeadersAndBody(): void {
		$forwarded = new ForwardedRequest(upstreamPath: '/v1/items', headers: ['Accept' => 'application/json'], rawBody: '{"a":1}');

		$this->assertSame(expected: '/v1/items', actual: $forwarded->upstreamPath);
		$this->assertSame(expected: ['Accept' => 'application/json'], actual: $forwarded->headers);
		$this->assertSame(expected: '{"a":1}', actual: $forwarded->rawBody);
	}

	/**
	 * An endpoint schema request starts with empty parameters and amends the response.
	 *
	 * @return void
	 */
	public function testEndpointSchemaRequestDefaults(): void {
		$request = new EndpointSchemaRequest(endpointData: ['path' => '/items'], request: ['method' => 'GET']);

		$this->assertSame(expected: ['path' => '/items'], actual: $request->endpointData);
		$this->assertSame(expected: ['method' => 'GET'], actual: $request->request);
		$this->assertNull(actual: $request->mapper);
		$this->assertSame(expected: [], actual: $request->parameters);
		$this->assertSame(expected: [], actual: $request->pathParams);
		$this->assertTrue(condition: $request->amendResponse);
	}
}

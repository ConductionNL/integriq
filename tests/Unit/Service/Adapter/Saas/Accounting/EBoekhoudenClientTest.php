<?php

/**
 * Tests for the read-only e-Boekhouden client: allowlist, session, rate limit.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting;

use OCA\Integriq\Service\Adapter\Saas\Accounting\AccountingSourceException;
use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenClient;
use PHPUnit\Framework\TestCase;

/**
 * REQ-ACS-002, REQ-ACS-003 (rate limit) and REQ-ACS-004 (token only in the session body).
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
 */
class EBoekhoudenClientTest extends TestCase {

	/**
	 * Only GET, and POST/DELETE on the session, are allowed.
	 *
	 * @return void
	 */
	public function testAllowlistRefusesWrites(): void {
		self::assertTrue(EBoekhoudenClient::allows('GET', '/v1/mutation'));
		self::assertTrue(EBoekhoudenClient::allows('POST', '/v1/session'));
		self::assertTrue(EBoekhoudenClient::allows('DELETE', '/v1/session'));
		self::assertFalse(EBoekhoudenClient::allows('POST', '/v1/mutation'));
		self::assertFalse(EBoekhoudenClient::allows('PATCH', '/v1/ledger/1'));
		self::assertFalse(EBoekhoudenClient::allows('DELETE', '/v1/costcenter/1'));
	}//end testAllowlistRefusesWrites()

	/**
	 * A write is refused before any request leaves.
	 *
	 * @return void
	 */
	public function testWriteIsRefusedWithoutARequest(): void {
		$transport = new FixtureTransport();
		$client    = new EBoekhoudenClient(transport: $transport, apiToken: 'api-token-fixture');
		$method    = new \ReflectionMethod($client, 'call');

		try {
			$method->invoke($client, 'POST', '/v1/mutation', []);
			self::fail('A write was not refused.');
		} catch (AccountingSourceException $e) {
			self::assertSame('write-refused', $e->reason);
		}

		self::assertSame([], $transport->calls);
	}//end testWriteIsRefusedWithoutARequest()

	/**
	 * The API token goes only in the session body; data calls carry the session token.
	 *
	 * @return void
	 */
	public function testTokenOnlyInSessionBody(): void {
		$transport = new FixtureTransport();
		$client    = new EBoekhoudenClient(transport: $transport, apiToken: 'api-token-fixture');
		$client->get('/v1/ledger');
		$client->close();

		self::assertSame('POST', $transport->calls[0]['method']);
		self::assertSame(['accessToken' => 'api-token-fixture', 'source' => 'integriq'], $transport->calls[0]['json']);
		foreach (array_slice($transport->calls, 1) as $call) {
			self::assertStringNotContainsString('api-token-fixture', (string) json_encode($call));
			self::assertSame('Bearer session-token-fixture', $call['headers']['Authorization']);
		}

		self::assertSame('DELETE', end($transport->calls)['method']);
	}//end testTokenOnlyInSessionBody()

	/**
	 * One 429 waits Retry-After seconds and repeats.
	 *
	 * @return void
	 */
	public function testOneRateLimitWaitsAndRepeats(): void {
		$transport = new FixtureTransport();
		$transport->queued['GET /v1/ledger'] = [['status' => 429, 'headers' => ['Retry-After' => '2'], 'body' => '{}']];
		$slept     = [];
		$client    = new EBoekhoudenClient(transport: $transport, apiToken: 't', sleep: function (int $s) use (&$slept): void {
			$slept[] = $s;
		});

		$answer = $client->get('/v1/ledger');

		self::assertSame([2], $slept);
		self::assertCount(6, $answer['items']);
	}//end testOneRateLimitWaitsAndRepeats()

	/**
	 * A second 429 ends the pull as rate-limited.
	 *
	 * @return void
	 */
	public function testSecondRateLimitEndsThePull(): void {
		$transport = new FixtureTransport();
		$limited   = ['status' => 429, 'headers' => ['Retry-After' => '2'], 'body' => '{}'];
		$transport->queued['GET /v1/mutation'] = [$limited, $limited];
		$client = new EBoekhoudenClient(transport: $transport, apiToken: 't', sleep: static function (int $s): void {
		});

		$this->expectException(AccountingSourceException::class);
		$this->expectExceptionMessage('rate limit');
		$client->get('/v1/mutation', ['id[gt]' => 0]);
	}//end testSecondRateLimitEndsThePull()

	/**
	 * A 401 renews the session once and repeats.
	 *
	 * @return void
	 */
	public function testExpiredSessionIsRenewedOnce(): void {
		$transport = new FixtureTransport();
		$transport->queued['GET /v1/ledger'] = [['status' => 401, 'headers' => [], 'body' => '']];
		$client = new EBoekhoudenClient(transport: $transport, apiToken: 't');

		$client->get('/v1/ledger');

		$logins = array_filter($transport->calls, static fn (array $c): bool => $c['method'] === 'POST');
		self::assertCount(2, $logins);
	}//end testExpiredSessionIsRenewedOnce()

	/**
	 * A refused login fails closed.
	 *
	 * @return void
	 */
	public function testRefusedLoginFails(): void {
		$transport = new FixtureTransport();
		$transport->queued['POST /v1/session'] = [['status' => 403, 'headers' => [], 'body' => '{}']];
		$client = new EBoekhoudenClient(transport: $transport, apiToken: 't');

		try {
			$client->get('/v1/ledger');
			self::fail('A refused login did not fail.');
		} catch (AccountingSourceException $e) {
			self::assertSame('login-failed', $e->reason);
		}
	}//end testRefusedLoginFails()
}//end class

<?php

/**
 * Tempo webhook deliveries: signature and event.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\TempoWebhookEvent;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookSignature;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-016: a Tempo delivery is handled only with a valid signature over body and timestamp,
 * and only for the worklog events.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
class TempoWebhookTest extends TestCase {
	/**
	 * A synthetic delivery body, shaped like Tempo's documented worklog.updated example.
	 */
	private const BODY = '{"eventId":"e-1","eventType":"worklog.updated","payload":{"tempoWorklogId":38,"issue":{"id":10001}}}';

	/**
	 * A synthetic timestamp header.
	 */
	private const STAMP = '2026-12-20T15:03:35.786Z';

	/**
	 * A valid signature over body + timestamp verifies; any other refuses.
	 *
	 * @return void
	 */
	public function testOnlyAValidSignatureVerifies(): void {
		$signature = new TempoWebhookSignature(secret: 'test-secret');
		$valid     = hash_hmac('sha256', self::BODY.self::STAMP, 'test-secret');

		self::assertTrue(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => strtoupper($valid)]));
		self::assertFalse(condition: $signature->verify(body: self::BODY.' ', headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => $valid]));
		self::assertFalse(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => '2026-12-20T15:03:36.786Z', 'Tempo-Signature' => $valid]));
		self::assertFalse(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Signature' => hash_hmac('sha256', self::BODY, 'test-secret')]));
		self::assertFalse(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP]));
		self::assertFalse(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => hash_hmac('sha256', self::BODY.self::STAMP, 'other')]));
		$unsigned = new TempoWebhookSignature(secret: '');
		self::assertFalse(condition: $unsigned->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => hash_hmac('sha256', self::BODY.self::STAMP, '')]));
	}//end testOnlyAValidSignatureVerifies()

	/**
	 * A stored JSON object holds one secret per subscription; any of them verifies.
	 *
	 * @return void
	 */
	public function testAnyStoredSubscriptionSecretVerifies(): void {
		$signature = new TempoWebhookSignature(secret: '{"worklog.created":"s-1","worklog.updated":"s-2","worklog.deleted":""}');

		self::assertTrue(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => hash_hmac('sha256', self::BODY.self::STAMP, 's-2')]));
		self::assertFalse(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => hash_hmac('sha256', self::BODY.self::STAMP, '')]));
		self::assertFalse(condition: $signature->verify(body: self::BODY, headers: ['Tempo-Timestamp' => self::STAMP, 'Tempo-Signature' => hash_hmac('sha256', self::BODY.self::STAMP, 's-3')]));
	}//end testAnyStoredSubscriptionSecretVerifies()

	/**
	 * Worklog events name their worklog; plan events, junk and missing ids are not read.
	 *
	 * @return void
	 */
	public function testOnlyWorklogEventsAreRead(): void {
		$event = new TempoWebhookEvent();

		self::assertSame(expected: ['eventId' => 'e-1', 'kind' => 'worklog', 'worklogId' => '38'], actual: $event->read(body: self::BODY));
		self::assertSame(
			expected: ['eventId' => 'e-2', 'kind' => 'worklog-deleted', 'worklogId' => '39'],
			actual: $event->read(body: '{"eventId":"e-2","eventType":"worklog.deleted","payload":{"tempoWorklogId":39}}')
		);
		self::assertSame(expected: 'worklog', actual: $event->read(body: '{"eventId":"e-3","eventType":"worklog.created","payload":{"tempoWorklogId":"40"}}')['kind']);
		self::assertNull(actual: $event->read(body: '{"eventId":"e-4","eventType":"plan.created","payload":{"id":1}}'));
		self::assertNull(actual: $event->read(body: '{"eventId":"e-5","eventType":"worklog.updated","payload":{"tempoWorklogId":"1 OR 1"}}'));
		self::assertNull(actual: $event->read(body: '{"eventType":"worklog.updated","payload":{"tempoWorklogId":41}}'));
		self::assertNull(actual: $event->read(body: '{"eventId":"e-6","eventType":"worklog.updated","payload":"x"}'));
		self::assertNull(actual: $event->read(body: 'not json'));
	}//end testOnlyWorklogEventsAreRead()
}//end class

<?php

/**
 * Jira webhook deliveries: signature, dedupe and event routing.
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

use OCA\Integriq\Service\JiraTempoSync\JiraWebhookDeliveries;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookEvent;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookSignature;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-008: a delivery is handled only with a valid signature, once per
 * delivery id, and only for the events the sync reads.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
class JiraWebhookTest extends TestCase {
	/**
	 * A synthetic delivery body.
	 */
	private const BODY = '{"webhookEvent":"jira:issue_updated","issue":{"id":"10001"}}';

	/**
	 * A valid signature verifies; any other refuses.
	 *
	 * @return void
	 */
	public function testOnlyAValidSignatureVerifies(): void {
		$signature = new JiraWebhookSignature(secret: 'test-secret');
		$valid     = 'sha256='.hash_hmac('sha256', self::BODY, 'test-secret');

		self::assertTrue(condition: $signature->verify(body: self::BODY, header: $valid));
		self::assertFalse(condition: $signature->verify(body: self::BODY.' ', header: $valid));
		self::assertFalse(condition: $signature->verify(body: self::BODY, header: ''));
		self::assertFalse(condition: $signature->verify(body: self::BODY, header: 'sha1='.hash_hmac('sha1', self::BODY, 'test-secret')));
		self::assertFalse(condition: $signature->verify(body: self::BODY, header: 'sha256='.hash_hmac('sha256', self::BODY, 'other')));
		$unsigned = new JiraWebhookSignature(secret: '');
		self::assertFalse(condition: $unsigned->verify(body: self::BODY, header: 'sha256='.hash_hmac('sha256', self::BODY, '')));
	}//end testOnlyAValidSignatureVerifies()

	/**
	 * An uppercase hex digest is the same signature.
	 *
	 * @return void
	 */
	public function testTheDigestIsReadCaseInsensitively(): void {
		$digest = strtoupper(hash_hmac('sha256', self::BODY, 'test-secret'));
		self::assertTrue(condition: (new JiraWebhookSignature(secret: 'test-secret'))->verify(body: self::BODY, header: ' sha256='.$digest.' '));
	}//end testTheDigestIsReadCaseInsensitively()

	/**
	 * The first delivery of an id is handled, a retry is not; an empty id never is.
	 *
	 * @return void
	 */
	public function testARetriedDeliveryIsHandledOnce(): void {
		$seen  = [];
		$cache = $this->createMock(originalClassName: ICache::class);
		$cache->method('hasKey')->willReturnCallback(
			static function (string $key) use (&$seen): bool {
				return isset($seen[$key]);
			}
		);
		$cache->method('set')->willReturnCallback(
			static function (string $key, mixed $value, int $ttl) use (&$seen): bool {
				self::assertSame(expected: JiraWebhookDeliveries::WINDOW, actual: $ttl);
				$seen[$key] = true;
				return true;
			}
		);
		$factory = $this->createMock(originalClassName: ICacheFactory::class);
		$factory->method('createDistributed')->with('integriq-jira-webhook')->willReturn($cache);
		$deliveries = new JiraWebhookDeliveries(cacheFactory: $factory);

		self::assertTrue(condition: $deliveries->firstTime(deliveryId: 'delivery-1'));
		self::assertFalse(condition: $deliveries->firstTime(deliveryId: 'delivery-1'));
		self::assertTrue(condition: $deliveries->firstTime(deliveryId: 'delivery-2'));
		self::assertFalse(condition: $deliveries->firstTime(deliveryId: '  '));
	}//end testARetriedDeliveryIsHandledOnce()

	/**
	 * Each handled event maps to its kind and issue id; others are ignored.
	 *
	 * @return void
	 */
	public function testEventsMapToKindAndIssue(): void {
		$cases = [
			[['webhookEvent' => 'jira:issue_created', 'issue' => ['id' => '10001']], 'issue', '10001'],
			[['webhookEvent' => 'jira:issue_deleted', 'issue' => ['id' => 10002]], 'issue-deleted', '10002'],
			[['webhookEvent' => 'comment_updated', 'issue' => ['id' => '10003'], 'comment' => ['id' => '1']], 'comment', '10003'],
			[['webhookEvent' => 'worklog_created', 'worklog' => ['issueId' => '10004']], 'worklog', '10004'],
			[['webhookEvent' => 'issuelink_created', 'issueLink' => ['sourceIssueId' => 10005]], 'issue', '10005'],
			[['webhookEvent' => 'worklog_deleted', 'worklog' => []], 'worklog', ''],
		];
		foreach ($cases as [$payload, $kind, $issueId]) {
			$event = JiraWebhookEvent::fromPayload(payload: $payload);
			self::assertNotNull(actual: $event);
			self::assertSame(expected: $kind, actual: $event->kind);
			self::assertSame(expected: $issueId, actual: $event->issueId);
		}

		self::assertNull(actual: JiraWebhookEvent::fromPayload(payload: ['webhookEvent' => 'user_created']));
		self::assertNull(actual: JiraWebhookEvent::fromPayload(payload: []));
	}//end testEventsMapToKindAndIssue()
}//end class

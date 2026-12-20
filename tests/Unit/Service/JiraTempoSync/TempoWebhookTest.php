<?php

/**
 * Tempo webhook deliveries: the event.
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
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-016: a Tempo delivery is handled only for the worklog events.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
class TempoWebhookTest extends TestCase {
	/**
	 * A synthetic delivery body, shaped like Tempo's documented worklog.updated example.
	 */
	private const BODY = '{"eventId":"e-1","eventType":"worklog.updated","payload":{"tempoWorklogId":38,"issue":{"id":10001}}}';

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

<?php

/**
 * The call-log answer and the unchanged check of the Jira and Tempo sync.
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

use OCA\Integriq\Service\JiraTempoSync\CallServiceSourceReader;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-004: Retry-After is honoured, and an unchanged object is not written.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class AnswerAndDiffTest extends TestCase {
	/**
	 * A call log's JSON body is decoded; a 429 carries its Retry-After.
	 *
	 * @return void
	 */
	public function testTheAnswerOfACallLog(): void {
		$ok = CallServiceSourceReader::answer(data: ['statusCode' => 200, 'response' => ['body' => '{"accountId":"acc-1"}', 'headers' => []]]);
		self::assertSame(expected: ['accountId' => 'acc-1'], actual: $ok['body']);
		self::assertSame(expected: '', actual: $ok['error']);
		self::assertNull(actual: $ok['retryAfter']);

		$busy = CallServiceSourceReader::answer(data: ['statusCode' => 429, 'response' => ['body' => 'slow down', 'headers' => ['Retry-After' => ['30']]]]);
		self::assertSame(expected: [], actual: $busy['body']);
		self::assertSame(expected: 30, actual: $busy['retryAfter']);
		self::assertSame(expected: 'The source answered HTTP 429.', actual: $busy['error']);
	}//end testTheAnswerOfACallLog()

	/**
	 * Only the written fields count; numbers compare by value.
	 *
	 * @return void
	 */
	public function testTheUnchangedCheck(): void {
		$fields = ['hours' => 1.5, 'billable' => true, 'properties' => [['name' => 'type', 'value' => 'bug']]];

		self::assertSame(expected: PayloadDiff::CREATED, actual: (new PayloadDiff())->change(stored: null, fields: $fields));
		$stored = ['hours' => 1.50, 'other' => 'kept'] + $fields;
		self::assertSame(expected: PayloadDiff::UNCHANGED, actual: (new PayloadDiff())->change(stored: $stored, fields: $fields));
		self::assertSame(expected: PayloadDiff::UPDATED, actual: (new PayloadDiff())->change(stored: ['hours' => 2] + $fields, fields: $fields));
		self::assertSame(expected: PayloadDiff::UPDATED, actual: (new PayloadDiff())->change(stored: ['properties' => []] + $fields, fields: $fields));
		self::assertSame(expected: PayloadDiff::UPDATED, actual: (new PayloadDiff())->change(stored: ['hours' => '1.5'] + $fields, fields: $fields));
	}//end testTheUnchangedCheck()

	/**
	 * What the store does to a written object is no change: it drops empty fields and may reorder a list of
	 * plain values, and writes date-times back in UTC. Live run, 20 Dec 2026: cases, leads and tickets were "updated"
	 * again on each pass because of these.
	 *
	 * @return void
	 */
	public function testTheStoresOwnShapeIsNoChange(): void {
		$diff   = new PayloadDiff();
		$fields = [
			'description'   => '',
			'endDate'       => null,
			'blockingCases' => [],
			'tags'          => ['publicatie:nog-niet', 'jira-status:To Do'],
			'related'       => ['c', 'a', 'b'],
			'wonAt'         => '2026-02-01T10:00:00.000+01:00',
			'startDate'     => '2026-02-01',
		];
		$stored = [
			'tags'      => ['jira-status:To Do', 'publicatie:nog-niet'],
			'related'   => ['b', 'c', 'a'],
			'wonAt'     => '2026-02-01T09:00:00+00:00',
			'startDate' => '2026-02-01',
		];

		self::assertSame(expected: PayloadDiff::UNCHANGED, actual: $diff->change(stored: $stored, fields: $fields));
		self::assertSame(expected: PayloadDiff::UPDATED, actual: $diff->change(stored: ['description' => 'Text'] + $stored, fields: $fields));
		$done = ['tags' => ['jira-status:Done', 'publicatie:nog-niet']];
		self::assertSame(expected: PayloadDiff::UPDATED, actual: $diff->change(stored: $done + $stored, fields: $fields));
		self::assertSame(expected: PayloadDiff::UPDATED, actual: $diff->change(stored: ['related' => ['a', 'a', 'b']] + $stored, fields: $fields));

		$later = ['wonAt' => '2026-02-01T10:00:00+00:00'];
		self::assertSame(expected: PayloadDiff::UPDATED, actual: $diff->change(stored: $later + $stored, fields: $fields));
		self::assertSame(expected: PayloadDiff::UPDATED, actual: $diff->change(stored: ['wonAt' => 'not a date'] + $stored, fields: $fields));

		$ordered = ['properties' => [['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '2']]];
		$reversed = ['properties' => array_reverse($ordered['properties'])];
		self::assertSame(expected: PayloadDiff::UPDATED, actual: $diff->change(stored: $reversed, fields: $ordered));
	}//end testTheStoresOwnShapeIsNoChange()
}//end class

<?php

/**
 * Tests for the GitHub delivery and issue mapper of issue tracker sync.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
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

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use InvalidArgumentException;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueMapper;
use OCA\Integriq\Service\IssueTrackerSync\TrackerEvent;
use OCA\Integriq\Service\IssueTrackerSync\TrackerIssue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A GitHub delivery becomes a tracker event and a GitHub issue row becomes a tracker issue.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
#[CoversClass(GitHubIssueMapper::class)]
#[UsesClass(TrackerEvent::class)]
#[UsesClass(TrackerIssue::class)]
final class GitHubIssueMapperTest extends TestCase {

	/**
	 * An issue row as GitHub sends it.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function row(): array {
		return [
			'number' => 42,
			'html_url' => 'https://github.com/acme/app/issues/42',
			'title' => 'Broken login',
			'body' => 'It fails.',
			'state' => 'closed',
			'state_reason' => 'completed',
			'updated_at' => '2026-12-30T10:00:00Z',
			'labels' => [['name' => 'bug'], ['name' => ''], 'plain'],
			'assignees' => [['login' => 'alice'], ['login' => 'bob']],
			'milestone' => ['title' => 'v1'],
		];
	}//end row()

	/**
	 * A row maps to every field of the tracker issue, dropping empty label names.
	 *
	 * @return void
	 */
	public function testToIssueMapsEveryField(): void {
		$issue = (new GitHubIssueMapper())->toIssue(repository: 'acme/app', row: $this->row());

		$this->assertSame(expected: 'acme/app', actual: $issue->repository);
		$this->assertSame(expected: 42, actual: $issue->number);
		$this->assertSame(expected: 'https://github.com/acme/app/issues/42', actual: $issue->url);
		$this->assertSame(expected: 'Broken login', actual: $issue->title);
		$this->assertSame(expected: 'It fails.', actual: $issue->body);
		$this->assertSame(expected: 'closed', actual: $issue->state);
		$this->assertSame(expected: 'completed', actual: $issue->stateReason);
		$this->assertSame(expected: ['bug', 'plain'], actual: $issue->labels);
		$this->assertSame(expected: ['alice', 'bob'], actual: $issue->assignees);
		$this->assertSame(expected: 'v1', actual: $issue->milestone);
		$this->assertSame(expected: '2026-12-30T10:00:00Z', actual: $issue->updatedAt);
	}//end testToIssueMapsEveryField()

	/**
	 * A bare row defaults to an open issue without reason, labels, assignees or milestone.
	 *
	 * @return void
	 */
	public function testToIssueDefaultsForABareRow(): void {
		$issue = (new GitHubIssueMapper())->toIssue(repository: 'acme/app', row: ['number' => 1]);

		$this->assertSame(expected: 'open', actual: $issue->state);
		$this->assertNull(actual: $issue->stateReason);
		$this->assertNull(actual: $issue->milestone);
		$this->assertSame(expected: [], actual: $issue->labels);
		$this->assertSame(expected: [], actual: $issue->assignees);
	}//end testToIssueDefaultsForABareRow()

	/**
	 * A state reason that is not a scalar reads as none.
	 *
	 * @return void
	 */
	public function testANonScalarStateReasonReadsAsNone(): void {
		$issue = (new GitHubIssueMapper())->toIssue(repository: 'acme/app', row: ['state_reason' => ['x']]);

		$this->assertNull(actual: $issue->stateReason);
	}//end testANonScalarStateReasonReadsAsNone()

	/**
	 * An issues delivery becomes an event with its issue, action and sender.
	 *
	 * @return void
	 */
	public function testParseEventForAnIssuesDelivery(): void {
		$body = json_encode(
			value: [
				'action' => 'opened',
				'sender' => ['login' => 'carol'],
				'repository' => ['full_name' => 'acme/app'],
				'issue' => $this->row(),
			]
		);

		$event = (new GitHubIssueMapper())->parseEvent(
			headers: ['X-GitHub-Event' => 'issues', 'X-GitHub-Delivery' => 'd-1'],
			body: $body
		);

		$this->assertInstanceOf(expected: TrackerEvent::class, actual: $event);
		$this->assertSame(expected: 'd-1', actual: $event->deliveryId);
		$this->assertSame(expected: 'issue', actual: $event->kind);
		$this->assertSame(expected: 'opened', actual: $event->action);
		$this->assertSame(expected: 'carol', actual: $event->sender);
		$this->assertSame(expected: 42, actual: $event->issue?->number);
		$this->assertNull(actual: $event->comment);
		$this->assertNull(actual: $event->commentUrl);
	}//end testParseEventForAnIssuesDelivery()

	/**
	 * A comment delivery carries the comment text and its link.
	 *
	 * @return void
	 */
	public function testParseEventForACommentDelivery(): void {
		$body = json_encode(
			value: [
				'action' => 'created',
				'repository' => ['full_name' => 'acme/app'],
				'issue' => $this->row(),
				'comment' => ['body' => 'Thanks', 'html_url' => 'https://github.com/acme/app/issues/42#c1'],
			]
		);

		$event = (new GitHubIssueMapper())->parseEvent(headers: ['x-github-event' => 'issue_comment'], body: $body);

		$this->assertSame(expected: 'comment', actual: $event?->kind);
		$this->assertSame(expected: 'Thanks', actual: $event->comment);
		$this->assertSame(expected: 'https://github.com/acme/app/issues/42#c1', actual: $event->commentUrl);
		$this->assertSame(expected: '', actual: $event->deliveryId);
		$this->assertSame(expected: '', actual: $event->sender);
	}//end testParseEventForACommentDelivery()

	/**
	 * A delivery without a repository name has no issue, and a label delivery has no comment.
	 *
	 * @return void
	 */
	public function testParseEventWithoutARepositoryHasNoIssue(): void {
		$event = (new GitHubIssueMapper())->parseEvent(
			headers: ['x-github-event' => 'label'],
			body: json_encode(value: ['action' => 'created', 'issue' => $this->row(), 'comment' => ['body' => 'x']])
		);

		$this->assertSame(expected: 'label', actual: $event?->kind);
		$this->assertNull(actual: $event->issue);
		$this->assertNull(actual: $event->comment);
	}//end testParseEventWithoutARepositoryHasNoIssue()

	/**
	 * An event kind that is not synced returns null without reading the body.
	 *
	 * @return void
	 */
	public function testParseEventIgnoresOtherEventKinds(): void {
		$this->assertNull(actual: (new GitHubIssueMapper())->parseEvent(headers: ['x-github-event' => 'push'], body: 'not json'));
		$this->assertNull(actual: (new GitHubIssueMapper())->parseEvent(headers: [], body: '{}'));
	}//end testParseEventIgnoresOtherEventKinds()

	/**
	 * A body that is not JSON, or not an object, is refused.
	 *
	 * @return void
	 */
	public function testDecodeRefusesABodyThatIsNotAnObject(): void {
		$mapper = new GitHubIssueMapper();

		$this->assertSame(expected: ['a' => 1], actual: $mapper->decode(body: '{"a":1}'));

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'The delivery body is not JSON.');
		$mapper->decode(body: '{nope');
	}//end testDecodeRefusesABodyThatIsNotAnObject()

	/**
	 * A JSON scalar is refused as not an object.
	 *
	 * @return void
	 */
	public function testDecodeRefusesAScalar(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'The delivery body is not an object.');
		(new GitHubIssueMapper())->decode(body: '5');
	}//end testDecodeRefusesAScalar()
}//end class

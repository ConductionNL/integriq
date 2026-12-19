<?php

/**
 * Tests for the GitHub adapter of the issue-tracker sync, against recorded GitHub payloads.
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

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Task 2.1 of issue-tracker-sync: the adapter's read verbs and webhook parsing.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class GitHubIssueAdapterTest extends TestCase {
	/**
	 * Read one fixture.
	 *
	 * @param string $name The fixture file name.
	 *
	 * @return string The raw JSON.
	 */
	private function fixture(string $name): string {
		return (string) file_get_contents(filename: __DIR__.'/../../../fixtures/github-issues/'.$name);
	}//end fixture()

	/**
	 * An opened issue parses into tracker-neutral fields.
	 *
	 * @return void
	 */
	public function testParsesAnOpenedIssue(): void {
		$adapter = new GitHubIssueAdapter(client: $this->createMock(originalClassName: ClientInterface::class), tokenProvider: static fn (): string => 't');
		$event   = $adapter->parseEvent(
			headers: ['X-GitHub-Event' => 'issues', 'X-GitHub-Delivery' => 'd-1'],
			body: $this->fixture(name: 'issues.opened.json')
		);

		$this->assertNotNull(actual: $event);
		$this->assertSame(expected: 'd-1', actual: $event->deliveryId);
		$this->assertSame(expected: 'issue', actual: $event->kind);
		$this->assertSame(expected: 'opened', actual: $event->action);
		$this->assertSame(expected: 'octocat', actual: $event->sender);
		$this->assertSame(expected: 'example-org/example-repo', actual: $event->issue?->repository);
		$this->assertSame(expected: 42, actual: $event->issue?->number);
		$this->assertSame(expected: ['bug'], actual: $event->issue?->labels);
		$this->assertSame(expected: ['hubot'], actual: $event->issue?->assignees);
		$this->assertSame(expected: 'Example milestone', actual: $event->issue?->milestone);
		$this->assertSame(expected: 'open', actual: $event->issue?->state);
	}//end testParsesAnOpenedIssue()

	/**
	 * A closed issue carries its state reason.
	 *
	 * @return void
	 */
	public function testParsesAClosedIssueWithItsReason(): void {
		$adapter = new GitHubIssueAdapter(client: $this->createMock(originalClassName: ClientInterface::class), tokenProvider: static fn (): string => 't');
		$event   = $adapter->parseEvent(headers: ['x-github-event' => 'issues'], body: $this->fixture(name: 'issues.closed.json'));

		$this->assertSame(expected: 'closed', actual: $event?->issue?->state);
		$this->assertSame(expected: 'completed', actual: $event?->issue?->stateReason);
	}//end testParsesAClosedIssueWithItsReason()

	/**
	 * A comment event carries the comment text and link.
	 *
	 * @return void
	 */
	public function testParsesACommentEvent(): void {
		$adapter = new GitHubIssueAdapter(client: $this->createMock(originalClassName: ClientInterface::class), tokenProvider: static fn (): string => 't');
		$event   = $adapter->parseEvent(headers: ['X-GitHub-Event' => 'issue_comment'], body: $this->fixture(name: 'issue_comment.created.json'));

		$this->assertSame(expected: 'comment', actual: $event?->kind);
		$this->assertSame(expected: 'Example comment text.', actual: $event?->comment);
		$this->assertStringEndsWith(suffix: '#issuecomment-5001', string: (string) $event?->commentUrl);
	}//end testParsesACommentEvent()

	/**
	 * A label definition event has no issue; an unhandled event type is null.
	 *
	 * @return void
	 */
	public function testLabelEventsAndUnhandledEvents(): void {
		$adapter = new GitHubIssueAdapter(client: $this->createMock(originalClassName: ClientInterface::class), tokenProvider: static fn (): string => 't');
		$label   = $adapter->parseEvent(headers: ['X-GitHub-Event' => 'label'], body: $this->fixture(name: 'label.created.json'));

		$this->assertSame(expected: 'label', actual: $label?->kind);
		$this->assertNull(actual: $label?->issue);
		$this->assertNull(actual: $adapter->parseEvent(headers: ['X-GitHub-Event' => 'push'], body: '{}'));
	}//end testLabelEventsAndUnhandledEvents()

	/**
	 * A body that is not JSON is refused.
	 *
	 * @return void
	 */
	public function testRefusesABodyThatIsNotJson(): void {
		$adapter = new GitHubIssueAdapter(client: $this->createMock(originalClassName: ClientInterface::class), tokenProvider: static fn (): string => 't');

		$this->expectException(exception: InvalidArgumentException::class);
		$adapter->parseEvent(headers: ['X-GitHub-Event' => 'issues'], body: 'not json');
	}//end testRefusesABodyThatIsNotJson()

	/**
	 * Listing follows the Link header, skips pull requests and sends the installation token.
	 *
	 * @return void
	 */
	public function testListsChangedIssuesAcrossPages(): void {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$urls   = [];
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use (&$urls): Response {
				$urls[] = $url;
				$this->assertSame(expected: 'GET', actual: $method);
				$this->assertSame(expected: 'Bearer installation-token', actual: $options['headers']['Authorization']);
				if (count(value: $urls) === 1) {
					return new Response(
						status: 200,
						headers: ['Link' => '<https://api.github.com/repositories/1/issues?page=2>; rel="next"'],
						body: $this->fixture(name: 'list-page-1.json')
					);
				}

				return new Response(status: 200, body: $this->fixture(name: 'list-page-2.json'));
			}
		);

		$adapter = new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 'installation-token');
		$issues  = $adapter->listChangedSince(repository: 'example-org/example-repo', since: '2026-12-19T00:00:00Z');

		$this->assertSame(expected: [42, 44], actual: array_map(callback: static fn ($issue): int => $issue->number, array: $issues));
		$this->assertStringContainsString(needle: 'state=all', haystack: $urls[0]);
		$this->assertStringContainsString(needle: 'since=2026-12-19T00%3A00%3A00Z', haystack: $urls[0]);
		$this->assertSame(expected: 'https://api.github.com/repositories/1/issues?page=2', actual: $urls[1]);
	}//end testListsChangedIssuesAcrossPages()

	/**
	 * A next-page link to another host is not followed, so the token stays on GitHub.
	 *
	 * @return void
	 */
	public function testDoesNotFollowANextLinkOffTheApiOrigin(): void {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$client->expects($this->once())->method(constraint: 'request')->willReturn(
			new Response(
				status: 200,
				headers: ['Link' => '<https://attacker.example/steal?page=2>; rel="next"'],
				body: $this->fixture(name: 'list-page-2.json')
			)
		);

		$adapter = new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 't');
		$this->assertCount(expectedCount: 1, haystack: $adapter->listChangedSince(repository: 'example-org/example-repo', since: '2026-12-19T00:00:00Z'));
	}//end testDoesNotFollowANextLinkOffTheApiOrigin()

	/**
	 * The first backfill reads open issues only; a bad repository name is refused.
	 *
	 * @return void
	 */
	public function testBackfillReadsOpenIssuesAndRefusesABadName(): void {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$client->expects($this->once())->method(constraint: 'request')
			->with('GET', $this->stringContains(string: 'state=open'))
			->willReturn(new Response(status: 200, body: '[]'));

		$adapter = new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 't');
		$this->assertSame(expected: [], actual: $adapter->listChangedSince(repository: 'example-org/example-repo', since: null));

		foreach (['../etc', 'example-org/..', 'no-slash', 'a/b/c'] as $bad) {
			try {
				$adapter->get(repository: $bad, number: 1);
				$this->fail(message: $bad.' was accepted');
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(count: 1);
			}
		}
	}//end testBackfillReadsOpenIssuesAndRefusesABadName()
	/**
	 * Write verbs: an edit sends only the editable fields; a comment posts its body; a bad
	 * reference is refused before any call.
	 *
	 * @return void
	 */
	public function testWriteVerbsSendOnlyTheirFields(): void {
		$client = $this->createMock(originalClassName: ClientInterface::class);
		$calls  = [];
		$client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use (&$calls): Response {
				$calls[] = [$method, $url, $options['json']];
				return new Response(status: 200, body: '{}');
			}
		);
		$adapter = new GitHubIssueAdapter(client: $client, tokenProvider: static fn (): string => 'installation-token');

		$adapter->update(reference: 'example-org/example-repo#42', fields: ['state' => 'closed', 'state_reason' => 'completed', 'milestone' => 3]);
		$adapter->update(reference: 'example-org/example-repo#42', fields: ['milestone' => 3]);
		$adapter->addComment(reference: 'example-org/example-repo#42', text: 'Done');

		$this->assertSame(
			expected: [
				['PATCH', 'https://api.github.com/repos/example-org/example-repo/issues/42', ['state' => 'closed', 'state_reason' => 'completed']],
				['POST', 'https://api.github.com/repos/example-org/example-repo/issues/42/comments', ['body' => 'Done']],
			],
			actual: $calls
		);

		$this->expectException(exception: \InvalidArgumentException::class);
		$adapter->addComment(reference: 'example-org/example-repo', text: 'x');
	}//end testWriteVerbsSendOnlyTheirFields()
}//end class

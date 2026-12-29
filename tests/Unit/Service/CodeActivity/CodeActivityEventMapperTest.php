<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CodeActivity;

use OCA\Integriq\Service\CodeActivity\CodeActivityEventMapper;
use PHPUnit\Framework\TestCase;

/**
 * Push and pull request deliveries become events for mapped authors only.
 */
final class CodeActivityEventMapperTest extends TestCase {

	/**
	 * The subject, with alice mapped by login and by e-mail.
	 *
	 * @return CodeActivityEventMapper
	 */
	private function mapper(): CodeActivityEventMapper {
		$map = ['alice-gh' => 'alice', 'alice@example.org' => 'alice', 'bob-gh' => 'bob'];

		return new CodeActivityEventMapper(static fn (string $login): ?string => ($map[strtolower($login)] ?? null));
	}//end mapper()

	/**
	 * A commit by a mapped author becomes one commit event with its facts.
	 *
	 * @return void
	 */
	public function testACommitBecomesAnEventForItsAuthor(): void {
		$events = $this->mapper()->events(
			'push',
			[
				'repository' => ['full_name' => 'ConductionNL/integriq'],
				'commits'    => [
					[
						'message'   => "fix: parse refs\n\nCloses #42",
						'timestamp' => '2026-12-29T10:00:00+01:00',
						'url'       => 'https://github.com/ConductionNL/integriq/commit/abc',
						'author'    => ['username' => 'Alice-GH', 'email' => 'x@y'],
					],
				],
			]
		);

		$this->assertSame(
			[
				[
					'userId'     => 'alice',
					'kind'       => CodeActivityEventMapper::KIND_COMMIT,
					'occurredAt' => '2026-12-29T10:00:00+01:00',
					'repository' => 'ConductionNL/integriq',
					'title'      => 'fix: parse refs',
					'url'        => 'https://github.com/ConductionNL/integriq/commit/abc',
					'issueKeys'  => ['github:conductionnl/integriq#42'],
				],
			],
			$events
		);
	}//end testACommitBecomesAnEventForItsAuthor()

	/**
	 * An unmapped author is recorded for nobody; an e-mail mapping still counts;
	 * a commit already seen on another branch is skipped.
	 *
	 * @return void
	 */
	public function testUnmappedAuthorsAndRepeatedCommitsYieldNothing(): void {
		$events = $this->mapper()->events(
			'push',
			[
				'repository' => ['full_name' => 'o/r'],
				'commits'    => [
					['message' => 'a', 'author' => ['username' => 'mallory']],
					['message' => 'b', 'author' => ['username' => '', 'email' => 'alice@example.org']],
					['message' => 'c', 'distinct' => false, 'author' => ['username' => 'alice-gh']],
				],
			]
		);

		$this->assertSame(['alice'], array_column($events, 'userId'));
		$this->assertSame(['b'], array_column($events, 'title'));
	}//end testUnmappedAuthorsAndRepeatedCommitsYieldNothing()

	/**
	 * Each pull request action maps to its kind, for the sender.
	 *
	 * @return void
	 */
	public function testPullRequestActionsMapToTheirKinds(): void {
		$pr = ['title' => 'Refs o/r#3', 'body' => 'Closes #9', 'html_url' => 'u', 'updated_at' => 't1', 'merged_at' => 't2', 'merged' => true];
		$kind = function (string $action, array $override = []) use ($pr): array {
			return $this->mapper()->events(
				'pull_request',
				['action' => $action, 'repository' => ['full_name' => 'o/r'], 'sender' => ['login' => 'bob-gh'], 'pull_request' => ($override + $pr)]
			);
		};

		$this->assertSame(CodeActivityEventMapper::KIND_PR_OPENED, $kind('opened')[0]['kind']);
		$this->assertSame(CodeActivityEventMapper::KIND_PR_UPDATED, $kind('synchronize')[0]['kind']);
		$merged = $kind('closed')[0];
		$this->assertSame(CodeActivityEventMapper::KIND_PR_MERGED, $merged['kind']);
		$this->assertSame('t2', $merged['occurredAt']);
		$this->assertSame('bob', $merged['userId']);
		$this->assertSame(['github:o/r#3', 'github:o/r#9'], $merged['issueKeys']);
		$this->assertSame([], $kind('closed', ['merged' => false]), 'A PR closed without merging is no work to record.');
		$this->assertSame([], $kind('labeled'));
	}//end testPullRequestActionsMapToTheirKinds()

	/**
	 * A submitted review is recorded for the reviewer, not the PR author.
	 *
	 * @return void
	 */
	public function testASubmittedReviewIsRecordedForTheReviewer(): void {
		$payload = [
			'action'       => 'submitted',
			'repository'   => ['full_name' => 'o/r'],
			'review'       => ['user' => ['login' => 'alice-gh'], 'submitted_at' => 't3'],
			'pull_request' => ['title' => 'x', 'html_url' => 'u', 'user' => ['login' => 'bob-gh']],
		];

		$events = $this->mapper()->events('pull_request_review', $payload);

		$this->assertSame('alice', $events[0]['userId']);
		$this->assertSame(CodeActivityEventMapper::KIND_PR_REVIEWED, $events[0]['kind']);
		$this->assertSame('t3', $events[0]['occurredAt']);
		$this->assertSame([], $this->mapper()->events('pull_request_review', ['action' => 'edited'] + $payload));
		$this->assertSame([], $this->mapper()->events('issues', $payload), 'Other events are the issue sync\'s, not activity.');
	}//end testASubmittedReviewIsRecordedForTheReviewer()
}//end class

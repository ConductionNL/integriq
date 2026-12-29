<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CodeActivity;

use OCA\Integriq\Service\CodeActivity\CodeActivityCaseLinker;
use OCA\Integriq\Service\CodeActivity\CodeActivityRecorder;
use OCA\Integriq\Service\CodeActivity\CodeActivityStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * A delivery of a synced repository is stored for its mapped people only.
 */
final class CodeActivityRecorderTest extends TestCase {

	/**
	 * Saved objects, by the store's mock.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * The subject over a mocked object service and a case store that knows #42.
	 *
	 * @return CodeActivityRecorder
	 */
	private function recorder(): CodeActivityRecorder {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object) {
				$this->saved[] = $object;

				return $this->createMock(ObjectEntity::class);
			}
		);
		$cases = $this->createMock(IssueCaseStore::class);
		$cases->method('findByReference')->willReturnCallback(
			static fn (IssueSyncConfig $config, string $reference): ?array => ($reference === 'github:o/r#42') ? ['id' => 'case-42'] : null
		);

		return new CodeActivityRecorder(new CodeActivityCaseLinker($cases), new CodeActivityStore($objects));
	}//end recorder()

	/**
	 * The sync's configuration: o/r in scope, alice mapped.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(): IssueSyncConfig {
		return IssueSyncConfig::fromArray(['adapter' => 'github', 'repositories' => ['o/r'], 'userMap' => ['alice-gh' => 'alice']]);
	}//end config()

	/**
	 * A push in scope is stored for the mapped author, linked to the case.
	 *
	 * @return void
	 */
	public function testAPushInScopeIsStoredLinkedToItsCase(): void {
		$body = json_encode(
			[
				'repository' => ['full_name' => 'O/R'],
				'commits'    => [
					['message' => 'fix: x (#42)', 'timestamp' => 't', 'url' => 'u1', 'author' => ['username' => 'alice-gh']],
					['message' => 'chore: y', 'timestamp' => 't', 'url' => 'u2', 'author' => ['username' => 'mallory']],
				],
			]
		);

		$count = $this->recorder()->record($this->config(), ['x-github-event' => 'push'], (string) $body);

		$this->assertSame(1, $count);
		$this->assertSame('alice', $this->saved[0]['userId']);
		$this->assertSame('case-42', $this->saved[0]['caseUuid']);
	}//end testAPushInScopeIsStoredLinkedToItsCase()

	/**
	 * Out of scope, another event type or a broken body stores nothing.
	 *
	 * @return void
	 */
	public function testNothingIsStoredOutsideTheSync(): void {
		$push = json_encode(['repository' => ['full_name' => 'other/repo'], 'commits' => [['message' => 'x', 'author' => ['username' => 'alice-gh']]]]);

		$this->assertSame(0, $this->recorder()->record($this->config(), ['x-github-event' => 'push'], (string) $push));
		$this->assertSame(0, $this->recorder()->record($this->config(), ['x-github-event' => 'issues'], '{}'));
		$this->assertSame(0, $this->recorder()->record($this->config(), ['x-github-event' => 'push'], 'not json'));
		$this->assertSame([], $this->saved);
		$this->assertTrue(CodeActivityRecorder::handles(['x-github-event' => 'pull_request_review']));
		$this->assertFalse(CodeActivityRecorder::handles([]));
	}//end testNothingIsStoredOutsideTheSync()
}//end class

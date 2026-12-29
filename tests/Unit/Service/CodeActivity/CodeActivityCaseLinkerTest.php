<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\CodeActivity;

use OCA\Integriq\Service\CodeActivity\CodeActivityCaseLinker;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseStore;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use PHPUnit\Framework\TestCase;

/**
 * Events find their case through the issue's external key.
 */
final class CodeActivityCaseLinkerTest extends TestCase {

	/**
	 * The first named issue with a case wins; an event naming no synced issue
	 * has no case; each key is looked up once.
	 *
	 * @return void
	 */
	public function testEventsAreLinkedThroughTheFirstSyncedIssue(): void {
		$store = $this->createMock(IssueCaseStore::class);
		$asked = [];
		$store->method('findByReference')->willReturnCallback(
			static function (IssueSyncConfig $config, string $reference) use (&$asked): ?array {
				$asked[] = $reference;

				return ($reference === 'github:o/r#42') ? ['id' => 'case-42'] : null;
			}
		);

		$linked = (new CodeActivityCaseLinker($store))->link(
			IssueSyncConfig::fromArray(['adapter' => 'github', 'repositories' => ['o/r']]),
			[
				['title' => 'a', 'issueKeys' => ['github:o/r#7', 'github:o/r#42']],
				['title' => 'b', 'issueKeys' => ['github:o/r#42']],
				['title' => 'c', 'issueKeys' => []],
				['title' => 'd', 'issueKeys' => ['github:o/r#7']],
			]
		);

		$this->assertSame(['case-42', 'case-42', null, null], array_column($linked, 'caseUuid'));
		$this->assertSame(['github:o/r#7', 'github:o/r#42'], $asked, 'Each key is asked once per delivery.');
	}//end testEventsAreLinkedThroughTheFirstSyncedIssue()

	/**
	 * A case row without an id links nothing.
	 *
	 * @return void
	 */
	public function testACaseWithoutAnIdLinksNothing(): void {
		$store = $this->createMock(IssueCaseStore::class);
		$store->method('findByReference')->willReturn(['id' => ' ']);

		$linked = (new CodeActivityCaseLinker($store))->link(
			IssueSyncConfig::fromArray(['adapter' => 'github']),
			[['issueKeys' => ['github:o/r#1']]]
		);

		$this->assertNull($linked[0]['caseUuid']);
	}//end testACaseWithoutAnIdLinksNothing()
}//end class

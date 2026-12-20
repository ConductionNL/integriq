<?php

/**
 * Tests for PublishedLinks: which case a publish reference made, and which issue a case became.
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

use OCA\Integriq\Service\IssueTrackerSync\PublishedLinks;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * Against an in-memory app config.
 *
 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class PublishedLinksTest extends TestCase {
	/**
	 * The stored values, by key.
	 *
	 * @var array<string, string>
	 */
	private array $stored = [];

	/**
	 * Links over an app config that keeps values in $this->stored.
	 *
	 * @return PublishedLinks
	 */
	private function links(): PublishedLinks {
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$app.'/'.$key] = $value;
				return true;
			}
		);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default=''): string => ($this->stored[$app.'/'.$key] ?? $default)
		);

		return new PublishedLinks(appConfig: $config);
	}//end links()

	/**
	 * A recorded reference reads back its case; an unknown one reads null.
	 *
	 * @return void
	 */
	public function testRecordsTheCaseOfAReference(): void {
		$links = $this->links();
		$links->record(caseId: 'case-a', issue: ['reference' => 'pub-1']);

		self::assertSame('case-a', $links->caseOf(reference: 'pub-1'));
		self::assertNull($links->caseOf(reference: 'pub-2'));
		self::assertNull($links->issueOf(caseId: 'case-a'));
		self::assertCount(1, $this->stored);
	}//end testRecordsTheCaseOfAReference()

	/**
	 * With an issue, the case reads back the issue with the reference, typed.
	 *
	 * @return void
	 */
	public function testRecordsTheIssueOfACase(): void {
		$links = $this->links();
		$links->record(
			caseId: 'case-a',
			issue: ['reference' => 'pub-1', 'repository' => 'acme/tracker', 'number' => '42', 'url' => 'https://example.com/acme/tracker/issues/42']
		);

		self::assertSame(
			[
				'reference'  => 'pub-1',
				'repository' => 'acme/tracker',
				'number'     => 42,
				'url'        => 'https://example.com/acme/tracker/issues/42',
			],
			$links->issueOf(caseId: 'case-a')
		);
	}//end testRecordsTheIssueOfACase()

	/**
	 * Missing optional parts read empty; an issue without a number is not stored, and a non-numeric one reads null.
	 *
	 * @return void
	 */
	public function testIssueOfRefusesAnIncompleteRecord(): void {
		$links = $this->links();
		$links->record(caseId: 'case-a', issue: ['reference' => 'pub-1', 'number' => 7]);
		self::assertSame(['reference' => 'pub-1', 'repository' => '', 'number' => 7, 'url' => ''], $links->issueOf(caseId: 'case-a'));

		$links->record(caseId: 'case-b', issue: ['reference' => 'pub-2', 'repository' => 'acme/tracker']);
		self::assertNull($links->issueOf(caseId: 'case-b'));
		self::assertSame('case-b', $links->caseOf(reference: 'pub-2'));

		$links->record(caseId: 'case-c', issue: ['reference' => 'pub-3', 'number' => 'not a number']);
		self::assertNull($links->issueOf(caseId: 'case-c'));
	}//end testIssueOfRefusesAnIncompleteRecord()

	/**
	 * Unreadable stored text reads null.
	 *
	 * @return void
	 */
	public function testIssueOfReadsNullForGarbage(): void {
		$links = $this->links();
		$links->record(caseId: 'case-a', issue: ['reference' => 'pub-1', 'number' => 1]);
		foreach (array_keys($this->stored) as $key) {
			$this->stored[$key] = '{not json';
		}

		self::assertNull($links->issueOf(caseId: 'case-a'));
	}//end testIssueOfReadsNullForGarbage()
}//end class

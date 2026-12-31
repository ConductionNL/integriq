<?php

/**
 * Which case changes write back to the issue, and which case belongs to which issue.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\CaseChangeDetector;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class CaseChangeDetectorTest extends TestCase {

	/**
	 * A configuration for the github adapter with one repository in scope.
	 *
	 * @return IssueSyncConfig
	 */
	private static function config(): IssueSyncConfig {
		return new IssueSyncConfig(values: ['adapter' => 'github', 'repositories' => ['acme/widgets']]);
	}//end config()

	/**
	 * A case of a synced issue.
	 *
	 * @param array<string, mixed> $overrides Fields that differ from the base case.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(array $overrides=[]): array {
		return ($overrides + [
			'title' => 'T',
			'description' => 'B',
			'status' => 'open',
			'externalReference' => 'github:acme/widgets#12',
			'properties' => [['name' => 'labels', 'value' => '["bug"]']],
		]);
	}//end stored()

	/**
	 * A changed title is the one change written back, with the issue it belongs to.
	 *
	 * @return void
	 */
	public function testAChangedTitleIsWrittenBackToItsIssue(): void {
		$change = (new CaseChangeDetector())->detect(
			config: self::config(),
			versions: ['before' => self::stored(), 'after' => self::stored(overrides: ['title' => 'New'])]
		);

		$this->assertSame(
			expected: ['repository' => 'acme/widgets', 'number' => 12, 'changed' => ['title' => 'New']],
			actual: $change
		);
	}//end testAChangedTitleIsWrittenBackToItsIssue()

	/**
	 * Description, status and the labels property each write back, and only what changed.
	 *
	 * @return void
	 */
	public function testEveryWritebackFieldIsReportedAndNothingElse(): void {
		$after = self::stored(
			overrides: [
				'description' => 'B2',
				'status' => 'closed',
				'caseType' => 'other',
				'properties' => [['name' => 'priority', 'value' => 'high'], ['name' => 'labels', 'value' => '["bug","ui"]']],
			]
		);

		$change = (new CaseChangeDetector())->detect(config: self::config(), versions: ['before' => self::stored(), 'after' => $after]);

		$this->assertSame(
			expected: ['description' => 'B2', 'status' => 'closed', 'labels' => '["bug","ui"]'],
			actual: $change['changed']
		);
	}//end testEveryWritebackFieldIsReportedAndNothingElse()

	/**
	 * A change to a field that does not write back is no change.
	 *
	 * @return void
	 */
	public function testAFieldThatDoesNotWriteBackIsNoChange(): void {
		$after = self::stored(
			overrides: ['caseType' => 'other', 'properties' => [['name' => 'labels', 'value' => '["bug"]'], ['name' => 'priority', 'value' => 'high']]]
		);

		$this->assertNull(actual: (new CaseChangeDetector())->detect(config: self::config(), versions: ['before' => self::stored(), 'after' => $after]));
	}//end testAFieldThatDoesNotWriteBackIsNoChange()

	/**
	 * An update that changes nothing writes nothing.
	 *
	 * @return void
	 */
	public function testAnUnchangedCaseWritesNothing(): void {
		$versions = ['before' => self::stored(), 'after' => self::stored()];

		$this->assertNull(actual: (new CaseChangeDetector())->detect(config: self::config(), versions: $versions));
	}//end testAnUnchangedCaseWritesNothing()

	/**
	 * A case outside the configuration writes nothing, though its title changed.
	 *
	 * @param array<string, mixed> $overrides The case fields that put the case out of scope.
	 *
	 * @return void
	 */
	#[DataProvider('outOfScopeProvider')]
	public function testACaseOutOfScopeWritesNothing(array $overrides): void {
		$this->assertNull(actual: 
			(new CaseChangeDetector())->detect(
				config: self::config(),
				versions: ['before' => self::stored(overrides: $overrides), 'after' => self::stored(overrides: $overrides + ['title' => 'New'])]
			)
		);
	}//end testACaseOutOfScopeWritesNothing()

	/**
	 * References that are not a synced issue in scope.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function outOfScopeProvider(): array {
		return [
			'no reference' => [['externalReference' => null]],
			'other adapter' => [['externalReference' => 'gitlab:acme/widgets#12']],
			'repository not in scope' => [['externalReference' => 'github:acme/other#12']],
			'malformed reference' => [['externalReference' => 'github:acme/widgets']],
			'number zero' => [['externalReference' => 'github:acme/widgets#0']],
			'not a string' => [['externalReference' => 12]],
		];
	}//end outOfScopeProvider()

	/**
	 * The issue of a reference is found, and the repository match ignores case.
	 *
	 * @return void
	 */
	public function testIssueForParsesTheReferenceAndMatchesTheRepositoryIgnoringCase(): void {
		$detector = new CaseChangeDetector();

		$this->assertSame(
			expected: ['repository' => 'acme/widgets', 'number' => 7],
			actual: $detector->issueFor(config: self::config(), reference: 'github:acme/widgets#7')
		);
		$this->assertSame(
			expected: ['repository' => 'ACME/Widgets', 'number' => 7],
			actual: $detector->issueFor(config: self::config(), reference: 'github:ACME/Widgets#7')
		);
		$this->assertNull(actual: $detector->issueFor(config: self::config(), reference: null));
	}//end testIssueForParsesTheReferenceAndMatchesTheRepositoryIgnoringCase()

	/**
	 * Values that are not scalar count as empty, so an array title never writes back.
	 *
	 * @return void
	 */
	public function testANonScalarValueReadsAsEmpty(): void {
		$change = (new CaseChangeDetector())->detect(
			config: self::config(),
			versions: ['before' => self::stored(overrides: ['title' => '']), 'after' => self::stored(overrides: ['title' => ['x']])]
		);

		$this->assertNull(actual: $change);
	}//end testANonScalarValueReadsAsEmpty()
}//end class

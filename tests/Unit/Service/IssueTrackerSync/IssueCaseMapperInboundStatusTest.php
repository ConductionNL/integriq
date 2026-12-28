<?php

/**
 * Tests for the case status the inbound mapper writes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\CaseContext;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseMapper;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\TrackerIssue;
use PHPUnit\Framework\TestCase;

/**
 * An imported issue lands in its mapped status; an unchanged issue keeps the case's own status.
 *
 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
 */
class IssueCaseMapperInboundStatusTest extends TestCase {

	/**
	 * The configuration: closed onto Gesloten, open onto Nieuw, the label in-review onto In review.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(): IssueSyncConfig {
		return IssueSyncConfig::fromArray(
			data: [
				'repositories'     => ['example-org/example-repo'],
				'inboundStatusMap' => [
					'issue-uuid' => ['state:open' => 'Nieuw', 'state:closed' => 'Gesloten', 'label:in-review' => 'In review'],
				],
			]
		);
	}//end config()

	/**
	 * An issue in a state, with labels.
	 *
	 * @param string             $state  open or closed.
	 * @param array<int, string> $labels The labels.
	 *
	 * @return TrackerIssue
	 */
	private function issue(string $state, array $labels=[]): TrackerIssue {
		return new TrackerIssue(
			values: [
				'repository' => 'example-org/example-repo',
				'number'     => 42,
				'url'        => 'https://example.org/issues/42',
				'title'      => 'Fix the upload',
				'body'       => 'Uploads fail.',
				'state'      => $state,
				'labels'     => $labels,
				'updatedAt'  => '2026-12-27T10:00:00Z',
			]
		);
	}//end issue()

	/**
	 * The fields the mapper writes for an issue against stored properties.
	 *
	 * @param TrackerIssue         $issue   The issue.
	 * @param array<int, mixed>    $current The stored properties ([] for a new case).
	 * @param string               $type    The case type uuid.
	 *
	 * @return array<string, mixed>
	 */
	private function fields(TrackerIssue $issue, array $current=[], string $type='issue-uuid'): array {
		$context = new CaseContext(config: $this->config(), caseType: $type, current: $current);
		return (new IssueCaseMapper())->caseFor(issue: $issue, context: $context)['fields'];
	}//end fields()

	/**
	 * A new case lands in the status its state or label maps onto.
	 *
	 * @return void
	 */
	public function testANewCaseLandsInItsMappedStatus(): void {
		$this->assertSame('Gesloten', $this->fields(issue: $this->issue(state: 'closed'))['status']);
		$this->assertSame('Nieuw', $this->fields(issue: $this->issue(state: 'open'))['status']);
		$this->assertSame('In review', $this->fields(issue: $this->issue(state: 'open', labels: ['In-Review']))['status']);
	}//end testANewCaseLandsInItsMappedStatus()

	/**
	 * A second run with an unchanged issue writes no status, so the case keeps its own.
	 *
	 * @return void
	 */
	public function testAnUnchangedIssueKeepsTheCasesStatus(): void {
		$stored = $this->fields(issue: $this->issue(state: 'open'))['properties'];
		$this->assertArrayNotHasKey('status', $this->fields(issue: $this->issue(state: 'open'), current: $stored));
	}//end testAnUnchangedIssueKeepsTheCasesStatus()

	/**
	 * A closed issue, or a newly mapped label, moves the stored case.
	 *
	 * @return void
	 */
	public function testAChangedStateOrLabelMovesTheCase(): void {
		$stored = $this->fields(issue: $this->issue(state: 'open'))['properties'];
		$this->assertSame('Gesloten', $this->fields(issue: $this->issue(state: 'closed'), current: $stored)['status']);
		$this->assertSame('In review', $this->fields(issue: $this->issue(state: 'open', labels: ['in-review']), current: $stored)['status']);
	}//end testAChangedStateOrLabelMovesTheCase()

	/**
	 * A case type the map does not name gets no status.
	 *
	 * @return void
	 */
	public function testAnUnmappedCaseTypeGetsNoStatus(): void {
		$this->assertArrayNotHasKey('status', $this->fields(issue: $this->issue(state: 'closed'), type: 'epic-uuid'));
	}//end testAnUnmappedCaseTypeGetsNoStatus()
}//end class

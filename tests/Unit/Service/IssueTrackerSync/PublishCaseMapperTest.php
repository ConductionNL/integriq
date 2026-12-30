<?php

/**
 * Tests for reading an Issue case into a publish candidate and writing the outcome back.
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

use OCA\Integriq\Service\IssueTrackerSync\CasePublisher;
use OCA\Integriq\Service\IssueTrackerSync\PublishCaseMapper;
use PHPUnit\Framework\TestCase;

/**
 * The conduction-issues publish fields (dossiq change issue-case-publish-fields).
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class PublishCaseMapperTest extends TestCase {
	/**
	 * A stored case with the given entries.
	 *
	 * @param array<string, mixed> $values Entry values by name.
	 * @param array<string, mixed> $extra  Extra case fields.
	 *
	 * @return array<string, mixed>
	 */
	private static function storedCase(array $values, array $extra=[]): array {
		$properties = [['name' => 'prioriteit', 'value' => 'hoog', 'propertyDefinition' => 'p-1']];
		foreach ($values as $name => $value) {
			$properties[] = ['name' => $name, 'value' => $value];
		}

		return $extra + ['id' => 'c-1', 'title' => 'Export fails', 'description' => 'Body', 'properties' => $properties];
	}//end storedCase()

	/**
	 * A ready case reads as a ready candidate with its target, key and labels.
	 *
	 * @return void
	 */
	public function testAReadyCaseReadsAsACandidate(): void {
		$values    = ['publishTarget' => 'example-org/example-repo', 'publicatieStatus' => 'klaar', 'externeSleutel' => 'EX-1', 'labels' => '["bug"]'];
		$candidate = (new PublishCaseMapper())->candidateOf(case: self::storedCase(values: $values));

		$this->assertSame(expected: ['c-1', 'EX-1', 'Export fails', 'Body'], actual: [$candidate->caseId, $candidate->externalKey, $candidate->title, $candidate->body]);
		$this->assertSame(expected: ['bug'], actual: $candidate->labels);
		$this->assertSame(expected: null, actual: $candidate->skipReason());
		$this->assertNull(actual: $candidate->approved);
		$this->assertNull(actual: $candidate->reference);
	}//end testAReadyCaseReadsAsACandidate()

	/**
	 * An approved proposal is read only with the approval and a title and body.
	 *
	 * @return void
	 */
	public function testAnApprovedProposal(): void {
		$proposal = ['title' => 'Export fails', 'body' => 'Contact: [REDACTED:email]'];
		$mapper   = new PublishCaseMapper();

		$approved = $mapper->candidateOf(case: self::storedCase(values: ['publicatieVoorstel' => json_encode($proposal), 'publicatieGoedgekeurd' => true]));
		$this->assertSame(expected: $proposal, actual: $approved->approved);

		$notYet = $mapper->candidateOf(case: self::storedCase(values: ['publicatieVoorstel' => $proposal, 'publicatieGoedgekeurd' => false]));
		$this->assertNull(actual: $notYet->approved);

		$broken = $mapper->candidateOf(case: self::storedCase(values: ['publicatieVoorstel' => ['title' => 'x'], 'publicatieGoedgekeurd' => true]));
		$this->assertNull(actual: $broken->approved);
	}//end testAnApprovedProposal()

	/**
	 * A linked or unready case is skipped by the publisher's rules.
	 *
	 * @return void
	 */
	public function testLinkedAndUnreadyCases(): void {
		$mapper = new PublishCaseMapper();
		$linked = $mapper->candidateOf(case: self::storedCase(values: ['publishTarget' => 'a/b', 'publicatieStatus' => 'klaar'], extra: ['externalReference' => 'github:a/b#1']));
		$this->assertSame(expected: 'already linked', actual: $linked->skipReason());

		$unready = $mapper->candidateOf(case: self::storedCase(values: ['publishTarget' => 'a/b', 'publicatieStatus' => 'review-nodig']));
		$this->assertSame(expected: 'not ready to publish', actual: $unready->skipReason());
	}//end testLinkedAndUnreadyCases()

	/**
	 * A case another tracker's sync wrote is never published, even ready and approved;
	 * a case made in the case system still is.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#requirement-a-case-synced-from-another-tracker-is-never-published-req-its-040
	 */
	public function testACaseFromAnotherTrackerIsNeverPublished(): void {
		$mapper = new PublishCaseMapper();
		$values = [
			'publishTarget'         => 'a/b',
			'publicatieStatus'      => 'klaar',
			'publicatieGoedgekeurd' => true,
			'publicatieVoorstel'    => '{"title":"T","body":"B"}',
		];

		$origin = ['originSystem' => 'jira-cloud', 'originIdentifier' => 'EX-2'];
		$synced = $mapper->candidateOf(case: self::storedCase(values: $values, extra: $origin));
		$this->assertSame(expected: 'jira-cloud', actual: $synced->origin());
		$this->assertSame(expected: 'synced from another tracker', actual: $synced->skipReason());

		$own = $mapper->candidateOf(case: self::storedCase(values: $values, extra: ['originSystem' => '  ']));
		$this->assertNull(actual: $own->origin());
		$this->assertNull(actual: $own->skipReason());
	}//end testACaseFromAnotherTrackerIsNeverPublished()

	/**
	 * A published outcome links the case and keeps its own entries.
	 *
	 * @return void
	 */
	public function testAPublishedOutcomeLinksTheCase(): void {
		$case    = self::storedCase(values: ['publicatieStatus' => 'klaar']);
		$outcome = ['caseId' => 'c-1', 'outcome' => CasePublisher::PUBLISHED, 'repository' => 'example-org/example-repo', 'number' => 7, 'url' => 'https://github.com/example-org/example-repo/issues/7', 'reference' => 'github:example-org/example-repo#7'];
		$fields  = (new PublishCaseMapper(definitions: ['trackerStatus' => 'd-9']))->fieldsFor(case: $case, outcome: $outcome);

		$this->assertSame(expected: 'github:example-org/example-repo#7', actual: $fields['externalReference']);
		$byName = array_column($fields['properties'], null, 'name');
		$this->assertSame(expected: ['name' => 'prioriteit', 'value' => 'hoog', 'propertyDefinition' => 'p-1'], actual: $byName['prioriteit']);
		$this->assertSame(expected: 'gepubliceerd', actual: $byName['publicatieStatus']['value']);
		$this->assertSame(expected: ['propertyDefinition' => 'd-9', 'name' => 'trackerStatus', 'value' => 'open'], actual: $byName['trackerStatus']);
		$this->assertArrayNotHasKey('issueNummer', $byName);
		$this->assertCount(expectedCount: 3, haystack: $fields['properties']);
		$this->assertSame(expected: ['publicatie:gepubliceerd'], actual: $fields['tags']);
	}//end testAPublishedOutcomeLinksTheCase()

	/**
	 * The publication tag mirrors the status: an earlier one is replaced, other tags stay.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-the-publication-status-is-a-filterable-tag
	 */
	public function testThePublicationTagMirrorsTheStatus(): void {
		$tags    = ['spoed', 'publicatie:klaar', 'wijk-noord'];
		$case    = self::storedCase(values: ['publicatieStatus' => 'klaar'], extra: ['tags' => $tags]);
		$outcome = ['outcome' => CasePublisher::NEEDS_REVIEW, 'proposal' => ['title' => 't', 'body' => 'b'], 'findings' => []];
		$fields  = (new PublishCaseMapper())->fieldsFor(case: $case, outcome: $outcome);

		$this->assertSame(expected: ['spoed', 'wijk-noord', 'publicatie:review-nodig'], actual: $fields['tags']);
		$this->assertSame(expected: ['publicatie:klaar'], actual: PublishCaseMapper::tagged(tags: null, status: 'klaar'));
		$mixed = PublishCaseMapper::tagged(tags: ['a', 7, 'publicatie:x'], status: 'gepubliceerd');
		$this->assertSame(expected: ['a', 'publicatie:gepubliceerd'], actual: $mixed);
	}//end testThePublicationTagMirrorsTheStatus()

	/**
	 * A review outcome stores the proposal and resets the approval; skipped and planned write nothing.
	 *
	 * @return void
	 */
	public function testAReviewOutcomeStoresTheProposal(): void {
		$mapper   = new PublishCaseMapper();
		$proposal = ['title' => 't', 'body' => '[REDACTED:bsn]'];
		$fields   = $mapper->fieldsFor(case: self::storedCase(values: []), outcome: ['outcome' => CasePublisher::NEEDS_REVIEW, 'proposal' => $proposal, 'findings' => []]);
		$byName   = array_column($fields['properties'], 'value', 'name');

		$this->assertSame(expected: ['review-nodig', $proposal, false], actual: [$byName['publicatieStatus'], $byName['publicatieVoorstel'], $byName['publicatieGoedgekeurd']]);
		$this->assertArrayNotHasKey(key: 'externalReference', array: $fields);
		$this->assertSame(expected: [], actual: $mapper->fieldsFor(case: [], outcome: ['outcome' => CasePublisher::SKIPPED]));
		$this->assertSame(expected: [], actual: $mapper->fieldsFor(case: [], outcome: ['outcome' => CasePublisher::PLANNED]));
	}//end testAReviewOutcomeStoresTheProposal()
}//end class

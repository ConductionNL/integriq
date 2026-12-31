<?php

/**
 * The synced fields of an issue-case pair, read from and written back to either side.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\IssueCaseFields;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
 */
final class IssueCaseFieldsTest extends TestCase {

	/**
	 * A stored case with a title, a description and two labels.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		return [
			'title' => 'T',
			'description' => 'B',
			'caseType' => 'conduction-issue',
			'externalReference' => 'github:o/r#1',
			'properties' => [['name' => 'prioriteit', 'value' => 'hoog'], ['name' => 'labels', 'value' => '["bug",3,null]']],
		];
	}//end stored()

	/**
	 * A case reads in the issue's names, with only scalar labels as strings.
	 *
	 * @return void
	 */
	public function testACaseReadsInTheIssuesNames(): void {
		$fields = new IssueCaseFields();

		$this->assertSame(expected: ['title' => 'T', 'body' => 'B', 'labels' => ['bug', '3']], actual: $fields->ofCase(stored: self::stored()));
		$this->assertSame(expected: ['title' => '', 'body' => '', 'labels' => []], actual: $fields->ofCase(stored: []));
	}//end testACaseReadsInTheIssuesNames()

	/**
	 * Keeping a case value writes it under the case's own name, and labels into their property.
	 *
	 * @return void
	 */
	public function testKeepingWritesTheCaseName(): void {
		$fields = new IssueCaseFields();
		$mapped = ['title' => 'issue', 'description' => 'issue body', 'properties' => [['name' => 'labels', 'value' => '[]']]];

		$kept = $fields->keep(fields: $mapped, kept: ['field' => 'body', 'value' => 'case body']);
		$kept = $fields->keep(fields: $kept, kept: ['field' => 'labels', 'value' => ['a']]);

		$this->assertSame(expected: 'case body', actual: $kept['description']);
		$this->assertSame(expected: [['name' => 'labels', 'value' => '["a"]']], actual: $kept['properties']);
		$added = $fields->keep(fields: ['title' => 'x'], kept: ['field' => 'labels', 'value' => []]);
		$this->assertSame(expected: [['name' => 'labels', 'value' => '[]']], actual: $added['properties'], message: 'a missing property is added');
	}//end testKeepingWritesTheCaseName()

	/**
	 * Unchanged only when the core fields and every tracker property match.
	 *
	 * @return void
	 */
	public function testUnchangedComparesCoreFieldsAndTrackerProperties(): void {
		$fields = new IssueCaseFields();
		$stored = self::stored();
		$same   = $stored;
		$same['properties'] = [['name' => 'labels', 'value' => '["bug",3,null]']];

		$this->assertTrue(condition: $fields->unchanged(stored: $stored, fields: $same), message: 'own properties do not count');
		$this->assertFalse(condition: $fields->unchanged(stored: $stored, fields: ['title' => 'Other'] + $same));
		$moved = $same;
		$moved['properties'][] = ['name' => 'mijlpaal', 'value' => 'v2'];
		$this->assertFalse(condition: $fields->unchanged(stored: $stored, fields: $moved));
	}//end testUnchangedComparesCoreFieldsAndTrackerProperties()
}//end class

<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\AdfScalar;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseTags;
use PHPUnit\Framework\TestCase;

/**
 * Tags and dates a Jira issue gives its case, and the scalar reader of ADF nodes.
 */
final class JiraCaseTagsTest extends TestCase {

	/**
	 * Labels, components, status and resolution all become tags.
	 *
	 * @return void
	 */
	public function testTagsCarryLabelsComponentsStatusAndResolution(): void {
		$tags = (new JiraCaseTags())->tags(
			fields: [
				'labels'     => ['urgent', '', 7],
				'components' => [['name' => 'API'], ['id' => 1]],
				'status'     => ['name' => 'Done'],
				'resolution' => ['name' => 'Fixed'],
			]
		);

		$this->assertSame(
			expected: ['publicatie:nog-niet', 'urgent', 'component:API', 'jira-status:Done', 'jira-resolution:Fixed'],
			actual: $tags
		);
	}//end testTagsCarryLabelsComponentsStatusAndResolution()

	/**
	 * Duplicate labels collapse and an unnamed status adds nothing.
	 *
	 * @return void
	 */
	public function testTagsDropDuplicatesAndMissingNames(): void {
		$tags = (new JiraCaseTags())->tags(fields: ['labels' => ['a', 'a'], 'status' => 'broken']);

		$this->assertSame(expected: ['publicatie:nog-niet', 'a'], actual: $tags);
	}//end testTagsDropDuplicatesAndMissingNames()

	/**
	 * Custom field options become tags unless they are the field's default.
	 *
	 * @return void
	 */
	public function testCustomFieldOptionsBecomeTagsExceptTheirDefaults(): void {
		$tags = (new JiraCaseTags())->tags(
			fields: [
				'customfield_10036' => ['value' => 'Yes'],
				'customfield_10037' => ['value' => 'No'],
				'customfield_10038' => [['value' => ' WBSO-1 '], ['value' => 'Geen WBSO'], ['value' => '']],
			]
		);

		$this->assertSame(expected: ['publicatie:nog-niet', 'security:Yes', 'wbso:WBSO-1'], actual: $tags);
	}//end testCustomFieldOptionsBecomeTagsExceptTheirDefaults()

	/**
	 * The end date is only kept once the issue is in a done status category.
	 *
	 * @return void
	 */
	public function testDatesKeepTheDayAndBlankTheEndDateUntilDone(): void {
		$fields = ['created' => '2026-01-02T10:00:00.000+0100', 'resolutiondate' => '2026-02-03T10:00:00', 'duedate' => '2026-03-04'];

		$open = (new JiraCaseTags())->dates(fields: $fields + ['status' => ['statusCategory' => ['key' => 'indeterminate']]]);
		$done = (new JiraCaseTags())->dates(fields: $fields + ['status' => ['statusCategory' => ['key' => 'done']]]);

		$this->assertSame(expected: ['startDate' => '2026-01-02', 'plannedEndDate' => '2026-03-04'], actual: $open);
		$this->assertSame(
			expected: ['startDate' => '2026-01-02', 'endDate' => '2026-02-03', 'plannedEndDate' => '2026-03-04'],
			actual: $done
		);
	}//end testDatesKeepTheDayAndBlankTheEndDateUntilDone()

	/**
	 * Values that are not a YYYY-MM-DD day are left out.
	 *
	 * @return void
	 */
	public function testDatesIgnoreValuesThatAreNotDays(): void {
		$this->assertSame(expected: [], actual: (new JiraCaseTags())->dates(fields: ['created' => 'yesterday', 'duedate' => 5]));
	}//end testDatesIgnoreValuesThatAreNotDays()

	/**
	 * Scalars read as text, anything structured reads as empty.
	 *
	 * @return void
	 */
	public function testAdfScalarReadsScalarsOnly(): void {
		$adf = new AdfScalar();

		$this->assertSame(expected: 'text', actual: $adf->text(node: 'text'));
		$this->assertSame(expected: '12', actual: $adf->text(node: 12));
		$this->assertSame(expected: '', actual: $adf->text(node: ['type' => 'doc']));
		$this->assertSame(expected: '', actual: $adf->text(node: null));
	}//end testAdfScalarReadsScalarsOnly()
}//end class

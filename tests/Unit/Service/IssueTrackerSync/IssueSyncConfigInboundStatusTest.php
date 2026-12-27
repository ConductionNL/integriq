<?php

/**
 * Tests for the inbound status map of the issue-tracker sync configuration.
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

use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use PHPUnit\Framework\TestCase;

/**
 * `inboundStatusMap` picks the case status an imported issue lands in.
 *
 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
 */
class IssueSyncConfigInboundStatusTest extends TestCase {

	/**
	 * A configuration for the conduction-issue and conduction-epic case types.
	 *
	 * @return IssueSyncConfig
	 */
	private function config(): IssueSyncConfig {
		return IssueSyncConfig::fromArray(
			data: [
				'repositories'     => ['ConductionNL/dossiq'],
				'inboundStatusMap' => [
					'issue-uuid' => [
						'label:In-Review'  => 'In review',
						'state:open'       => 'Nieuw',
						'state:closed'     => 'Gesloten',
						'state:other'      => 'ignored',
						'label:empty'      => '  ',
					],
					'epic-uuid'  => ['state:closed' => 'Afgerond'],
					''           => ['state:open' => 'ignored'],
				],
			]
		);
	}//end config()

	/**
	 * A mapped label wins over the state, matched without case.
	 *
	 * @return void
	 */
	public function testAMappedLabelWinsOverTheState(): void {
		$this->assertSame('In review', $this->config()->statusFor(caseType: 'issue-uuid', issue: ['labels' => ['bug', 'in-review'], 'state' => 'open']));
	}//end testAMappedLabelWinsOverTheState()

	/**
	 * Without a mapped label the state decides.
	 *
	 * @return void
	 */
	public function testWithoutAMappedLabelTheStateDecides(): void {
		$config = $this->config();
		$this->assertSame('Nieuw', $config->statusFor(caseType: 'issue-uuid', issue: ['labels' => ['bug'], 'state' => 'open']));
		$this->assertSame('Gesloten', $config->statusFor(caseType: 'issue-uuid', issue: ['labels' => [], 'state' => 'closed']));
		$this->assertSame('Afgerond', $config->statusFor(caseType: 'epic-uuid', issue: ['labels' => [], 'state' => 'CLOSED']));
	}//end testWithoutAMappedLabelTheStateDecides()

	/**
	 * An unmapped case type or state names no status, and invalid entries are dropped.
	 *
	 * @return void
	 */
	public function testNoStatusWhenTheMapNamesNone(): void {
		$config = $this->config();
		$this->assertNull($config->statusFor(caseType: 'epic-uuid', issue: ['labels' => [], 'state' => 'open']));
		$this->assertNull($config->statusFor(caseType: 'unknown', issue: ['labels' => ['in-review'], 'state' => 'closed']));
		$this->assertSame(
			['label:in-review' => 'In review', 'state:open' => 'Nieuw', 'state:closed' => 'Gesloten'],
			$config->inboundStatusMap['issue-uuid']
		);
		$this->assertArrayNotHasKey('', $config->inboundStatusMap);
	}//end testNoStatusWhenTheMapNamesNone()

	/**
	 * Without the setting the map is empty.
	 *
	 * @return void
	 */
	public function testWithoutTheSettingTheMapIsEmpty(): void {
		$config = IssueSyncConfig::fromArray(data: ['repositories' => ['ConductionNL/dossiq']]);
		$this->assertSame([], $config->inboundStatusMap);
		$this->assertNull($config->statusFor(caseType: 'issue-uuid', issue: ['labels' => [], 'state' => 'closed']));
	}//end testWithoutTheSettingTheMapIsEmpty()
}//end class

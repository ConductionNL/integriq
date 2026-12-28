<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * The inbound status map of the github-issues package: an imported issue lands in the case status its
 * label or state maps onto (change conduction-issues-import), now in the `github-story-status` mapping
 * that the inbound flow hands to dossiq's status step, instead of in the deleted IssueCaseMapper.
 *
 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
 */
final class GitHubInboundStatusMapTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/github-issues';

	private const CASE_TYPE = '0be24be1-2157-58fb-9e70-3757dbe32f61';

	/**
	 * The engine.
	 *
	 * @var MappingService
	 */
	private MappingService $engine;

	/**
	 * Build the engine.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->engine = OpenRegisterMappingEngine::mappingService(test: $this);
	}//end setUp()

	/**
	 * A package mapping.
	 *
	 * @param string $slug The mapping slug.
	 *
	 * @return array<string, mixed>
	 */
	private static function mapping(string $slug): array {
		$file = self::PACKAGE . '/mappings/' . $slug . '.json';
		self::assertFileExists(filename: $file);

		return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	}//end mapping()

	/**
	 * The package settings with an inbound status map for the Issue case type.
	 *
	 * @param array<string, string> $labelStatuses The story label statuses, empty by default.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(array $labelStatuses = []): array {
		$settings = $this->engine->executeMapping(mapping: self::mapping(slug: 'github-issues-settings'), input: ['trigger' => true]);
		self::assertSame(expected: [], actual: $settings['inboundStatusMap'], message: 'the package ships no map');
		$settings['inboundStatusMap'] = [
			self::CASE_TYPE => ['Label:Blocked' => 'Geblokkeerd', 'label:in progress' => 'In behandeling', 'state:open' => 'Nieuw', 'state:closed' => 'Afgerond'],
		];
		$settings['labelStatuses']    = $labelStatuses;

		return $settings;
	}//end settings()

	/**
	 * A case as the flow carries it: case type, labels and, for a stored case, the tracker status.
	 *
	 * @param array<int, string> $labels  The labels.
	 * @param string|null        $tracker The stored tracker status (`open` or `gesloten`), null for none.
	 *
	 * @return array<string, mixed>
	 */
	private static function case(array $labels, ?string $tracker = null): array {
		$properties = [['name' => 'labels', 'value' => json_encode($labels)]];
		if ($tracker !== null) {
			$properties[] = ['name' => 'trackerStatus', 'value' => $tracker];
		}

		return ['caseType' => self::CASE_TYPE, 'properties' => $properties];
	}//end case()

	/**
	 * The status name the mapping hands to the status step.
	 *
	 * @param array<string, mixed>      $issue    The issue (`state`).
	 * @param array<string, mixed>      $case     The case as written.
	 * @param array<string, mixed>|null $stored   The case before this run.
	 * @param array<string, mixed>|null $settings The settings, the default map when null.
	 *
	 * @return string
	 */
	private function statusName(array $issue, array $case, ?array $stored, ?array $settings = null): string {
		$out = $this->engine->executeMapping(
			mapping: self::mapping(slug: 'github-story-status'),
			input: ['issue' => $issue, 'case' => $case, 'stored' => $stored, 'settings' => ($settings ?? $this->settings())]
		);

		return (string) $out['statusName'];
	}//end statusName()

	/**
	 * A new case lands in the status of its first mapped label, else of its state.
	 *
	 * @return void
	 */
	public function testANewCaseLandsInItsMappedStatus(): void {
		self::assertSame(expected: 'Afgerond', actual: $this->statusName(issue: ['state' => 'closed'], case: self::case(labels: ['bug']), stored: null));
		self::assertSame(expected: 'Nieuw', actual: $this->statusName(issue: ['state' => 'open'], case: self::case(labels: []), stored: null));
		self::assertSame(expected: 'Geblokkeerd', actual: $this->statusName(issue: ['state' => 'open'], case: self::case(labels: ['bug', 'BLOCKED', 'in progress']), stored: null));
		self::assertSame(expected: 'In behandeling', actual: $this->statusName(issue: ['state' => 'closed'], case: self::case(labels: ['In Progress']), stored: null));
	}//end testANewCaseLandsInItsMappedStatus()

	/**
	 * A stored case moves only when its mapped label or state changed since the last sync.
	 *
	 * @return void
	 */
	public function testAHandlersMoveIsKept(): void {
		self::assertSame(
			expected: '',
			actual: $this->statusName(issue: ['state' => 'open'], case: self::case(labels: ['bug']), stored: self::case(labels: ['bug'], tracker: 'open')),
			message: 'nothing mapped changed: the status the handler set stays'
		);
		self::assertSame(
			expected: 'Afgerond',
			actual: $this->statusName(issue: ['state' => 'closed'], case: self::case(labels: []), stored: self::case(labels: [], tracker: 'open')),
			message: 'the issue was closed'
		);
		self::assertSame(
			expected: 'Geblokkeerd',
			actual: $this->statusName(issue: ['state' => 'open'], case: self::case(labels: ['blocked']), stored: self::case(labels: [], tracker: 'open')),
			message: 'a mapped label was added'
		);
		self::assertSame(
			expected: '',
			actual: $this->statusName(issue: ['state' => 'closed'], case: self::case(labels: []), stored: self::case(labels: [], tracker: 'gesloten')),
			message: 'still closed'
		);
		self::assertSame(
			expected: 'Nieuw',
			actual: $this->statusName(issue: ['state' => 'open'], case: self::case(labels: []), stored: self::case(labels: [])),
			message: 'a stored case the sync never marked lands in its status, as a new one'
		);
	}//end testAHandlersMoveIsKept()

	/**
	 * Without a map for the case type nothing moves, and a story label's status wins over the map.
	 *
	 * @return void
	 */
	public function testTheMapIsPerCaseTypeAndStoryLabelsWin(): void {
		$other            = self::case(labels: ['blocked']);
		$other['caseType'] = 'another-case-type';
		self::assertSame(expected: '', actual: $this->statusName(issue: ['state' => 'closed'], case: $other, stored: null));

		$settings = $this->settings(labelStatuses: ['status:ready' => 'Gereed']);
		self::assertSame(
			expected: 'Gereed',
			actual: $this->statusName(issue: ['state' => 'closed'], case: self::case(labels: ['story', 'status:ready']), stored: null, settings: $settings)
		);
	}//end testTheMapIsPerCaseTypeAndStoryLabelsWin()
}//end class

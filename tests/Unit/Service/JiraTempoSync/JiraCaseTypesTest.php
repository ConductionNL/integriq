<?php

/**
 * Case-type routing, pinned against the importer's own case_types.py output.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\JiraCaseTypes;
use PHPUnit\Framework\TestCase;

/**
 * Every expected value in fixtures/case-types.json was produced by running
 * jira-migration#10 importer/pipelines/case_types.py route() and Profile.status().
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class JiraCaseTypesTest extends TestCase {
	/**
	 * Issue types route as the importer routes them.
	 *
	 * @return void
	 */
	public function testIssueTypesRouteAsTheImporterRoutesThem(): void {
		foreach (self::fixture()['routes'] as $case) {
			$fields = [];
			if ($case['issuetype'] !== null) {
				$fields = ['issuetype' => ['name' => $case['issuetype']]];
			}

			self::assertSame(expected: [$case['profile'], $case['type']], actual: (new JiraCaseTypes())->route(fields: $fields), message: (string)$case['issuetype']);
		}
	}//end testIssueTypesRouteAsTheImporterRoutesThem()

	/**
	 * Status names and categories resolve per profile as the importer resolves them.
	 *
	 * @return void
	 */
	public function testStatusesResolvePerProfileAsTheImporterResolvesThem(): void {
		foreach (self::fixture()['statuses'] as $case) {
			self::assertSame(
				expected: $case['status'],
				actual: (new JiraCaseTypes())->status(slug: $case['profile'], status: ['name' => $case['name'], 'category' => $case['category']]),
				message: $case['profile'] . ' ' . (string)$case['name']
			);
		}
	}//end testStatusesResolvePerProfileAsTheImporterResolvesThem()

	/**
	 * Each profile carries its own case type; an unknown slug is the Issue profile.
	 *
	 * @return void
	 */
	public function testProfilesCarryThePackageIds(): void {
		$types = new JiraCaseTypes();
		self::assertSame(expected: '703bd5fe-11be-5800-8bdd-ae1b72671b49', actual: $types->profile(slug: 'epic')['caseType']);
		self::assertSame(expected: ['Goedgekeurd', 'Afgewezen'], actual: $types->profile(slug: 'partnerbesluit')['closedResults']);
		self::assertSame(expected: $types->profile(slug: 'issue'), actual: $types->profile(slug: 'nope'));
	}//end testProfilesCarryThePackageIds()

	/**
	 * The fixture.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function fixture(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/fixtures/case-types.json'), true);
	}//end fixture()
}//end class

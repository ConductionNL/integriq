<?php

/**
 * The Jira and Tempo ids match the Python importer's.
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

use InvalidArgumentException;
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-003: every id equals `uuid.uuid5(uuid.NAMESPACE_URL, "jira:<kind>:<id>")`.
 *
 * The expected values were computed with jira-migration `importer/transform.py`
 * `deterministic_uuid()` on synthetic identifiers.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
class JiraIdsTest extends TestCase {
	/**
	 * Ids computed by the Python importer.
	 *
	 * @return array<string, array{string, string|int, string}>
	 */
	public static function importerIds(): array {
		return [
			'issue by numeric id' => ['issue', 10001, '26f13e2f-94e1-53b4-888d-be396dea63c6'],
			'worklog'             => ['worklog', '4242', '98a5d46e-e893-5e91-b710-a7a318632c36'],
			'project by key'      => ['project', 'ABC', 'eb006cfb-0e3f-55f7-8024-80976150907b'],
			'employee'            => ['employee', '5b10a2844c20165700ede21g', 'bf8d37d0-7a2c-5cc0-94cd-37b4308c8ce4'],
			'leave'               => ['leave', '5b10a2844c20165700ede21g:vacation:2026-01-05', '8b3f6f3b-6fd8-5074-aad0-a6902d9dd24f'],
			'worklog part'        => ['worklog-part', '98a5d46e-e893-5e91-b710-a7a318632c36#1', '18bde256-9bff-5555-99df-bb4aaff67b8c'],
		];
	}//end importerIds()

	/**
	 * The PHP id equals the importer's id.
	 *
	 * @param string     $kind     The kind.
	 * @param string|int $ident    The identifier.
	 * @param string     $expected The importer's id.
	 *
	 * @return void
	 */
	#[DataProvider('importerIds')]
	public function testTheIdEqualsTheImportersId(string $kind, string|int $ident, string $expected): void {
		$this->assertSame(expected: $expected, actual: (new JiraIds())->uuid(kind: $kind, ident: $ident));
	}//end testTheIdEqualsTheImportersId()

	/**
	 * The hashed string is `jira:<kind>:<id>`.
	 *
	 * @return void
	 */
	public function testTheKeyIsTheImportersKey(): void {
		$this->assertSame(expected: 'jira:issue:10001', actual: (new JiraIds())->key(kind: 'issue', ident: 10001));
	}//end testTheKeyIsTheImportersKey()

	/**
	 * An empty identifier is refused, as the importer refuses it.
	 *
	 * @return void
	 */
	public function testAnEmptyIdentifierIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		(new JiraIds())->uuid(kind: 'issue', ident: '');
	}//end testAnEmptyIdentifierIsRefused()
}//end class

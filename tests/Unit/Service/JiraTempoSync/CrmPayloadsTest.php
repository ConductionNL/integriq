<?php

/**
 * The CRM ids, Tempo customers and SLA policy match the importer.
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

use OCA\Integriq\Service\JiraTempoSync\CrmPayloads;
use PHPUnit\Framework\TestCase;

/**
 * Expected values computed with jira-migration `importer/pipelines/crm.py` on the same
 * synthetic input (20 Dec 2026).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
class CrmPayloadsTest extends TestCase {
	/**
	 * The ids are the importer's `object_uuid`.
	 *
	 * @return void
	 */
	public function testIdsAreTheImporters(): void {
		$crm = new CrmPayloads();

		self::assertSame(expected: 'd127edc3-ff46-5b83-96d2-581b805ad9d6', actual: $crm->uuid(kind: 'lead', key: 'AQ-12'));
		self::assertSame(expected: '6d47e300-2583-5c39-b002-bd555619a7a8', actual: $crm->uuid(kind: 'ticket', key: 'BKISS-3'));
	}//end testIdsAreTheImporters()

	/**
	 * Customers come from objects or Python-style strings; nameless ones drop.
	 *
	 * @return void
	 */
	public function testTheCustomerIndex(): void {
		$accounts = [
			'results' => [
				['id' => 11, 'customer' => ['key' => 'GEMX', 'name' => 'Gemeente X']],
				['id' => 12, 'customer' => "{'id': 7, 'name': 'Provincie Y'}"],
				['id' => 13, 'customer' => null],
				['id' => 14, 'customer' => ['name' => '']],
			],
		];

		self::assertSame(
			expected: ['11' => ['key' => 'GEMX', 'name' => 'Gemeente X'], '12' => ['key' => '7', 'name' => 'Provincie Y']],
			actual: (new CrmPayloads())->customers(accounts: $accounts)
		);
	}//end testTheCustomerIndex()

	/**
	 * The SLA policy equals the importer's payload.
	 *
	 * @return void
	 */
	public function testTheSlaPolicy(): void {
		$expected = json_decode((string)file_get_contents(__DIR__ . '/fixtures/crm-sla-policy.json'), true);

		self::assertSame(expected: $expected, actual: (new CrmPayloads())->slaPolicy(migratedAt: '2026-12-20T11:00:00+00:00'));
	}//end testTheSlaPolicy()
}//end class

<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use PHPUnit\Framework\TestCase;

/**
 * A synced Tempo worklog points at the humaniq Employee of its author.
 *
 * Runs `tempo-worklog-to-time-entry` through OpenRegister's real mapping engine and
 * reads the `tempo-worklog-upsert` flow that looks the Employee up before the write.
 *
 * @spec openspec/specs/jira-tempo-sync/spec.md
 */
final class TempoWorklogEmployeeTest extends TestCase {

	private const PACKAGE = __DIR__ . '/../../../configurations/atlassian-jira-tempo';

	private const EMPLOYEE = 'aaaaaaaa-1111-4222-8333-444444444444';

	/**
	 * A package file, decoded.
	 *
	 * @param string $path The path inside the package.
	 *
	 * @return array<string, mixed>
	 */
	private static function packageFile(string $path): array {
		return json_decode((string)file_get_contents(self::PACKAGE . '/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end packageFile()

	/**
	 * Map one worklog as the flow does, with what the lookup step found.
	 *
	 * @param string                           $uid      The uid the user map gives the author, '' when none.
	 * @param array<int, array<string, mixed>> $employee What the Employee lookup returned.
	 *
	 * @return array<string, mixed> The time entry.
	 */
	private function entry(string $uid, array $employee): array {
		$engine = OpenRegisterMappingEngine::mappingService(test: $this);

		return $engine->executeMapping(
			mapping: self::packageFile(path: 'mappings/tempo-worklog-to-time-entry.json'),
			input: [
				'worklog'        => ['author' => ['accountId' => 'acc-ruth'], 'startDate' => '2026-12-21'],
				'wfacts'         => ['issueKey' => 'ABC-1', 'entryUuid' => 'bbbbbbbb-1111-4222-8333-444444444444'],
				'part'           => ['index' => 0, 'hours' => 2.0],
				'caseUuid'       => '',
				'caseExists'     => false,
				'settings'       => ['userMap' => ['acc-ruth' => 'ruth'], 'tempo' => ['accountAttribute' => '_Account_', 'caseObjectType' => 'case']],
				'authorUid'      => $uid,
				'employeeFound'  => $employee,
			]
		);
	}//end entry()

	/**
	 * An author with an Employee gives that Employee's id.
	 *
	 * @return void
	 */
	public function testAnAuthorWithAnEmployeeGivesTheEmployeesId(): void {
		$entry = $this->entry(uid: 'ruth', employee: [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'ruth']]);

		$this->assertSame(self::EMPLOYEE, $entry['employeeId']);
	}//end testAnAuthorWithAnEmployeeGivesTheEmployeesId()

	/**
	 * An author without an Employee keeps the derived id and the write does not fail.
	 *
	 * @return void
	 */
	public function testAnAuthorWithoutAnEmployeeKeepsTheDerivedId(): void {
		$derived = $this->entry(uid: 'ruth', employee: [])['employeeId'];

		$this->assertNotSame('', $derived);
		$this->assertNotSame(self::EMPLOYEE, $derived);
	}//end testAnAuthorWithoutAnEmployeeKeepsTheDerivedId()

	/**
	 * A lookup result for another user is never taken, so an empty uid cannot match an arbitrary Employee.
	 *
	 * @return void
	 */
	public function testAnEmployeeOfAnotherUserIsIgnored(): void {
		$other = $this->entry(uid: 'ruth', employee: [['id' => self::EMPLOYEE, 'nextcloudUserId' => 'someone-else']]);
		$none  = $this->entry(uid: '', employee: [['id' => self::EMPLOYEE, 'nextcloudUserId' => '']]);
		$base  = $this->entry(uid: 'ruth', employee: [])['employeeId'];

		$this->assertSame($base, $other['employeeId']);
		$this->assertSame($base, $none['employeeId']);
	}//end testAnEmployeeOfAnotherUserIsIgnored()

	/**
	 * The flow reads the Employee of the mapped user before it maps the entry.
	 *
	 * @return void
	 */
	public function testTheFlowLooksTheEmployeeUpBeforeTheEntryIsMapped(): void {
		$flow  = self::packageFile(path: 'flows/tempo-worklog-upsert.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$next  = array_column($flow['edges'], 'to', 'from');

		$this->assertSame('humaniq', $nodes['employee-read']['config']['register']);
		$this->assertSame('employee', $nodes['employee-read']['config']['schema']);
		$this->assertSame('{{authorUid}}', $nodes['employee-read']['config']['filters']['nextcloudUserId']);
		$this->assertSame('author-user', $next['case-known']);
		$this->assertSame('employee-read', $next['author-user']);
		$this->assertSame('parts', $next['employee-read']);
	}//end testTheFlowLooksTheEmployeeUpBeforeTheEntryIsMapped()
}//end class

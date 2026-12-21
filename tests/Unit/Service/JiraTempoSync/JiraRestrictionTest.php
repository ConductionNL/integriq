<?php

/**
 * Tests for JiraRestriction.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\JiraRestriction;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-017: only a non-empty `issuerestrictions` holds an issue back; the
 * field Jira Cloud returns on every issue does not.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
 */
class JiraRestrictionTest extends TestCase {

	/**
	 * The field's presence, as Jira returns it on every unrestricted issue, is not a restriction.
	 *
	 * @return void
	 */
	public function testTheEmptyFieldIsNoRestriction(): void {
		$restriction = new JiraRestriction();

		self::assertFalse(condition: $restriction->restricted(issue: ['fields' => []]));
		self::assertFalse(condition: $restriction->restricted(issue: self::issue(restrictions: [])));
		self::assertFalse(condition: $restriction->restricted(issue: self::issue(restrictions: ['projectrole' => [], 'group' => []])));
		self::assertFalse(condition: $restriction->restricted(issue: ['fields' => ['issuerestriction' => null]]));
	}//end testTheEmptyFieldIsNoRestriction()

	/**
	 * A group or project-role restriction is.
	 *
	 * @return void
	 */
	public function testARoleOrGroupIsARestriction(): void {
		$restriction = new JiraRestriction();

		self::assertTrue(condition: $restriction->restricted(issue: self::issue(restrictions: ['projectrole' => [['id' => '10002']]])));
		self::assertTrue(condition: $restriction->restricted(issue: self::issue(restrictions: ['group' => [], 'groupId' => ['abc']])));
	}//end testARoleOrGroupIsARestriction()

	/**
	 * A split keeps the order of the writable issues and counts the held ones.
	 *
	 * @return void
	 */
	public function testSplitCountsTheHeldIssues(): void {
		$open   = self::issue(restrictions: []) + ['key' => 'ABC-1'];
		$hidden = self::issue(restrictions: ['group' => [['name' => 'directie']]]) + ['key' => 'ABC-2'];
		$later  = self::issue(restrictions: []) + ['key' => 'ABC-3'];

		$split = (new JiraRestriction())->split(issues: [$open, $hidden, $later]);

		self::assertSame(expected: ['ABC-1', 'ABC-3'], actual: array_column($split['issues'], 'key'));
		self::assertSame(expected: 1, actual: $split['restricted']);
	}//end testSplitCountsTheHeldIssues()

	/**
	 * An issue with the given restrictions.
	 *
	 * @param array<string, mixed> $restrictions The `issuerestrictions` value.
	 *
	 * @return array<string, mixed> The issue.
	 */
	private static function issue(array $restrictions): array {
		return ['fields' => ['issuerestriction' => ['issuerestrictions' => $restrictions, 'shouldDisplay' => true]]];
	}//end issue()
}//end class

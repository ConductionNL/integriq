<?php

/**
 * Tests for RemovedInJiraMark.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\JiraReconcile;
use OCA\Integriq\Service\JiraTempoSync\RemovedInJiraMark;
use PHPUnit\Framework\TestCase;

/**
 * The removed-in-jira mark sets only the tracker status and keeps every other property.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
class RemovedInJiraMarkTest extends TestCase {
	/**
	 * An existing status is overwritten in place; the other properties stay in order.
	 *
	 * @return void
	 */
	public function testPayloadOverwritesStatusInPlace(): void {
		$case = ['id' => 42, 'properties' => [
			['name' => 'summary', 'value' => 'Fix login'],
			['name' => JiraReconcile::STATUS_FIELD, 'value' => 'open'],
			['name' => 'priority', 'value' => 'high'],
		]];
		self::assertSame(
			expected: ['@self' => ['id' => '42'], 'properties' => [
				['name' => 'summary', 'value' => 'Fix login'],
				['name' => JiraReconcile::STATUS_FIELD, 'value' => JiraReconcile::REMOVED],
				['name' => 'priority', 'value' => 'high'],
			]],
			actual: (new RemovedInJiraMark())->payload(case: $case)
		);
	}//end testPayloadOverwritesStatusInPlace()

	/**
	 * A case without a status gets one appended; a case without an id gets an empty one.
	 *
	 * @return void
	 */
	public function testPayloadAppendsStatus(): void {
		$payload = (new RemovedInJiraMark())->payload(case: ['properties' => [['name' => 'summary', 'value' => 'x']]]);
		self::assertSame(expected: '', actual: $payload['@self']['id']);
		self::assertSame(
			expected: [['name' => 'summary', 'value' => 'x'], ['name' => JiraReconcile::STATUS_FIELD, 'value' => JiraReconcile::REMOVED]],
			actual: $payload['properties']
		);
	}//end testPayloadAppendsStatus()

	/**
	 * Only a case whose status is already removed-in-jira counts as marked.
	 *
	 * @return void
	 */
	public function testIsMarked(): void {
		$mark = new RemovedInJiraMark();
		self::assertTrue(condition: $mark->isMarked(case: ['properties' => [['name' => JiraReconcile::STATUS_FIELD, 'value' => JiraReconcile::REMOVED]]]));
		self::assertFalse(condition: $mark->isMarked(case: ['properties' => [['name' => JiraReconcile::STATUS_FIELD, 'value' => 'open']]]));
		self::assertFalse(condition: $mark->isMarked(case: []));
	}//end testIsMarked()
}//end class

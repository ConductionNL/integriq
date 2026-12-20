<?php

/**
 * Tests for KeptFields.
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\JiraIssueCaseMapper;
use OCA\Integriq\Service\JiraTempoSync\KeptFields;
use OCA\Integriq\Service\JiraTempoSync\PayloadDiff;
use PHPUnit\Framework\TestCase;

/**
 * The publication state is written on create and owned by publishing after that.
 */
class KeptFieldsTest extends TestCase {

	/**
	 * The mapped fields of a case.
	 *
	 * @return array<string,mixed>
	 */
	private static function mapped(): array {
		return [
			'title'      => 'Zoeken',
			'tags'       => ['publicatie:nog-niet', 'klant', 'jira-status:Done'],
			'properties' => [
				['name' => 'type', 'value' => 'bug'],
				['name' => 'publicatieStatus', 'value' => 'nog-niet'],
			],
		];
	}//end mapped()

	/**
	 * A kept top-level field takes the stored value on update, and stays absent when the target dropped it.
	 *
	 * @return void
	 */
	public function testAKeptFieldIsTheTargets(): void {
		$keep   = new KeptFields(keep: ['fields' => ['agreement']]);
		$fields = ['title' => 'Storing', 'agreement' => ['kind' => 'resolution', 'state' => 'met']];

		$this->assertSame(expected: ['title' => 'Storing'], actual: $keep->apply(stored: ['title' => 'Storing'], fields: $fields));
		$this->assertSame(
			expected: ['title' => 'Storing', 'agreement' => ['state' => 'breached']],
			actual: $keep->apply(stored: ['agreement' => ['state' => 'breached']], fields: $fields)
		);
		$this->assertSame(expected: $fields, actual: $keep->apply(stored: null, fields: $fields));
	}//end testAKeptFieldIsTheTargets()

	/**
	 * A new case gets the mapped publication state.
	 *
	 * @return void
	 */
	public function testACreateKeepsTheMappedFields(): void {
		$this->assertSame(
			expected: self::mapped(),
			actual: (new KeptFields(keep: JiraIssueCaseMapper::KEPT_ON_UPDATE))->apply(stored: null, fields: self::mapped())
		);
	}//end testACreateKeepsTheMappedFields()

	/**
	 * A published case stays published when the issue is read again, and the
	 * second read changes nothing.
	 *
	 * @return void
	 */
	public function testAnUpdateKeepsThePublishedState(): void {
		$stored = [
			'title'      => 'Zoeken',
			'tags'       => ['klant', 'jira-status:In Progress', 'publicatie:gepubliceerd'],
			'properties' => [
				['name' => 'type', 'value' => 'bug'],
				['propertyDefinition' => 'def', 'name' => 'publicatieStatus', 'value' => 'gepubliceerd'],
				['name' => 'publishTarget', 'value' => 'ConductionNL/opencatalogi'],
			],
		];

		$fields = (new KeptFields(keep: JiraIssueCaseMapper::KEPT_ON_UPDATE))->apply(stored: $stored, fields: self::mapped());

		$this->assertSame(expected: ['klant', 'jira-status:Done', 'publicatie:gepubliceerd'], actual: $fields['tags']);
		$this->assertSame(
			expected: [
				['name' => 'type', 'value' => 'bug'],
				['propertyDefinition' => 'def', 'name' => 'publicatieStatus', 'value' => 'gepubliceerd'],
				['name' => 'publishTarget', 'value' => 'ConductionNL/opencatalogi'],
			],
			actual: $fields['properties']
		);

		$written = array_replace($stored, $fields);
		$again   = (new KeptFields(keep: JiraIssueCaseMapper::KEPT_ON_UPDATE))->apply(stored: $written, fields: self::mapped());
		$this->assertSame(expected: PayloadDiff::UNCHANGED, actual: (new PayloadDiff())->change(stored: $written, fields: $again));
	}//end testAnUpdateKeepsThePublishedState()

	/**
	 * Without a keep rule the mapped fields go through unchanged.
	 *
	 * @return void
	 */
	public function testNoRuleChangesNothing(): void {
		$this->assertSame(expected: self::mapped(), actual: (new KeptFields(keep: []))->apply(stored: ['tags' => ['x']], fields: self::mapped()));
	}//end testNoRuleChangesNothing()
}//end class

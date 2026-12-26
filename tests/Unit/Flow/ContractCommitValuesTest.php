<?php

/**
 * ContractCommitValues: the written target id, the target hash and the empty-to-null rule.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ContractCommitValues;
use OCA\Integriq\Flow\FlowTemplate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Each value rule is checked on both of its outcomes.
 */
#[CoversClass(ContractCommitValues::class)]
#[UsesClass(FlowTemplate::class)]
class ContractCommitValuesTest extends TestCase {

	/**
	 * The id the target wrote wins, trimmed; a blank or non-scalar one falls back to the decision's id.
	 *
	 * @return void
	 */
	public function testWrittenTargetIdPrefersTheTargetsAnswer(): void {
		$decision = ['targetId' => ' fallback '];

		$this->assertSame('abc', ContractCommitValues::writtenTargetId($decision, ['result' => ['id' => ' abc ']], 'result.id'));
		$this->assertSame('42', ContractCommitValues::writtenTargetId($decision, ['result' => ['id' => 42]], 'result.id'));
		$this->assertSame('fallback', ContractCommitValues::writtenTargetId($decision, ['result' => ['id' => '  ']], 'result.id'));
		$this->assertSame('fallback', ContractCommitValues::writtenTargetId($decision, ['result' => ['id' => ['x']]], 'result.id'));
		$this->assertSame('fallback', ContractCommitValues::writtenTargetId($decision, [], 'result.id'));
		$this->assertSame('', ContractCommitValues::writtenTargetId([], [], 'result.id'));
	}//end testWrittenTargetIdPrefersTheTargetsAnswer()

	/**
	 * The hash is of the mapped array only, and the same content gives the same hash.
	 *
	 * @return void
	 */
	public function testTargetHashIsOfTheMappedArray(): void {
		$json = ['target' => ['name' => 'A', 'size' => 2], 'scalar' => 'text'];

		$this->assertNull(ContractCommitValues::targetHash($json, ''));
		$this->assertNull(ContractCommitValues::targetHash($json, 'scalar'));
		$this->assertNull(ContractCommitValues::targetHash($json, 'missing'));

		$hash = ContractCommitValues::targetHash($json, 'target');
		$this->assertSame(md5(serialize(['name' => 'A', 'size' => 2])), $hash);
		$this->assertNotSame($hash, ContractCommitValues::targetHash(['target' => ['name' => 'B', 'size' => 2]], 'target'));
	}//end testTargetHashIsOfTheMappedArray()

	/**
	 * An empty string becomes null and anything else is kept.
	 *
	 * @return void
	 */
	public function testNullIfEmptyOnlyEmptiesTheEmptyString(): void {
		$this->assertNull(ContractCommitValues::nullIfEmpty(''));
		$this->assertSame('x', ContractCommitValues::nullIfEmpty('x'));
		$this->assertSame(' ', ContractCommitValues::nullIfEmpty(' '));
	}//end testNullIfEmptyOnlyEmptiesTheEmptyString()
}//end class

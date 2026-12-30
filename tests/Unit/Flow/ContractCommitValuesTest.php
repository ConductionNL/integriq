<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ContractCommitValues;
use OCA\Integriq\Flow\FlowTemplate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The values the contract commit step writes: the target id, the target hash and empty-as-null.
 */
#[CoversClass(ContractCommitValues::class)]
#[UsesClass(FlowTemplate::class)]
final class ContractCommitValuesTest extends TestCase {

	public function testTheTargetIdIsTheTrimmedValueAtThePosition(): void {
		$json = ['entry' => ['uuid' => ' e-1 ']];

		$this->assertSame('e-1', ContractCommitValues::writtenTargetId(['targetId' => 'old'], $json, 'entry.uuid'));
	}//end testTheTargetIdIsTheTrimmedValueAtThePosition()

	public function testANumericValueAtThePositionIsWrittenAsText(): void {
		$this->assertSame('42', ContractCommitValues::writtenTargetId([], ['id' => 42], 'id'));
	}//end testANumericValueAtThePositionIsWrittenAsText()

	public function testWithoutAUsableValueTheDecisionsTargetIdIsKept(): void {
		$decision = ['targetId' => ' kept '];

		$this->assertSame('kept', ContractCommitValues::writtenTargetId($decision, [], 'entry.uuid'));
		$this->assertSame('kept', ContractCommitValues::writtenTargetId($decision, ['entry' => ['uuid' => '  ']], 'entry.uuid'));
		$this->assertSame('kept', ContractCommitValues::writtenTargetId($decision, ['entry' => ['uuid' => ['x']]], 'entry.uuid'));
		$this->assertSame('', ContractCommitValues::writtenTargetId([], [], 'entry.uuid'));
	}//end testWithoutAUsableValueTheDecisionsTargetIdIsKept()

	public function testNoTargetHashWithoutAPositionOrWithoutAMappedArray(): void {
		$json = ['mapped' => ['a' => 1], 'text' => 'x'];

		$this->assertNull(ContractCommitValues::targetHash($json, ''));
		$this->assertNull(ContractCommitValues::targetHash($json, 'missing'));
		$this->assertNull(ContractCommitValues::targetHash($json, 'text'));
	}//end testNoTargetHashWithoutAPositionOrWithoutAMappedArray()

	public function testTheTargetHashFollowsTheMappedContent(): void {
		$one = ContractCommitValues::targetHash(['mapped' => ['a' => 1]], 'mapped');
		$same = ContractCommitValues::targetHash(['mapped' => ['a' => 1]], 'mapped');
		$other = ContractCommitValues::targetHash(['mapped' => ['a' => 2]], 'mapped');

		$this->assertSame(md5(serialize(['a' => 1])), $one);
		$this->assertSame($one, $same);
		$this->assertNotSame($one, $other);
	}//end testTheTargetHashFollowsTheMappedContent()

	public function testAnEmptyStringBecomesNullAndAnythingElseStays(): void {
		$this->assertNull(ContractCommitValues::nullIfEmpty(''));
		$this->assertSame('x', ContractCommitValues::nullIfEmpty('x'));
		$this->assertSame('0', ContractCommitValues::nullIfEmpty('0'));
	}//end testAnEmptyStringBecomesNullAndAnythingElseStays()
}//end class

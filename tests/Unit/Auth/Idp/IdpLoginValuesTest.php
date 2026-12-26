<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\IdpLoginValues;
use OCA\Integriq\Auth\Idp\TrustLevelMapper;
use OCA\Integriq\Exception\IdpAssertionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The small rules a login callback is read by: relay state, redirect query and eHerkenning branch.
 */
#[CoversClass(IdpLoginValues::class)]
#[UsesClass(TrustLevelMapper::class)]
final class IdpLoginValuesTest extends TestCase {

	public function testTheRelayIsTheTrimmedRelayStateThenTheTrimmedState(): void {
		$this->assertSame('abc', IdpLoginValues::relayOf(['RelayState' => '  abc ', 'state' => 'other']));
		$this->assertSame('xyz', IdpLoginValues::relayOf(['RelayState' => '   ', 'state' => ' xyz']));
		$this->assertSame('xyz', IdpLoginValues::relayOf(['state' => 'xyz']));
	}//end testTheRelayIsTheTrimmedRelayStateThenTheTrimmedState()

	public function testARelayThatIsMissingBlankOrNotTextIsEmpty(): void {
		$this->assertSame('', IdpLoginValues::relayOf([]));
		$this->assertSame('', IdpLoginValues::relayOf(['RelayState' => '', 'state' => '  ']));
		$this->assertSame('', IdpLoginValues::relayOf(['RelayState' => ['a'], 'state' => 12]));
	}//end testARelayThatIsMissingBlankOrNotTextIsEmpty()

	public function testTheQueryStartsWithAQuestionMarkOrContinuesWithAnAmpersand(): void {
		$this->assertSame('https://idp.test/login?a=1', IdpLoginValues::withQuery('https://idp.test/login', ['a' => 1]));
		$this->assertSame('https://idp.test/login?x=y&a=1', IdpLoginValues::withQuery('https://idp.test/login?x=y', ['a' => 1]));
	}//end testTheQueryStartsWithAQuestionMarkOrContinuesWithAnAmpersand()

	public function testTheQueryIsEncodedWithPercentTwentyForSpaces(): void {
		$this->assertSame('https://idp.test/?q=a%20b&r=%26', IdpLoginValues::withQuery('https://idp.test/', ['q' => 'a b', 'r' => '&']));
	}//end testTheQueryIsEncodedWithPercentTwentyForSpaces()

	public function testOnlyEherkenningCarriesABranch(): void {
		$this->assertSame('', IdpLoginValues::branchOf('digid', ['branch' => '000012345678']));
		$this->assertSame('000012345678', IdpLoginValues::branchOf(TrustLevelMapper::PROVIDER_EHERKENNING, ['branch' => ' 000012345678 ']));
		$this->assertSame('', IdpLoginValues::branchOf(TrustLevelMapper::PROVIDER_EHERKENNING, []));
	}//end testOnlyEherkenningCarriesABranch()

	public function testABranchThatIsNotATwelveDigitVestigingsnummerIsRefused(): void {
		$this->expectException(IdpAssertionException::class);
		$this->expectExceptionMessage('not a vestigingsnummer');

		IdpLoginValues::branchOf(TrustLevelMapper::PROVIDER_EHERKENNING, ['branch' => '1234']);
	}//end testABranchThatIsNotATwelveDigitVestigingsnummerIsRefused()
}//end class

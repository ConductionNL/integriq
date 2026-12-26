<?php

/**
 * IdpLoginValues: relay state, query joining and the eHerkenning branch.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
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

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\IdpLoginValues;
use OCA\Integriq\Auth\Idp\TrustLevelMapper;
use OCA\Integriq\Exception\IdpAssertionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Each rule is checked on both of its outcomes.
 */
#[CoversClass(IdpLoginValues::class)]
#[UsesClass(TrustLevelMapper::class)]
class IdpLoginValuesTest extends TestCase {

	/**
	 * RelayState wins over state, blanks are skipped and the value is trimmed.
	 *
	 * @return void
	 */
	public function testRelayComesFromRelayStateThenState(): void {
		$this->assertSame('a', IdpLoginValues::relayOf(['RelayState' => ' a ', 'state' => 'b']));
		$this->assertSame('b', IdpLoginValues::relayOf(['RelayState' => '  ', 'state' => 'b']));
		$this->assertSame('b', IdpLoginValues::relayOf(['RelayState' => ['x'], 'state' => 'b']));
		$this->assertSame('', IdpLoginValues::relayOf(['other' => 'c']));
	}//end testRelayComesFromRelayStateThenState()

	/**
	 * The query joins with a question mark, or an ampersand when the URL has one already.
	 *
	 * @return void
	 */
	public function testWithQueryPicksTheRightSeparator(): void {
		$this->assertSame('https://x.nl/a?k=v%20w', IdpLoginValues::withQuery('https://x.nl/a', ['k' => 'v w']));
		$this->assertSame('https://x.nl/a?p=1&k=v', IdpLoginValues::withQuery('https://x.nl/a?p=1', ['k' => 'v']));
	}//end testWithQueryPicksTheRightSeparator()

	/**
	 * Only an eHerkenning login carries a branch, and it must be twelve digits.
	 *
	 * @return void
	 */
	public function testBranchIsOnlyReadForEherkenning(): void {
		$this->assertSame('', IdpLoginValues::branchOf('digid', ['branch' => '123456789012']));
		$this->assertSame('', IdpLoginValues::branchOf(TrustLevelMapper::PROVIDER_EHERKENNING, []));
		$this->assertSame(
			'123456789012',
			IdpLoginValues::branchOf(TrustLevelMapper::PROVIDER_EHERKENNING, ['branch' => ' 123456789012 '])
		);
	}//end testBranchIsOnlyReadForEherkenning()

	/**
	 * A branch that is not twelve digits is refused, not dropped.
	 *
	 * @return void
	 */
	public function testAMalformedBranchIsRefused(): void {
		$this->expectException(IdpAssertionException::class);
		$this->expectExceptionMessage('not a vestigingsnummer');

		IdpLoginValues::branchOf(TrustLevelMapper::PROVIDER_EHERKENNING, ['branch' => '12345']);
	}//end testAMalformedBranchIsRefused()
}//end class

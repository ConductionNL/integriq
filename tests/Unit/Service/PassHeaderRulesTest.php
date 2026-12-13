<?php

/**
 * PassHeaderRules tests.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\PassHeaderRules;
use PHPUnit\Framework\TestCase;

/**
 * The header names a connection declaration may pass.
 */
class PassHeaderRulesTest extends TestCase {

	/**
	 * Header names are RFC 9110 tokens in a list.
	 *
	 * @return void
	 */
	public function testHeaderListAcceptsTokensOnly(): void {
		$rules = new PassHeaderRules();

		$this->assertTrue(condition: $rules->isHeaderList(value: ['X-Master-Key-Hash', 'X-Trace_Id']));
		$this->assertTrue(condition: $rules->isHeaderList(value: []));
		$this->assertFalse(condition: $rules->isHeaderList(value: ['X Master']));
		$this->assertFalse(condition: $rules->isHeaderList(value: ['X-Ok:']));
		$this->assertFalse(condition: $rules->isHeaderList(value: [1]));
		$this->assertFalse(condition: $rules->isHeaderList(value: ['a' => 'X-Ok']));
		$this->assertFalse(condition: $rules->isHeaderList(value: 'X-Ok'));
	}//end testHeaderListAcceptsTokensOnly()

	/**
	 * Every credential, session or target header is refused, in any case, named as written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#scenario-a-credential-header-cannot-be-passed
	 */
	public function testForbiddenHeadersAreNamed(): void {
		$errors = (new PassHeaderRules())->errors(
			value: ['X-Master-Key-Hash', 'AUTHORIZATION', 'proxy-authorization', 'Cookie', 'host', 'Host-Override'],
			path: '/connections/2/passHeaders'
		);

		$this->assertSame(
			expected: [
				'/connections/2/passHeaders: may not pass "AUTHORIZATION"',
				'/connections/2/passHeaders: may not pass "proxy-authorization"',
				'/connections/2/passHeaders: may not pass "Cookie"',
				'/connections/2/passHeaders: may not pass "host"',
			],
			actual: $errors
		);
	}//end testForbiddenHeadersAreNamed()

	/**
	 * A value that is not a header list yields no forbidden-header error; its type check reports it.
	 *
	 * @return void
	 */
	public function testANonListYieldsNoErrors(): void {
		$this->assertSame(expected: [], actual: (new PassHeaderRules())->errors(value: 'Authorization', path: '/p'));
	}//end testANonListYieldsNoErrors()
}//end class

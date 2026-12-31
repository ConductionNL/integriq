<?php

/**
 * Unit tests: ReadOnlySource and CallRequestLine decide which calls a read-only source lets out.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\CallRequestLine;
use OCA\Integriq\Service\Call\ReadOnlySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard's decisions, without the call engine.
 */
class ReadOnlySourceTest extends TestCase {

	/**
	 * A read-only source with a declared login.
	 *
	 * @param mixed $allow The source's readOnlyAllow.
	 *
	 * @return ReadOnlySource
	 */
	private function guard(mixed $allow = [['method' => 'post', 'endpoint' => '/v1/session']]): ReadOnlySource {
		return new ReadOnlySource(sourceData: ['readOnly' => true, 'readOnlyAllow' => $allow]);
	}//end guard()

	/**
	 * Absent, null and false leave a source unguarded; anything else guards it (fails closed).
	 *
	 * @return void
	 */
	public function testTheSwitchFailsClosed(): void {
		$this->assertTrue(condition: $this->guard()->applies());
		$this->assertFalse(condition: (new ReadOnlySource(sourceData: []))->applies());
		$this->assertFalse(condition: (new ReadOnlySource(sourceData: ['readOnly' => false]))->applies());
		$this->assertFalse(condition: (new ReadOnlySource(sourceData: ['readOnly' => null]))->applies());
		$this->assertTrue(condition: (new ReadOnlySource(sourceData: ['readOnly' => 'true']))->applies());
		$this->assertTrue(condition: (new ReadOnlySource(sourceData: ['readOnly' => 'false']))->applies());
		$this->assertNull(actual: (new ReadOnlySource(sourceData: []))->refusal(line: new CallRequestLine(method: 'DELETE', endpoint: '/x'), config: []));
	}//end testTheSwitchFailsClosed()

	/**
	 * GET passes; the declared login passes in any case and with a query string.
	 *
	 * @return void
	 */
	public function testReadsAndDeclaredCallsPass(): void {
		$guard = $this->guard();

		$this->assertNull(actual: $guard->refusal(line: new CallRequestLine(method: 'get', endpoint: '/v1/ledger'), config: []));
		$this->assertNull(actual: $guard->refusal(line: new CallRequestLine(method: 'POST', endpoint: '/v1/session?x=1'), config: []));
		$this->assertNull(actual: $guard->refusal(line: new CallRequestLine(method: 'GET', endpoint: '/v1/ledger'), config: ['headers' => 'not a list']));
	}//end testReadsAndDeclaredCallsPass()

	/**
	 * A source whose schema dropped the top-level switch stays guarded by the copy in its configuration.
	 *
	 * @return void
	 */
	public function testTheSwitchInTheConfigurationGuardsTheSource(): void {
		$stored = ['configuration' => ['readOnly' => true, 'readOnlyAllow' => [['method' => 'POST', 'endpoint' => '/v1/session']]]];
		$guard  = new ReadOnlySource(sourceData: $stored);

		$this->assertTrue(condition: $guard->applies());
		$this->assertNull(actual: $guard->refusal(line: new CallRequestLine(method: 'POST', endpoint: '/v1/session'), config: []));
		$this->assertNotNull(actual: $guard->refusal(line: new CallRequestLine(method: 'POST', endpoint: '/v1/mutation'), config: []));
		$this->assertTrue(condition: (new ReadOnlySource(sourceData: ['readOnly' => false, 'configuration' => ['readOnly' => 1]]))->applies());
		$this->assertFalse(condition: (new ReadOnlySource(sourceData: ['configuration' => 'not an object']))->applies());
	}//end testTheSwitchInTheConfigurationGuardsTheSource()

	/**
	 * The top-level declaration wins; the configuration's list is not added to it.
	 *
	 * @return void
	 */
	public function testTheTwoDeclarationsDoNotAddUp(): void {
		$stored = [
			'readOnly'      => true,
			'readOnlyAllow' => [['method' => 'POST', 'endpoint' => '/v1/session']],
			'configuration' => ['readOnlyAllow' => [['method' => 'POST', 'endpoint' => '/v1/mutation']]],
		];

		$refusal = (new ReadOnlySource(sourceData: $stored))->refusal(line: new CallRequestLine(method: 'POST', endpoint: '/v1/mutation'), config: []);
		$this->assertNotNull(actual: $refusal);
	}//end testTheTwoDeclarationsDoNotAddUp()

	/**
	 * Other writes, and a GET with a method-override header, are refused with a reason.
	 *
	 * @return void
	 */
	public function testWritesAndOverridesAreRefused(): void {
		$guard = $this->guard();

		$refusal = $guard->refusal(line: new CallRequestLine(method: 'POST', endpoint: '/v1/mutation#frag'), config: []);
		$this->assertSame(expected: 'Refused: source is read-only; POST /v1/mutation is not one of its declared calls', actual: $refusal);
		$this->assertNotNull(actual: $guard->refusal(line: new CallRequestLine(method: 'DELETE', endpoint: '/v1/session'), config: []));
		$this->assertNotNull(
			actual: $guard->refusal(line: new CallRequestLine(method: 'GET', endpoint: '/v1/ledger'), config: ['headers' => ['X-Method-Override' => 'PUT']])
		);
	}//end testWritesAndOverridesAreRefused()

	/**
	 * Malformed declarations declare nothing.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function malformed(): array {
		return [
			'not a list'      => ['POST /v1/session'],
			'a null entry'    => [[null]],
			'a string entry'  => [['POST /v1/mutation']],
			'no endpoint'     => [[['method' => 'POST']]],
			'empty endpoint'  => [[['method' => 'POST', 'endpoint' => '']]],
			'empty method'    => [[['method' => ' ', 'endpoint' => '/v1/mutation']]],
			'numeric method'  => [[['method' => 1, 'endpoint' => '/v1/mutation']]],
		];
	}//end malformed()

	/**
	 * A malformed declaration never lets a write out.
	 *
	 * @param mixed $allow The malformed readOnlyAllow.
	 *
	 * @return void
	 */
	#[DataProvider('malformed')]
	public function testAMalformedDeclarationAllowsNothing(mixed $allow): void {
		$refusal = $this->guard(allow: $allow)->refusal(line: new CallRequestLine(method: 'POST', endpoint: '/v1/mutation'), config: []);

		$this->assertNotNull(actual: $refusal);
	}//end testAMalformedDeclarationAllowsNothing()

	/**
	 * A line describes and compares itself on method and path only.
	 *
	 * @return void
	 */
	public function testALineComparesMethodAndPath(): void {
		$line = new CallRequestLine(method: ' patch ', endpoint: '/a/b?c=d');

		$this->assertSame(expected: 'PATCH /a/b', actual: $line->describe());
		$this->assertTrue(condition: $line->equals(other: new CallRequestLine(method: 'PATCH', endpoint: '/a/b#x')));
		$this->assertFalse(condition: $line->equals(other: new CallRequestLine(method: 'PATCH', endpoint: '/a/b/')));
		$this->assertFalse(condition: (new CallRequestLine(method: '', endpoint: '/a'))->isComplete());
	}//end testALineComparesMethodAndPath()
}//end class

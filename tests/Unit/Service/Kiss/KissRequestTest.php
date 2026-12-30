<?php

/**
 * Unit tests for KissRequest.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Kiss
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/kiss-kcc-bridge/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

use Error;
use OCA\Integriq\Service\Kiss\KissRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A KissRequest carries the method, path, query and JSON body of one call to the Klantinteracties API, unchanged.
 */
#[CoversClass(KissRequest::class)]
class KissRequestTest extends TestCase {

	/**
	 * A request without a query or a body has an empty query and no body.
	 *
	 * @return void
	 */
	public function testQueryAndBodyAreEmptyByDefault(): void {
		$request = new KissRequest(method: 'GET', path: '/klantcontacten');

		$this->assertSame('GET', $request->method);
		$this->assertSame('/klantcontacten', $request->path);
		$this->assertSame([], $request->query);
		$this->assertNull($request->jsonBody);
	}//end testQueryAndBodyAreEmptyByDefault()

	/**
	 * Every value passed in is read back unchanged.
	 *
	 * @return void
	 */
	public function testItCarriesTheCallItWasGiven(): void {
		$request = new KissRequest(
			method: 'POST',
			path: '/betrokkenen',
			query: ['page' => '2', 'pageSize' => '50'],
			jsonBody: ['partijIdentificator' => ['codeObjecttype' => 'NATP']],
		);

		$this->assertSame('POST', $request->method);
		$this->assertSame('/betrokkenen', $request->path);
		$this->assertSame(['page' => '2', 'pageSize' => '50'], $request->query);
		$this->assertSame(['partijIdentificator' => ['codeObjecttype' => 'NATP']], $request->jsonBody);
	}//end testItCarriesTheCallItWasGiven()

	/**
	 * An empty JSON body is kept as an empty array, not turned into null.
	 *
	 * @return void
	 */
	public function testAnEmptyBodyIsNotNull(): void {
		$request = new KissRequest(method: 'POST', path: '/klantcontacten', jsonBody: []);

		$this->assertSame([], $request->jsonBody);
	}//end testAnEmptyBodyIsNotNull()

	/**
	 * The request is read-only once built.
	 *
	 * @return void
	 */
	public function testTheRequestCannotBeChangedAfterConstruction(): void {
		$request = new KissRequest(method: 'GET', path: '/klantcontacten');

		$this->expectException(Error::class);
		$request->path = '/other';
	}//end testTheRequestCannotBeChangedAfterConstruction()
}//end class

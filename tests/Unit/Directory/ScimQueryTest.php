<?php

/**
 * SCIM list, filter and PATCH parameters are read from the request.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Directory
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Directory;

use OCA\Integriq\Directory\ScimQuery;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Directory\ScimQuery::class)]
class ScimQueryTest extends TestCase {

	/**
	 * A reader over a request carrying these parameters.
	 *
	 * @param array<string,mixed> $params The request parameters.
	 *
	 * @return ScimQuery The reader.
	 */
	private function query(array $params=[]): ScimQuery {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default=null) => ($params[$name] ?? $default)
		);

		return new ScimQuery(request: $request);
	}//end query()

	/**
	 * A missing or blank count takes the default, a number is read, a non-number is refused.
	 *
	 * @return void
	 */
	public function testCountDefaultsReadsAndRefuses(): void {
		$this->assertSame(100, $this->query()->requestedCount());
		$this->assertSame(100, $this->query(['count' => '  '])->requestedCount());
		$this->assertSame(5, $this->query(['count' => '5'])->requestedCount());
		$this->assertSame(-1, $this->query(['count' => '-1'])->requestedCount());
		$this->assertNull($this->query(['count' => 'abc'])->requestedCount());
	}//end testCountDefaultsReadsAndRefuses()

	/**
	 * The start index is at least 1 and unreadable values read as 1.
	 *
	 * @return void
	 */
	public function testStartIndexIsAtLeastOne(): void {
		$this->assertSame(1, $this->query()->requestedStartIndex());
		$this->assertSame(1, $this->query(['startIndex' => '0'])->requestedStartIndex());
		$this->assertSame(1, $this->query(['startIndex' => 'x'])->requestedStartIndex());
		$this->assertSame(7, $this->query(['startIndex' => '7'])->requestedStartIndex());
	}//end testStartIndexIsAtLeastOne()

	/**
	 * Only the exact `eq` form of the named attribute yields a value.
	 *
	 * @return void
	 */
	public function testFilterValueReadsOnlyAnEqOnTheNamedAttribute(): void {
		$this->assertSame('', $this->query()->filterValue(attribute: 'userName'));
		$this->assertSame('jan', $this->query(['filter' => 'userName eq "jan"'])->filterValue(attribute: 'userName'));
		$this->assertSame('', $this->query(['filter' => 'userName eq "jan"'])->filterValue(attribute: 'displayName'));
		$this->assertSame('', $this->query(['filter' => 'userName co "jan"'])->filterValue(attribute: 'userName'));
	}//end testFilterValueReadsOnlyAnEqOnTheNamedAttribute()

	/**
	 * `attributes` keeps the named ones, `excludedAttributes` drops them, id and schemas stay.
	 *
	 * @return void
	 */
	public function testSelectAttributesKeepsOrDrops(): void {
		$resource = ['id' => '1', 'schemas' => ['s'], 'userName' => 'jan', 'emails' => [['value' => 'a']], 'active' => true];

		$this->assertSame($resource, $this->query()->selectAttributes(resource: $resource));
		$this->assertSame(
			['id' => '1', 'schemas' => ['s'], 'emails' => [['value' => 'a']]],
			$this->query(['attributes' => 'urn:x:Emails.value'])->selectAttributes(resource: $resource)
		);
		$this->assertSame(
			['id' => '1', 'schemas' => ['s'], 'userName' => 'jan', 'active' => true],
			$this->query(['excludedAttributes' => 'emails'])->selectAttributes(resource: $resource)
		);
		$this->assertSame(['username'], $this->query(['attributes' => 'userName,, USERNAME'])->attributeList(param: 'attributes'));
	}//end testSelectAttributesKeepsOrDrops()

	/**
	 * A PATCH body with Operations is flattened; one without is returned as it came.
	 *
	 * @return void
	 */
	public function testNormalisePatchFlattensOperations(): void {
		$query = $this->query();

		$this->assertSame(['a' => 1], $query->normalisePatch(body: ['a' => 1]));
		$this->assertSame(
			['x' => 1, 'active' => false],
			$query->normalisePatch(
				body: [
					'Operations' => [
						'skip',
						['value' => ['x' => 1]],
						['path' => 'active', 'value' => false],
						['value' => 'ignored'],
					],
				]
			)
		);
	}//end testNormalisePatchFlattensOperations()
}//end class

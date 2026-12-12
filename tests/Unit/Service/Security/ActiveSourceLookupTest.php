<?php

/**
 * Tests for ActiveSourceLookup: the enabled-source search and the raw re-read of the first match.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/rod-adapter/spec.md#requirement-req-004-push-endpoint-and-signed-retour-receiver
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\ActiveSourceLookup;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Locating the first enabled source of one adapter type.
 */
#[CoversClass(ActiveSourceLookup::class)]
class ActiveSourceLookupTest extends TestCase {

	/**
	 * Object service mock.
	 *
	 * @var OrObjectService&MockObject
	 */
	private OrObjectService&MockObject $objectService;

	/**
	 * Raw source resolver mock.
	 *
	 * @var RawSourceResolver&MockObject
	 */
	private RawSourceResolver&MockObject $resolver;

	/**
	 * Set up the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(originalClassName: OrObjectService::class);
		$this->resolver = $this->createMock(originalClassName: RawSourceResolver::class);

	}//end setUp()

	/**
	 * The lookup under test.
	 *
	 * @return ActiveSourceLookup
	 */
	private function lookup(): ActiveSourceLookup {
		return new ActiveSourceLookup(objectService: $this->objectService, rawSourceResolver: $this->resolver);

	}//end lookup()

	/**
	 * The search filters on the integriq source schema, the type and isEnabled, with the given limit.
	 *
	 * @return void
	 */
	public function testEnabledQueryFiltersOnTypeAndEnabled(): void {
		self::assertSame(
			expected: [
				'filters' => ['register' => 'integriq', 'schema' => 'source', 'type' => 'rod', 'isEnabled' => true],
				'limit' => 5,
			],
			actual: ActiveSourceLookup::enabledQuery(sourceType: 'rod', limit: 5)
		);

	}//end testEnabledQueryFiltersOnTypeAndEnabled()

	/**
	 * Paginated and plain answers yield their rows; anything else yields none.
	 *
	 * @return void
	 */
	public function testResultsOfReadsPaginatedAndPlainAnswers(): void {
		self::assertSame(expected: ['a'], actual: ActiveSourceLookup::resultsOf(matches: ['results' => ['a'], 'total' => 1]));
		self::assertSame(expected: ['a', 'b'], actual: ActiveSourceLookup::resultsOf(matches: ['a', 'b']));
		self::assertSame(expected: [], actual: ActiveSourceLookup::resultsOf(matches: null));
		self::assertSame(expected: [], actual: ActiveSourceLookup::resultsOf(matches: ['results' => 'broken']));

	}//end testResultsOfReadsPaginatedAndPlainAnswers()

	/**
	 * The first enabled source is re-read raw.
	 *
	 * @return void
	 */
	public function testFirstReturnsTheRawFirstMatch(): void {
		$rendered = new ObjectEntity();
		$raw = new ObjectEntity();
		$this->objectService->expects(self::once())
			->method('findAll')
			->with(ActiveSourceLookup::enabledQuery(sourceType: 'rod', limit: 1))
			->willReturn(['results' => [$rendered], 'total' => 1]);
		$this->resolver->expects(self::once())->method('resolveRaw')->with($rendered)->willReturn($raw);

		self::assertSame(expected: $raw, actual: $this->lookup()->first(sourceType: 'rod'));

	}//end testFirstReturnsTheRawFirstMatch()

	/**
	 * Without an enabled source there is nothing to re-read.
	 *
	 * @return void
	 */
	public function testFirstIsNullWithoutAMatch(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->resolver->expects(self::never())->method('resolveRaw');

		self::assertNull(actual: $this->lookup()->first(sourceType: 'rod'));

	}//end testFirstIsNullWithoutAMatch()
}//end class

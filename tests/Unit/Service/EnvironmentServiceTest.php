<?php

/**
 * Unit tests for EnvironmentService (environments-and-promotion).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#requirement-named-environments-are-openregister-objects-that-wrap-an-existing-source-for-connectivity-req-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Integriq\Service\EnvironmentService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Tests environment CRUD + sourceRef existence validation.
 */
class EnvironmentServiceTest extends TestCase {
	/**
	 * @var \OCA\OpenRegister\Service\ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var EnvironmentService
	 */
	private EnvironmentService $service;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->service = new EnvironmentService($this->orObjectService);
	}//end setUp()

	/**
	 * REQ-001 scenario 1 — creating an environment with a valid sourceRef
	 * (an existing Source object) succeeds and no new credential material is
	 * stored on the environment object itself.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/environments-and-promotion/spec.md#scenario-creating-an-environment-requires-an-existing-source-reference
	 */
	public function testCreateSucceedsWithResolvableSourceRef(): void {
		$sourceEntity = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Acceptance API'], 'source-uuid');
		$this->orObjectService->method('find')->willReturn($sourceEntity);

		$created = ObjectServiceMockBuilder::objectEntity(
			$this,
			['name' => 'Acceptance', 'slug' => 'acceptance', 'role' => 'target', 'sourceRef' => 'source-uuid'],
			'env-uuid'
		);
		$this->orObjectService->expects($this->once())
			->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
					'object' => ['name' => 'Acceptance', 'slug' => 'acceptance', 'role' => 'target', 'sourceRef' => 'source-uuid'],
					'register' => 'integriq',
					'schema' => 'environment',
				]))
			->willReturn($created);

		$result = $this->service->create(['name' => 'Acceptance', 'slug' => 'acceptance', 'role' => 'target', 'sourceRef' => 'source-uuid']);

		$this->assertSame('env-uuid', $result->getUuid());
		$data = $result->getObject();
		$this->assertArrayNotHasKey('apikey', $data);
		$this->assertArrayNotHasKey('credentialRef', $data);
	}//end testCreateSucceedsWithResolvableSourceRef()

	/**
	 * Creating an environment without a sourceRef is rejected before any write.
	 *
	 * @return void
	 */
	public function testCreateRejectsMissingSourceRef(): void {
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->expectException(InvalidArgumentException::class);

		$this->service->create(['name' => 'Acceptance', 'slug' => 'acceptance']);
	}//end testCreateRejectsMissingSourceRef()

	/**
	 * Creating an environment whose sourceRef does not resolve to an
	 * existing Source is rejected before any write.
	 *
	 * @return void
	 */
	public function testCreateRejectsUnresolvableSourceRef(): void {
		$this->orObjectService->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not found'));
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessageMatches('/does not resolve/');

		$this->service->create(['name' => 'Acceptance', 'slug' => 'acceptance', 'sourceRef' => 'missing-uuid']);
	}//end testCreateRejectsUnresolvableSourceRef()

	/**
	 * findBySlug returns null when no environment has the given slug.
	 *
	 * @return void
	 */
	public function testFindBySlugReturnsNullWhenAbsent(): void {
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$this->assertNull($this->service->findBySlug('nonexistent'));
	}//end testFindBySlugReturnsNullWhenAbsent()

	/**
	 * resolveSource returns null (not an exception) when the referenced
	 * Source no longer exists, so callers can surface an actionable error.
	 *
	 * @return void
	 */
	public function testResolveSourceReturnsNullWhenDangling(): void {
		$this->orObjectService->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('not found'));

		$this->assertNull($this->service->resolveSource('dangling-uuid'));
	}//end testResolveSourceReturnsNullWhenDangling()

	/**
	 * list() asks for the environment schema and keeps only object entities.
	 *
	 * @return void
	 */
	public function testListReturnsOnlyEnvironmentObjects(): void {
		$test = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'test'], 'env-test');
		$prod = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'prod'], 'env-prod');
		$this->orObjectService->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'environment']])
			->willReturn(['results' => ['skip' => $test, 'garbage' => ['slug' => 'raw'], 'last' => $prod], 'total' => 3]);

		$this->assertSame([$test, $prod], $this->service->list());
	}//end testListReturnsOnlyEnvironmentObjects()

	/**
	 * list() also reads a bare list without a `results` key.
	 *
	 * @return void
	 */
	public function testListReadsABareList(): void {
		$test = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'test'], 'env-test');
		$this->orObjectService->method('findAll')->willReturn([$test]);

		$this->assertSame([$test], $this->service->list());
	}//end testListReadsABareList()

	/**
	 * findBySlug() filters on the slug and returns the first object entity it finds.
	 *
	 * @return void
	 */
	public function testFindBySlugReturnsTheFirstObject(): void {
		$env = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'acceptance'], 'env-acc');
		$this->orObjectService->expects($this->once())->method('findAll')
			->with(
				[
					'filters' => [
						'register' => 'integriq',
						'schema' => 'environment',
						'slug' => 'acceptance',
					],
				]
			)
			->willReturn(['results' => [['not' => 'an entity'], $env]]);

		$this->assertSame($env, $this->service->findBySlug('acceptance'));
	}//end testFindBySlugReturnsTheFirstObject()
}//end class

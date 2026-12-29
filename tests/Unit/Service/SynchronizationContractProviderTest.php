<?php

/**
 * Unit tests for SynchronizationContractProvider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Integration\SynchronizationContractProvider;
use OCA\Integriq\Service\Integration\WriteBackConflictReader;
use OCA\Integriq\Service\Synchronization\SyncedPairIndex;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService;
use OCA\OpenRegister\Kernel\Contracts\ObjectRef;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the pluggable integration registry SyncContract provider (OR cutover).
 */
class SynchronizationContractProviderTest extends TestCase {

	/**
	 * @var SynchronizationContractProvider
	 */
	private SynchronizationContractProvider $provider;

	/**
	 * @var ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var IAppConfig|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $appConfig;

	/**
	 * @var IL10N|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $l10n;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->l10n = $this->createMock(IL10N::class);

		// Default IL10N: return the key as-is so assertions can be string-based.
		$this->l10n->method('t')->willReturnCallback(static fn (string $key) => $key);

		// Default: storage_migrated = 'false' (provider disabled).
		$this->appConfig->method('getAppValueString')
			->willReturn('false');

		$this->provider = new SynchronizationContractProvider(
			$this->objectService,
			$this->appConfig,
			$this->l10n,
			new WriteBackConflictReader($this->objectService),
		);
	}//end setUp()

	/**
	 * Test that the constructor instantiates SynchronizationContractProvider.
	 *
	 * @return void
	 */
	public function testConstructorWiresDependencies(): void {
		$this->assertInstanceOf(SynchronizationContractProvider::class, $this->provider);
	}//end testConstructorWiresDependencies()

	/**
	 * Test that getId returns the expected string identifier.
	 *
	 * @return void
	 */
	public function testGetIdReturnsExpectedIdentifier(): void {
		$this->assertSame('sync-contract', $this->provider->getId());
	}//end testGetIdReturnsExpectedIdentifier()

	/**
	 * Test that list returns an empty array when the provider is disabled.
	 *
	 * @return void
	 */
	public function testListReturnsEmptyArrayWhenDisabled(): void {
		// Arrange — provider disabled (storage_migrated != 'true')
		$this->appConfig->method('getAppValueString')->willReturn('false');

		// OR findAll must NOT be called
		$this->objectService->expects($this->never())->method('findAll');

		// Act
		$result = $this->provider->list(new ObjectRef(register: 'some-register', schema: 'some-schema', id: 'obj-uuid-1'));

		// Assert
		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}//end testListReturnsEmptyArrayWhenDisabled()

	/**
	 * Test that list queries OR with targetId filter when enabled.
	 *
	 * The impl calls `$this->objectService->setRegister(...)->setSchema(...)->findAll(...)`.
	 * PHPUnit's auto-stubbing does NOT return $this for chainable setters with a
	 * `: static` return type — it produces a fresh mock per call — so the test
	 * must explicitly wire setRegister/setSchema to returnSelf, otherwise the
	 * configured findAll() never fires and the result is an empty array.
	 *
	 * @return void
	 */
	public function testListQueriesORWithTargetIdWhenEnabled(): void {
		// Arrange — provider enabled
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getAppValueString')->willReturn('true');

		$contractEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'synchronizationId' => 'sync-uuid',
				'originId' => 'origin-1',
				'originHash' => 'abc123',
				'targetLastAction' => 'update',
				'targetLastSynced' => '2024-01-01T00:00:00Z',
				'sourceLastChecked' => '2024-01-01T00:00:00Z',
			],
			'contract-uuid-1'
		);

		$this->objectService = ObjectServiceMockBuilder::make($this);

		// The impl chains setRegister(...)->setSchema(...)->findAll(...).
		// PHPUnit does not auto-returnSelf these mocks; wire it explicitly.
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();

		// The first query finds the contracts by target id; the second reads
		// the write-back synchronizations for a refused change (design D4).
		$configs = [];
		$this->objectService->expects($this->exactly(2))
			->method('findAll')
			->willReturnCallback(
				static function (array $config) use (&$configs, $contractEntity): array {
					$configs[] = $config;
					return count($configs) === 1 ? ['results' => [$contractEntity], 'total' => 1] : ['results' => [], 'total' => 0];
				}
			);

		$provider = new SynchronizationContractProvider(
			$this->objectService,
			$this->appConfig,
			$this->l10n,
			new WriteBackConflictReader($this->objectService),
		);

		// Act
		$result = $provider->list(new ObjectRef(register: 'reg', schema: 'schema', id: 'obj-uuid-2'));

		// Assert
		$this->assertCount(1, $result);
		$this->assertSame('contract-uuid-1', $result[0]['id']);
		$this->assertSame('sync-uuid', $result[0]['synchronizationId']);
		$this->assertSame('obj-uuid-2', ($configs[0]['filters']['targetId'] ?? ''));
		$this->assertFalse($result[0]['writeBackConflict']);
	}//end testListQueriesORWithTargetIdWhenEnabled()

	/**
	 * Test that list degrades to an empty array (not a 500) when the OR query
	 * throws — e.g. the `synchronization_contract` schema is declared in the
	 * register JSON but not yet mapped into the `openconnector` register on this
	 * instance (a lagging/forced-import state, openregister#2075). This leaf
	 * loads on every page and is queried from every app's OR sidebar, so a
	 * throw here must not surface as a fleet-wide 500 (AD-23 resilience).
	 *
	 * @return void
	 */
	public function testListReturnsEmptyArrayWhenQueryThrows(): void {
		// Arrange — provider enabled, but the OR query throws (unmapped schema).
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getAppValueString')->willReturn('true');

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->objectService->method('findAll')
			->willThrowException(new \RuntimeException('schema synchronization_contract not found in register openconnector'));

		$provider = new SynchronizationContractProvider(
			$this->objectService,
			$this->appConfig,
			$this->l10n,
			new WriteBackConflictReader($this->objectService),
		);

		// Act
		$result = $provider->list(new ObjectRef(register: 'reg', schema: 'schema', id: 'obj-uuid-err'));

		// Assert — empty array, no exception propagated (endpoint stays 200).
		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}//end testListReturnsEmptyArrayWhenQueryThrows()

	/**
	 * Test that health returns unavailable when provider is disabled.
	 *
	 * @return void
	 */
	public function testHealthReturnsUnavailableWhenDisabled(): void {
		// Arrange — disabled (storage_migrated = 'false')
		$health = $this->provider->health();

		// Assert
		$this->assertSame('unavailable', $health['status']);
	}//end testHealthReturnsUnavailableWhenDisabled()

	/**
	 * Test that health returns ok when provider is enabled.
	 *
	 * @return void
	 */
	public function testHealthReturnsOkWhenEnabled(): void {
		// Arrange — enabled
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturn('true');

		$provider = new SynchronizationContractProvider(
			$this->objectService,
			$appConfig,
			$this->l10n,
			new WriteBackConflictReader($this->objectService),
		);

		// Act
		$health = $provider->health();

		// Assert
		$this->assertSame('ok', $health['status']);
	}//end testHealthReturnsOkWhenEnabled()

	/**
	 * An object in a pair no synchronization writes to has no contracts: no query, even when enabled.
	 *
	 * @return void
	 */
	public function testListSkipsTheQueryForAPairNoSynchronizationWritesTo(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturn('true');
		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->objectService->expects($this->never())->method('findAll');

		$pairs = $this->createMock(SyncedPairIndex::class);
		$pairs->expects($this->once())->method('mayOwn')->with('reg', 'schema')->willReturn(false);

		$provider = new SynchronizationContractProvider(
			$this->objectService,
			$appConfig,
			$this->l10n,
			new WriteBackConflictReader($this->objectService),
			$pairs,
		);

		$this->assertSame([], $provider->list(new ObjectRef(register: 'reg', schema: 'schema', id: 'obj-uuid-3')));
	}//end testListSkipsTheQueryForAPairNoSynchronizationWritesTo()

	/**
	 * An object in a pair a synchronization writes to is still looked up.
	 *
	 * @return void
	 */
	public function testListStillQueriesForAPairASynchronizationWritesTo(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturn('true');
		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->objectService->method('setRegister')->willReturnSelf();
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->objectService->expects($this->atLeastOnce())->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$pairs = $this->createMock(SyncedPairIndex::class);
		$pairs->method('mayOwn')->willReturn(true);

		$provider = new SynchronizationContractProvider(
			$this->objectService,
			$appConfig,
			$this->l10n,
			new WriteBackConflictReader($this->objectService),
			$pairs,
		);

		$this->assertSame([], $provider->list(new ObjectRef(register: 'reg', schema: 'schema', id: 'obj-uuid-4')));
	}//end testListStillQueriesForAPairASynchronizationWritesTo()
}//end class

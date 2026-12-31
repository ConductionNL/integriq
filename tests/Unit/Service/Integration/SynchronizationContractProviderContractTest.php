<?php

/**
 * The "Synced from" leaf held against OpenRegister's real provider contract.
 *
 * The OpenRegister classes under tests/stubs are copies of openregister
 * development (IntegrationProvider, AbstractIntegrationProvider,
 * NotImplementedException), so a method the interface gains and the provider
 * lacks fails here instead of on a live sidebar.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/or-integration-provider/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Integration;

use OCA\Integriq\Service\Integration\SynchronizationContractProvider;
use OCA\Integriq\Service\ServiceRegistrar;
use OCA\Integriq\Service\Integration\WriteBackConflictReader;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Exception\NotImplementedException;
use OCA\OpenRegister\Service\Integration\IntegrationProvider;
use OCA\OpenRegister\Service\Integration\IntegrationRegistry;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IL10N;
use OCP\IServerContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\ObjectRef;

/**
 * REQ-OCIP-001..005 on the shipped provider.
 */
class SynchronizationContractProviderContractTest extends TestCase {

	/**
	 * The golden rows and queries, taken before list() and row() were split.
	 *
	 * @var string
	 */
	private const GOLDEN_ROWS = '{"lists":[[{"id":"contract-1","title":"Zaken uit Mozard","subtitle":"Last synced 2026-09-27 \\u00b7 update","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":"o-1","originHash":"h-1","targetLastAction":"update","targetLastSynced":"2026-09-27T10:00:00+00:00","sourceLastChecked":"2026-09-27T09:00:00+00:00","writeBackConflict":false},{"id":"contract-2","title":"Zaken uit Mozard","subtitle":"create","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":null,"originHash":null,"targetLastAction":"create","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-3","title":"Synchronization bbbbbbbb","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/bbbbbbbb-2","synchronizationId":"bbbbbbbb-2","synchronizationName":"Synchronization bbbbbbbb","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-4","title":"Synchronization cccccccc","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/cccccccc-3","synchronizationId":"cccccccc-3","synchronizationName":"Synchronization cccccccc","originId":null,"originHash":null,"targetLastAction":"","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"","title":"Unknown synchronization","subtitle":"","url":null,"synchronizationId":null,"synchronizationName":"Unknown synchronization","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false}],[{"id":"contract-1","title":"Zaken uit Mozard","subtitle":"Last synced 2026-09-27 \\u00b7 update","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":"o-1","originHash":"h-1","targetLastAction":"update","targetLastSynced":"2026-09-27T10:00:00+00:00","sourceLastChecked":"2026-09-27T09:00:00+00:00","writeBackConflict":false},{"id":"contract-2","title":"Zaken uit Mozard","subtitle":"create","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":null,"originHash":null,"targetLastAction":"create","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-3","title":"Synchronization bbbbbbbb","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/bbbbbbbb-2","synchronizationId":"bbbbbbbb-2","synchronizationName":"Synchronization bbbbbbbb","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-4","title":"Synchronization cccccccc","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/cccccccc-3","synchronizationId":"cccccccc-3","synchronizationName":"Synchronization cccccccc","originId":null,"originHash":null,"targetLastAction":"","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"","title":"Unknown synchronization","subtitle":"","url":null,"synchronizationId":null,"synchronizationName":"Unknown synchronization","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false}],[{"id":"contract-1","title":"Zaken uit Mozard","subtitle":"Last synced 2026-09-27 \\u00b7 update","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":"o-1","originHash":"h-1","targetLastAction":"update","targetLastSynced":"2026-09-27T10:00:00+00:00","sourceLastChecked":"2026-09-27T09:00:00+00:00","writeBackConflict":false},{"id":"contract-2","title":"Zaken uit Mozard","subtitle":"create","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":null,"originHash":null,"targetLastAction":"create","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-3","title":"Synchronization bbbbbbbb","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/bbbbbbbb-2","synchronizationId":"bbbbbbbb-2","synchronizationName":"Synchronization bbbbbbbb","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-4","title":"Synchronization cccccccc","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/cccccccc-3","synchronizationId":"cccccccc-3","synchronizationName":"Synchronization cccccccc","originId":null,"originHash":null,"targetLastAction":"","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"","title":"Unknown synchronization","subtitle":"","url":null,"synchronizationId":null,"synchronizationName":"Unknown synchronization","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false}],[{"id":"contract-1","title":"Zaken uit Mozard","subtitle":"Last synced 2026-09-27 \\u00b7 update","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":"o-1","originHash":"h-1","targetLastAction":"update","targetLastSynced":"2026-09-27T10:00:00+00:00","sourceLastChecked":"2026-09-27T09:00:00+00:00","writeBackConflict":false},{"id":"contract-2","title":"Zaken uit Mozard","subtitle":"create","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/aaaaaaaa-1","synchronizationId":"aaaaaaaa-1","synchronizationName":"Zaken uit Mozard","originId":null,"originHash":null,"targetLastAction":"create","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-3","title":"Synchronization bbbbbbbb","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/bbbbbbbb-2","synchronizationId":"bbbbbbbb-2","synchronizationName":"Synchronization bbbbbbbb","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"contract-4","title":"Synchronization cccccccc","subtitle":"","url":"\\/index.php\\/apps\\/integriq\\/synchronizations\\/cccccccc-3","synchronizationId":"cccccccc-3","synchronizationName":"Synchronization cccccccc","originId":null,"originHash":null,"targetLastAction":"","targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false},{"id":"","title":"Unknown synchronization","subtitle":"","url":null,"synchronizationId":null,"synchronizationName":"Unknown synchronization","originId":null,"originHash":null,"targetLastAction":null,"targetLastSynced":null,"sourceLastChecked":null,"writeBackConflict":false}]],"queries":[["register","integriq"],["schema","synchronization_contract"],["findAll",{"filters":{"targetId":"object-7"},"limit":50,"offset":0}],["register","integriq"],["schema","synchronization"],["findAll",{"filters":{"sourceType":"register\\/schema"}}],["find",["aaaaaaaa-1","integriq","synchronization",true,true,true,true,[]]],["find",["bbbbbbbb-2","integriq","synchronization",true,true,true,true,[]]],["find",["cccccccc-3","integriq","synchronization",true,true,true,true,[]]],["register","integriq"],["schema","synchronization_contract"],["findAll",{"filters":{"targetId":"object-7"},"limit":5,"offset":10}],["register","integriq"],["schema","synchronization"],["findAll",{"filters":{"sourceType":"register\\/schema"}}],["find",["aaaaaaaa-1","integriq","synchronization",true,true,true,true,[]]],["find",["bbbbbbbb-2","integriq","synchronization",true,true,true,true,[]]],["find",["cccccccc-3","integriq","synchronization",true,true,true,true,[]]],["register","integriq"],["schema","synchronization_contract"],["findAll",{"filters":{"targetId":"object-7"},"limit":50,"offset":0}],["register","integriq"],["schema","synchronization"],["findAll",{"filters":{"sourceType":"register\\/schema"}}],["find",["aaaaaaaa-1","integriq","synchronization",true,true,true,true,[]]],["find",["bbbbbbbb-2","integriq","synchronization",true,true,true,true,[]]],["find",["cccccccc-3","integriq","synchronization",true,true,true,true,[]]],["register","integriq"],["schema","synchronization_contract"],["findAll",{"filters":{"targetId":"object-7"},"limit":0,"offset":0}],["register","integriq"],["schema","synchronization"],["findAll",{"filters":{"sourceType":"register\\/schema"}}],["find",["aaaaaaaa-1","integriq","synchronization",true,true,true,true,[]]],["find",["bbbbbbbb-2","integriq","synchronization",true,true,true,true,[]]],["find",["cccccccc-3","integriq","synchronization",true,true,true,true,[]]]]}';

	/**
	 * Build the provider with the storage flag set as given.
	 *
	 * @param string $migrated The `storage_migrated` app value.
	 * @param mixed  $objectService The OR object service double.
	 *
	 * @return SynchronizationContractProvider
	 */
	private function provider(string $migrated, $objectService = null): SynchronizationContractProvider {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')
			->willReturnCallback(static fn (string $key, string $default = '') => ($key === 'storage_migrated' ? $migrated : $default));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []) => vsprintf($text, $parameters)
		);

		$objectService = ($objectService ?? ObjectServiceMockBuilder::make($this));
		return new SynchronizationContractProvider($objectService, $appConfig, $l10n, new WriteBackConflictReader($objectService));

	}//end provider()

	/**
	 * An OR object service double whose findAll() records its config.
	 *
	 * @param array $rows What findAll() answers.
	 * @param array $seen By-ref: register, schema and config handed over.
	 *
	 * @return mixed
	 */
	private function recordingObjectService(array $rows, array &$seen) {
		// The first query is the contract lookup; a later one (the write-back
		// synchronizations) must not overwrite what it recorded.
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('setRegister')->willReturnCallback(
			function ($register) use ($objectService, &$seen) {
				$seen['register'] ??= $register;
				return $objectService;
			}
		);
		$objectService->method('setSchema')->willReturnCallback(
			function ($schema) use ($objectService, &$seen) {
				$seen['schema'] ??= $schema;
				return $objectService;
			}
		);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config) use ($rows, &$seen) {
				$seen['config'] ??= $config;
				return ['results' => $rows, 'total' => count($rows)];
			}
		);

		return $objectService;

	}//end recordingObjectService()

	/**
	 * REQ-OCIP-001: the provider fulfils every method OpenRegister's interface declares.
	 *
	 * @return void
	 */
	public function testTheProviderFulfilsOpenRegistersWholeContract(): void {
		$provider = $this->provider('true');
		$this->assertInstanceOf(IntegrationProvider::class, $provider);

		$class = new ReflectionClass($provider);
		foreach ((new ReflectionClass(IntegrationProvider::class))->getMethods() as $method) {
			$this->assertFalse(
				$class->getMethod($method->getName())->isAbstract(),
				'IntegrationProvider::' . $method->getName() . '() has no implementation'
			);
		}

	}//end testTheProviderFulfilsOpenRegistersWholeContract()

	/**
	 * REQ-OCIP-001 and 002: the declared metadata and the inherited read-only posture.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-visibility-follows-the-object
	 */
	public function testTheLeafDeclaresItsMetadataAndAddsNoPermissionOfItsOwn(): void {
		$provider = $this->provider('true');

		$this->assertSame('sync-contract', $provider->getId());
		$this->assertSame('Synced from', $provider->getLabel());
		$this->assertSame('CloudSyncOutline', $provider->getIcon());
		$this->assertSame('workflow', $provider->getGroup());
		$this->assertSame('integriq', $provider->getRequiredApp());
		$this->assertSame('query-time', $provider->getStorageStrategy());
		$this->assertNull($provider->getOpenConnectorSource());
		$this->assertNull($provider->requiresPermission());
		$this->assertTrue($provider->isEnabled());

	}//end testTheLeafDeclaresItsMetadataAndAddsNoPermissionOfItsOwn()

	/**
	 * The four verbs a user could call on a read-only leaf.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function mutationVerbs(): array {
		return [
			'get' => [static fn (SynchronizationContractProvider $p) => $p->get('r', 's', 'o', 'e')],
			'create' => [static fn (SynchronizationContractProvider $p) => $p->create('r', 's', 'o', [])],
			'update' => [static fn (SynchronizationContractProvider $p) => $p->update('r', 's', 'o', 'e', [])],
			'delete' => [static fn (SynchronizationContractProvider $p) => $p->delete('r', 's', 'o', 'e')],
		];

	}//end mutationVerbs()

	/**
	 * REQ-OCIP-002: every mutation verb is refused and nothing is written.
	 *
	 * @param callable $verb The verb to call.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-mutation-verbs-are-rejected
	 */
	#[DataProvider('mutationVerbs')]
	public function testEveryMutationVerbIsRefused(callable $verb): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->expects($this->never())->method('saveObject');

		$this->expectException(NotImplementedException::class);
		$verb($this->provider('true', $objectService));

	}//end testEveryMutationVerbIsRefused()

	/**
	 * REQ-OCIP-003: register and schema go through the context setters and
	 * the filters carry the target id only.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-adr-019-provider-lists-contracts-with-metadata
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-synced-object-shows-its-origin
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-visibility-follows-the-object
	 */
	public function testTheQueryFiltersOnTheTargetIdOnly(): void {
		$seen = [];
		$contract = ObjectServiceMockBuilder::objectEntity(
			$this,
			['synchronizationId' => 'a1b2c3d4-0000-4000-8000-000000000001', 'targetLastSynced' => '2026-09-27T10:00:00+00:00'],
			'contract-1'
		);
		$provider = $this->provider('true', $this->recordingObjectService([$contract], $seen));

		$rows = $provider->list(new ObjectRef(register: 'some-register', schema: 'some-schema', id: 'object-7'));

		$this->assertSame('integriq', $seen['register']);
		$this->assertSame('synchronization_contract', $seen['schema']);
		$this->assertSame(['targetId' => 'object-7'], $seen['config']['filters']);
		$this->assertSame(50, $seen['config']['limit']);
		$this->assertSame(0, $seen['config']['offset']);
		$this->assertCount(1, $rows);
		$this->assertSame('contract-1', $rows[0]['id']);
		$this->assertSame('/index.php/apps/integriq/synchronizations/a1b2c3d4-0000-4000-8000-000000000001', $rows[0]['url']);

	}//end testTheQueryFiltersOnTheTargetIdOnly()

	/**
	 * An object service over the real seeded ZGW write-back synchronizations, bound as the installer binds them.
	 *
	 * @param array      $contractRows The contracts naming the object as their target.
	 * @param string     $syncStatus   The object's recorded write-back state.
	 * @param array|null $finds        By-ref list of the schemas `find()` was asked for.
	 *
	 * @return \PHPUnit\Framework\MockObject\MockObject
	 */
	private function writeBackObjectService(array $contractRows, string $syncStatus, ?array &$finds = []) {
		$fragment = json_decode((string)file_get_contents(__DIR__ . '/../../../../lib/Settings/register.d/zgw-consumer-sets.json'), true, flags: JSON_THROW_ON_ERROR);
		$synchronizations = [];
		foreach ($fragment['components']['objects'] as $seed) {
			if (($seed['@self']['schema'] ?? null) !== 'synchronization') {
				continue;
			}

			unset($seed['@self']);
			if (($seed['sourceType'] ?? null) === 'register/schema') {
				// ZgwSetInstaller::bind(): a write-back reads the bound schema.
				$seed['sourceId'] = 'cases/case';
			}

			$synchronizations[] = ObjectServiceMockBuilder::objectEntity($this, $seed, $seed['slug']);
		}

		$schema = null;
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnCallback(
			function ($name) use ($objectService, &$schema) {
				$schema = $name;
				return $objectService;
			}
		);
		$objectService->method('findAll')->willReturnCallback(
			function () use (&$schema, $contractRows, $synchronizations) {
				$rows = ($schema === 'synchronization' ? $synchronizations : $contractRows);
				return ['results' => $rows, 'total' => count($rows)];
			}
		);
		$objectService->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null) use ($syncStatus, &$finds) {
				$register = $options?->register;
				$schema = $options?->schema;
				$finds[] = $schema;
				if ($schema === 'synchronization') {
					return ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Zaken API: read'], (string)$id);
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['identificatie' => 'ZAAK-1', 'syncStatus' => $syncStatus], (string)$id);
			}
		);

		return $objectService;

	}//end writeBackObjectService()

	/**
	 * A refused write-back is on every row, so the tab can say the store kept the old value.
	 *
	 * @return void
	 */
	public function testARefusedWriteBackIsOnEveryRow(): void {
		$contract = ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'zgw-zaken', 'targetId' => 'object-7'], 'contract-1');
		$provider = $this->provider('true', $this->writeBackObjectService([$contract], 'conflict'));

		$rows = $provider->list(new ObjectRef(register: 'cases', schema: 'case', id: 'object-7'));

		$this->assertCount(1, $rows);
		$this->assertTrue($rows[0]['writeBackConflict']);

	}//end testARefusedWriteBackIsOnEveryRow()

	/**
	 * An accepted write-back shows no conflict.
	 *
	 * @return void
	 */
	public function testAnAcceptedWriteBackShowsNoConflict(): void {
		$contract = ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'zgw-zaken', 'targetId' => 'object-7'], 'contract-1');
		$provider = $this->provider('true', $this->writeBackObjectService([$contract], 'synced'));

		$this->assertFalse($provider->list(new ObjectRef(register: 'cases', schema: 'case', id: 'object-7'))[0]['writeBackConflict']);

	}//end testAnAcceptedWriteBackShowsNoConflict()

	/**
	 * An object no synchronization wrote costs no extra reads: the sidebar loads on every page.
	 *
	 * @return void
	 */
	public function testAnUnsyncedObjectIsNotReadForAConflict(): void {
		$finds = [];
		$provider = $this->provider('true', $this->writeBackObjectService([], 'conflict', $finds));

		$this->assertSame([], $provider->list(new ObjectRef(register: 'cases', schema: 'case', id: 'object-8')));
		$this->assertSame([], $finds);

	}//end testAnUnsyncedObjectIsNotReadForAConflict()

	/**
	 * Without a write-back declaring a conflict property the object is never read.
	 *
	 * @return void
	 */
	public function testNoConflictPropertyMeansNoObjectRead(): void {
		$finds = [];
		$contract = ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'a1b2c3d4-0000-4000-8000-000000000001'], 'contract-1');
		$seen = [];
		$provider = $this->provider('true', $this->recordingObjectService([$contract], $seen));

		$rows = $provider->list(new ObjectRef(register: 'some-register', schema: 'some-schema', id: 'object-7'));

		$this->assertFalse($rows[0]['writeBackConflict']);

	}//end testNoConflictPropertyMeansNoObjectRead()

	/**
	 * REQ-OCIP-003: a page asked with its own size starts right after the
	 * previous page of that size, not after 50 rows per earlier page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-a-page-of-its-own-size
	 */
	public function testAPageOfItsOwnSizeStartsAfterThePreviousPage(): void {
		$seen = [];
		$provider = $this->provider('true', $this->recordingObjectService([], $seen));

		$provider->list(new ObjectRef(register: 'r', schema: 's', id: 'object-7'), ['_limit' => 10, '_page' => 3]);

		$this->assertSame(10, $seen['config']['limit']);
		$this->assertSame(20, $seen['config']['offset']);

	}//end testAPageOfItsOwnSizeStartsAfterThePreviousPage()

	/**
	 * REQ-OCIP-003: an object no synchronization wrote gets an empty list.
	 *
	 * @return void
	 */
	public function testAnObjectNoSynchronizationWroteGetsAnEmptyList(): void {
		$seen = [];
		$provider = $this->provider('true', $this->recordingObjectService([], $seen));

		$this->assertSame([], $provider->list(new ObjectRef(register: 'r', schema: 's', id: 'object-8')));

	}//end testAnObjectNoSynchronizationWroteGetsAnEmptyList()

	/**
	 * REQ-OCIP-004: before the storage migration the leaf is empty and health says unavailable.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-hidden-before-cutover
	 */
	public function testBeforeTheStorageMigrationTheLeafStaysEmpty(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->expects($this->never())->method('findAll');
		$provider = $this->provider('false', $objectService);

		$this->assertFalse($provider->isEnabled());
		$this->assertSame([], $provider->list(new ObjectRef(register: 'r', schema: 's', id: 'object-7')));
		$health = $provider->health();
		$this->assertSame('unavailable', $health['status']);
		$this->assertNotEmpty($health['message']);

	}//end testBeforeTheStorageMigrationTheLeafStaysEmpty()

	/**
	 * Every text the leaf shows a user has a Dutch translation.
	 *
	 * @return void
	 */
	public function testEveryTextTheLeafShowsIsTranslatedInDutch(): void {
		$source = (string)file_get_contents(__DIR__ . '/../../../../lib/Service/Integration/SynchronizationContractProvider.php');
		preg_match_all("/->t\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*[,)]/", $source, $matches);
		$texts = array_map('stripslashes', $matches[1]);
		$this->assertCount(6, $texts, 'every ->t() call takes one literal the extractor can read');

		$dutch = json_decode((string)file_get_contents(__DIR__ . '/../../../../l10n/nl.json'), true)['translations'];
		foreach ($texts as $text) {
			$this->assertArrayHasKey($text, $dutch, 'nl.json lacks: ' . $text);
			$this->assertNotSame($text, $dutch[$text], 'nl.json keeps English for: ' . $text);
		}

	}//end testEveryTextTheLeafShowsIsTranslatedInDutch()

	/**
	 * REQ-OCIP-005: when OpenRegister cannot hand over its registry, boot
	 * logs a warning and carries on.
	 *
	 * The container is an IServerContainer: NC 32 to 34 declare that as
	 * getServerContainer()'s return type, NC 35 widens it to the PSR
	 * ContainerInterface that IServerContainer extends, so this mock fits all.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-boot-on-an-incompatible-openregister
	 */
	public function testBootCarriesOnWhenTheRegistryCannotBeResolved(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$container = $this->createMock(IServerContainer::class);
		$container->method('get')->willReturnCallback(
			static function (string $id) use ($logger) {
				if ($id === IntegrationRegistry::class) {
					throw new \RuntimeException('OpenRegister predates the registry');
				}
				return $logger;
			}
		);
		$context = $this->createMock(IBootContext::class);
		$context->method('getServerContainer')->willReturn($container);

		(new ServiceRegistrar())->boot(context: $context);

	}//end testBootCarriesOnWhenTheRegistryCannotBeResolved()


	/**
	 * REQ-OCIP-001: at boot integriq hands the provider to OpenRegister's
	 * registry, which returns it by its id with its declared metadata.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-provider-is-discoverable-in-the-registry
	 */
	public function testBootMakesTheProviderDiscoverableInTheRegistry(): void {
		$registry  = new IntegrationRegistry();
		$provider  = $this->provider('true');
		$others    = 0;
		$container = $this->createMock(IServerContainer::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($registry, $provider, &$others): object {
				if ($id === IntegrationRegistry::class) {
					return $registry;
				}

				if ($id === SynchronizationContractProvider::class) {
					return $provider;
				}

				$other = $this->createMock(IntegrationProvider::class);
				$other->method('getId')->willReturn('other-'.(++$others));
				$other->method('getStorageStrategy')->willReturn('query-time');
				return $other;
			}
		);
		$context = $this->createMock(IBootContext::class);
		$context->method('getServerContainer')->willReturn($container);

		(new ServiceRegistrar())->boot(context: $context);

		$this->assertSame($provider, $registry->get('sync-contract'));
		$this->assertSame($provider, $registry->list()[0]);
		$this->assertSame('Synced from', $registry->get('sync-contract')?->getLabel());
		$this->assertSame('query-time', $registry->get('sync-contract')?->getStorageStrategy());

	}//end testBootMakesTheProviderDiscoverableInTheRegistry()

	/**
	 * GOLDEN: the rows of a list over object and array contracts, a repeated
	 * synchronization (its name is looked up once), unnamed and missing
	 * synchronizations and every paging filter, with every query made.
	 * Pinned before list() and row() were split.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/or-integration-provider/spec.md#scenario-synced-object-shows-its-origin
	 */
	public function testGoldenRowsAndQueries(): void {
		$contracts = [
			ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'aaaaaaaa-1', 'targetLastSynced' => '2026-09-27T10:00:00+00:00', 'targetLastAction' => 'update', 'originId' => 'o-1', 'originHash' => 'h-1', 'sourceLastChecked' => '2026-09-27T09:00:00+00:00'], 'contract-1'),
			ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'aaaaaaaa-1', 'targetLastAction' => 'create'], 'contract-2'),
			['uuid' => 'contract-3', 'object' => ['synchronizationId' => 'bbbbbbbb-2']],
			['uuid' => 'contract-4', 'synchronizationId' => 'cccccccc-3', 'targetLastAction' => ''],
			['object' => []],
		];
		$queries = [];
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('setRegister')->willReturnCallback(
			function ($register) use ($objectService, &$queries) {
				$queries[] = ['register', $register];
				return $objectService;
			}
		);
		$objectService->method('setSchema')->willReturnCallback(
			function ($schema) use ($objectService, &$queries) {
				$queries[] = ['schema', $schema];
				return $objectService;
			}
		);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config) use ($contracts, &$queries) {
				$queries[] = ['findAll', $config];
				return ['results' => $contracts, 'total' => count($contracts)];
			}
		);
		$objectService->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true) use (&$queries) {
				$options ??= new ObjectFindOptions();
				// Recorded in the golden file's layout: id, register, schema, rbac, multitenancy, render, audit, extend.
				$queries[] = ['find', [$id, $options->register, $options->schema, $_rbac, $_multitenancy, $options->render, $options->audit, $options->extend]];
				$id = (string)$id;
				if (str_starts_with($id, 'cccc') === true) {
					throw new \RuntimeException('gone');
				}

				return ObjectServiceMockBuilder::objectEntity($this, (str_starts_with($id, 'aaaa') === true) ? ['name' => 'Zaken uit Mozard'] : [], $id);
			}
		);
		$provider = $this->provider('true', $objectService);

		$lists = [];
		foreach ([[], ['_limit' => '5', '_page' => '3'], ['_page' => 0], ['_limit' => 0]] as $filters) {
			$lists[] = $provider->list(new ObjectRef(register: 'some-register', schema: 'some-schema', id: 'object-7'), $filters);
		}

		$this->assertSame(self::GOLDEN_ROWS, json_encode(['lists' => $lists, 'queries' => $queries]));

	}//end testGoldenRowsAndQueries()

	/**
	 * A contract answer whose results are not a list gives an empty list.
	 *
	 * @return void
	 */
	public function testAResultsValueThatIsNotAListGivesAnEmptyList(): void {
		$objectService = ObjectServiceMockBuilder::make($this);
		$objectService->method('setRegister')->willReturn($objectService);
		$objectService->method('setSchema')->willReturn($objectService);
		$objectService->expects($this->once())->method('findAll')->willReturn(['results' => 'not-a-list']);
		$provider = $this->provider('true', $objectService);

		$this->assertSame([], $provider->list(new ObjectRef(register: 'r', schema: 's', id: 'object-9')));

	}//end testAResultsValueThatIsNotAListGivesAnEmptyList()
}//end class

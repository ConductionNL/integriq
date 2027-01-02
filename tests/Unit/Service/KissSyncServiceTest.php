<?php

/**
 * Unit tests for KissSyncService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-14-kiss-kcc-bridge/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Exception\KissProviderException;
use OCA\Integriq\Service\Kiss\CallEventLog;
use OCA\Integriq\Service\Kiss\KlantinteractiesClient;
use OCA\Integriq\Service\Kiss\LogKlantinteractiesProvider;
use OCA\Integriq\Service\KissSyncService;
use OCA\Integriq\Service\Kiss\KlantinteractiesProviderInterface;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use OCA\Integriq\Service\Extension\ConnectorExtensionCollector;
use OCA\Integriq\Service\Extension\ExtensionProviders;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Tests for the KISS pull/push sync orchestration (cursor semantics, per-record
 * isolation, onderwerpobject-to-case mapping, provider selection).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 *
 * @spec openspec/changes/archive/2026-07-14-kiss-kcc-bridge/specs/kiss-kcc-bridge/spec.md
 */
class KissSyncServiceTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var LogKlantinteractiesProvider|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logProvider;

	/**
	 * @var KlantinteractiesClient|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $restProvider;

	/**
	 * @var IL10N|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $l;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * @var KissSyncService
	 */
	private KissSyncService $service;

	/**
	 * Every saveObject invocation captured as [schema => list of {object, uuid}].
	 *
	 * @var array<string, array<int, array{object: array, uuid: string|null}>>
	 */
	private array $saved = [];

	/**
	 * Pre-seeded existing kiss_klantcontact rows, keyed by kissId — makes findByKissId() return
	 * a match so the corresponding upsert exercises the "changed" (update) path.
	 *
	 * @var array<string, array>
	 */
	private array $existingByKissId = [];

	/**
	 * Pre-seeded `openconnector` register `source` rows returned for schema=source lookups.
	 *
	 * @var array<int, ObjectEntity>
	 */
	private array $sources = [];

	/**
	 * Each object service call with its RBAC flag, as "<method> <schema> <true|false>".
	 *
	 * @var list<string>
	 */
	private array $rbacByCall = [];

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->rbacByCall = [];

		$this->objectService = $this->getMockBuilder(ORObjectService::class)
			->disableOriginalConstructor()
			->getMock();
		$this->logProvider = $this->createMock(LogKlantinteractiesProvider::class);
		$this->restProvider = $this->createMock(KlantinteractiesClient::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->saved = [];
		$this->existingByKissId = [];
		$this->sources = [];

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config, bool $_rbac = true): array {
				$filters = ($config['filters'] ?? []);
				$schema = ($filters['schema'] ?? null);
				$this->rbacByCall[] = 'findAll ' . $schema . ' ' . var_export($_rbac, true);

				if ($schema === KissSyncService::SCHEMA_SOURCE) {
					return ['results' => $this->sources];
				}

				if ($schema === KissSyncService::SCHEMA_KLANTCONTACT) {
					$kissId = ($filters['kissId'] ?? null);
					if ($kissId !== null && isset($this->existingByKissId[$kissId]) === true) {
						return ['results' => [$this->entity($this->existingByKissId[$kissId], 'existing-' . $kissId)]];
					}

					return ['results' => []];
				}

				return ['results' => []];
			}
		);

		$this->objectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$this->rbacByCall[] = 'saveObject ' . $schema . ' ' . var_export($_rbac, true);
				$uuid = $options->uuid;
				$key = (string)$schema;
				$this->saved[$key][] = ['object' => $object, 'uuid' => $uuid];
				return $this->entity($object, ($uuid ?? 'saved-uuid-' . count($this->saved[$key])));
			}
		);

		$this->service = new KissSyncService(
			$this->objectService,
			$this->logProvider,
			$this->restProvider,
			$this->l,
			$this->logger,
			new RawSourceResolver($this->objectService, $this->logger),
			new CallEventLog($this->objectService)
		);

	}//end setUp()

	/**
	 * Build a real ObjectEntity for a data payload (magic getters need the real Entity path).
	 *
	 * @param array $data The object data.
	 * @param string $uuid The entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $data, string $uuid = 'uuid-1'): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity($this, $data, $uuid);
	}//end entity()

	/**
	 * A KISS source entity (type kiss, rest provider by default).
	 *
	 * @param array $configuration Extra configuration merged over the default.
	 * @param string $uuid Entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function sourceEntity(array $configuration = [], string $uuid = 'source-1'): ObjectEntity {
		return $this->entity(
			[
				'type' => 'kiss',
				'isEnabled' => true,
				'configuration' => array_merge(['provider' => 'rest'], $configuration),
			],
			$uuid
		);

	}//end sourceEntity()

	/**
	 * resolveProvider() defaults to the log/sandbox binding.
	 *
	 * @return void
	 */
	public function testResolveProviderDefaultsToLog(): void {
		$this->assertSame($this->logProvider, $this->service->resolveProvider([]));

	}//end testResolveProviderDefaultsToLog()

	/**
	 * resolveProvider() selects the REST binding when configured.
	 *
	 * @return void
	 */
	public function testResolveProviderSelectsRest(): void {
		$this->assertSame($this->restProvider, $this->service->resolveProvider(['provider' => 'rest']));

	}//end testResolveProviderSelectsRest()

	/**
	 * A transport registered with its own id is selected by that id; an unknown id falls back to log.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-backend
	 */
	public function testARegisteredTransportIsSelectedByItsProviderId(): void {
		$other = $this->createStub(KlantinteractiesProviderInterface::class);
		$other->method('getProviderId')->willReturn('alternative');
		$service = new KissSyncService(
			$this->objectService,
			$this->logProvider,
			$this->restProvider,
			$this->l,
			$this->logger,
			new RawSourceResolver($this->objectService, $this->logger),
			new CallEventLog($this->objectService),
			[$other]
		);

		$this->assertSame($other, $service->resolveProvider(['provider' => 'alternative']));
		$this->assertSame($this->restProvider, $service->resolveProvider(['provider' => 'rest']));
		$this->assertSame($this->logProvider, $service->resolveProvider(['provider' => 'nobody-registered-this']));

	}//end testARegisteredTransportIsSelectedByItsProviderId()

	/**
	 * A transport an extension app contributes is selected by its provider id, and one that
	 * claims the id of a built-in transport is refused; without the hook it resolves to log.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	public function testAnExtensionContributedTransportIsSelectedByItsProviderId(): void {
		$contributed = $this->createStub(KlantinteractiesProviderInterface::class);
		$contributed->method('getProviderId')->willReturn('from-extension');
		$clash = $this->createStub(KlantinteractiesProviderInterface::class);
		$clash->method('getProviderId')->willReturn('rest');

		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (object $event) use ($contributed, $clash): void {
				$event->addKlantinteractiesProvider($contributed, 'partner-app');
				$event->addKlantinteractiesProvider($clash, 'partner-app');
			}
		);
		$collector = new ConnectorExtensionCollector($dispatcher, $this->createStub(LoggerInterface::class));

		$service = new KissSyncService(
			$this->objectService,
			$this->logProvider,
			$this->restProvider,
			$this->l,
			$this->logger,
			new RawSourceResolver($this->objectService, $this->logger),
			new CallEventLog($this->objectService),
			(new ExtensionProviders(extensions: $collector, seam: ConnectorExtensionCollector::SEAM_KLANTINTERACTIES))->merge(providers: [])
		);

		$this->assertSame($contributed, $service->resolveProvider(['provider' => 'from-extension']));
		$this->assertSame($this->restProvider, $service->resolveProvider(['provider' => 'rest']));
		$this->assertSame($this->logProvider, $service->resolveProvider(['provider' => 'nobody-registered-this']));

		$record = $collector->record();
		$this->assertCount(2, $record);
		$this->assertSame([false, true], array_column($record, 'refused'));
		$this->assertSame(ConnectorExtensionCollector::SEAM_KLANTINTERACTIES, $record[0]['seam']);

	}//end testAnExtensionContributedTransportIsSelectedByItsProviderId()

	/**
	 * pullAll() with no configured KISS source is a clean no-op (0 processed, no saves).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-an-unconfigured-kiss-bridge-no-ops-cleanly
	 */
	public function testPullAllWithNoSourceIsCleanNoOp(): void {
		$this->logger->expects($this->never())->method('error');

		$processed = $this->service->pullAll();

		$this->assertSame(0, $processed);
		$this->assertArrayNotHasKey(KissSyncService::SCHEMA_KLANTCONTACT, $this->saved);

	}//end testPullAllWithNoSourceIsCleanNoOp()

	/**
	 * pullSource() upserts new klantcontacten and advances the cursor to the page's max registratiedatum.
	 *
	 * @return void
	 */
	public function testPullSourceUpsertsNewRecordsAndAdvancesCursor(): void {
		$source = $this->sourceEntity();

		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					['uuid' => 'kc-a', 'onderwerp' => 'Vraag A', 'registratiedatum' => '2026-07-01T10:00:00+00:00'],
					['uuid' => 'kc-b', 'onderwerp' => 'Vraag B', 'registratiedatum' => '2026-07-02T10:00:00+00:00'],
				],
				'nextCursor' => '2026-07-02T10:00:00+00:00',
			]
		);

		$outcome = $this->service->pullSource(source: $source);

		$this->assertSame(2, $outcome['processed']);
		$this->assertSame(0, $outcome['skipped']);
		$this->assertSame('2026-07-02T10:00:00+00:00', $outcome['cursor']);

		$this->assertCount(2, $this->saved[KissSyncService::SCHEMA_KLANTCONTACT]);
		// New records: saved without a uuid (create, not update).
		$this->assertNull($this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['uuid']);

		$sourceSave = $this->saved[KissSyncService::SCHEMA_SOURCE][0];
		$this->assertSame('source-1', $sourceSave['uuid']);
		$this->assertSame(
			'2026-07-02T10:00:00+00:00',
			$sourceSave['object']['configuration']['cursor']['lastRegistratiedatum']
		);

	}//end testPullSourceUpsertsNewRecordsAndAdvancesCursor()

	/**
	 * The hourly pull runs with nobody signed in: every source and mirror read and write is a system call.
	 *
	 * @return void
	 */
	public function testThePullReadsAndWritesAsTheSystem(): void {
		$this->sources = [$this->sourceEntity()];
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [['uuid' => 'kc-a', 'onderwerp' => 'Vraag A', 'registratiedatum' => '2026-07-01T10:00:00+00:00']],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);
		$this->assertSame(1, $this->service->pullAll());

		$this->assertNotEmpty($this->rbacByCall);
		foreach ($this->rbacByCall as $call) {
			$this->assertStringEndsWith(' false', $call, 'Not a system call: ' . $call);
		}
	}//end testThePullReadsAndWritesAsTheSystem()

	/**
	 * pullSource() passes the source's persisted cursor as `since` to the provider.
	 *
	 * @return void
	 */
	public function testPullSourcePassesPersistedCursorAsSince(): void {
		$source = $this->sourceEntity(['cursor' => ['lastRegistratiedatum' => '2026-06-15T00:00:00+00:00']]);

		$this->restProvider->expects($this->once())
			->method('listCustomerContacts')
			->with(
				$this->anything(),
				$this->equalTo('2026-06-15T00:00:00+00:00'),
				$this->anything()
			)
			->willReturn(['items' => [], 'nextCursor' => null]);

		$this->service->pullSource(source: $source);

	}//end testPullSourcePassesPersistedCursorAsSince()

	/**
	 * An already-seen kissId is updated in place (changed record), not duplicated.
	 *
	 * @return void
	 */
	public function testPullSourceUpdatesExistingRecordInPlace(): void {
		$this->existingByKissId['kc-a'] = ['kissId' => 'kc-a', 'onderwerp' => 'Old subject'];

		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					['uuid' => 'kc-a', 'onderwerp' => 'New subject', 'registratiedatum' => '2026-07-01T10:00:00+00:00'],
				],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);

		$this->service->pullSource(source: $source);

		$save = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0];
		$this->assertSame('existing-kc-a', $save['uuid']);
		$this->assertSame('New subject', $save['object']['onderwerp']);

	}//end testPullSourceUpdatesExistingRecordInPlace()

	/**
	 * Per-record isolation: one malformed/unpersistable klantcontact is skipped without aborting the rest of the page.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-one-failing-record-does-not-abort-the-sweep-or-block-the-cursor
	 */
	public function testPullSourceIsolatesOneFailingRecord(): void {
		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					['uuid' => 'kc-good-1', 'registratiedatum' => '2026-07-01T10:00:00+00:00'],
					['uuid' => '', 'registratiedatum' => '2026-07-01T11:00:00+00:00'],
					['uuid' => 'kc-good-2', 'registratiedatum' => '2026-07-01T12:00:00+00:00'],
				],
				'nextCursor' => '2026-07-01T12:00:00+00:00',
			]
		);

		$this->logger->expects($this->once())->method('warning');
		$this->logger->expects($this->never())->method('error');

		$outcome = $this->service->pullSource(source: $source);

		$this->assertSame(2, $outcome['processed']);
		$this->assertSame(1, $outcome['skipped']);
		// Cursor still advances to the page max despite the one skipped record.
		$this->assertSame('2026-07-01T12:00:00+00:00', $outcome['cursor']);

	}//end testPullSourceIsolatesOneFailingRecord()

	/**
	 * An empty page (no new/changed klantcontacten) does not advance the cursor or write to the source.
	 *
	 * @return void
	 */
	public function testPullSourceWithEmptyPageDoesNotAdvanceCursor(): void {
		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(['items' => [], 'nextCursor' => null]);

		$outcome = $this->service->pullSource(source: $source);

		$this->assertSame(0, $outcome['processed']);
		$this->assertNull($outcome['cursor']);
		$this->assertArrayNotHasKey(KissSyncService::SCHEMA_SOURCE, $this->saved);

	}//end testPullSourceWithEmptyPageDoesNotAdvanceCursor()

	/**
	 * A klantcontact whose onderwerpobjecten identify a zaak maps to caseReference/caseObjectType.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-a-valid-zaak-onderwerpobject-maps-to-a-case-reference
	 */
	public function testMapsValidZaakOnderwerpobjectToCaseReference(): void {
		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					[
						'uuid' => 'kc-a',
						'registratiedatum' => '2026-07-01T10:00:00+00:00',
						'onderwerpobjecten' => [
							[
								'onderwerpobjectidentificator' => [
									'objectId' => '11111111-2222-3333-4444-555555555555',
									'codeObjecttype' => 'zaak',
								],
							],
						],
					],
				],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);

		$this->service->pullSource(source: $source);

		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$this->assertSame('11111111-2222-3333-4444-555555555555', $saved['caseReference']);
		$this->assertSame('zaak', $saved['caseObjectType']);

	}//end testMapsValidZaakOnderwerpobjectToCaseReference()

	/**
	 * A klantcontact with no onderwerpobjecten maps to a null caseReference.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-a-missing-onderwerpobject-leaves-the-case-reference-null
	 */
	public function testMissingOnderwerpobjectenMapsToNullCaseReference(): void {
		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [['uuid' => 'kc-a', 'registratiedatum' => '2026-07-01T10:00:00+00:00']],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);

		$this->service->pullSource(source: $source);

		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$this->assertNull($saved['caseReference']);
		$this->assertNull($saved['caseObjectType']);

	}//end testMissingOnderwerpobjectenMapsToNullCaseReference()

	/**
	 * An onderwerpobject identifying a "foreign" (non-case) object type is not misattributed as a case.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-a-foreign-onderwerpobject-is-not-misattributed-as-a-case
	 */
	public function testForeignOnderwerpobjectIsNotMappedAsCase(): void {
		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					[
						'uuid' => 'kc-a',
						'registratiedatum' => '2026-07-01T10:00:00+00:00',
						'onderwerpobjecten' => [
							[
								'onderwerpobjectidentificator' => [
									'objectId' => 'partij-uuid-1',
									'codeObjecttype' => 'partij',
								],
							],
						],
					],
				],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);

		$this->service->pullSource(source: $source);

		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$this->assertNull($saved['caseReference']);
		$this->assertNull($saved['caseObjectType']);
		// The raw onderwerpobjecten are still preserved verbatim.
		$this->assertSame('partij', $saved['onderwerpobjecten'][0]['onderwerpobjectidentificator']['codeObjecttype']);

	}//end testForeignOnderwerpobjectIsNotMappedAsCase()

	/**
	 * A raw BSN in betrokkenen.partijIdentificator is SHA-256-hashed before storage.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-a-raw-bsn-is-never-stored
	 */
	public function testRawBsnInBetrokkenenIsHashedBeforeStorage(): void {
		$source = $this->sourceEntity();
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					[
						'uuid' => 'kc-a',
						'registratiedatum' => '2026-07-01T10:00:00+00:00',
						// Wire name: this fixture stands in for what KISS returns.
						'betrokkenen' => [
							[
								'rol' => 'klant',
								'partijIdentificator' => ['codeSoortObjectId' => 'bsn', 'objectId' => '123456789'],
							],
						],
					],
				],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);

		$this->service->pullSource(source: $source);

		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$storedValue = $saved['involvedParties'][0]['partijIdentificator']['objectId'];
		$this->assertNotSame('123456789', $storedValue);
		$this->assertSame(hash('sha256', '123456789'), $storedValue);

	}//end testRawBsnInBetrokkenenIsHashedBeforeStorage()

	/**
	 * pushKlantcontact() without any active KISS source raises KissProviderException.
	 *
	 * @return void
	 */
	public function testPushWithoutActiveSourceThrows(): void {
		$this->expectException(KissProviderException::class);

		$this->service->pushCustomerContact(input: ['onderwerp' => 'Vraag', 'channel' => 'telefoon']);

	}//end testPushWithoutActiveSourceThrows()

	/**
	 * pushKlantcontact() with a caseReference creates the klantcontact, links the onderwerpobject,
	 * and returns the KISS id + local record uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-a-valid-push-with-a-case-reference-creates-and-links
	 */
	public function testPushWithCaseReferenceCreatesAndLinks(): void {
		$this->sources[] = $this->sourceEntity();

		$this->restProvider->expects($this->once())
			->method('createCustomerContact')
			->willReturn('kiss-id-1');
		$this->restProvider->expects($this->once())
			->method('linkOnderwerpobject')
			->with($this->anything(), 'kiss-id-1', 'case-uuid-1', 'zaak')
			->willReturn('obj-id-1');

		$result = $this->service->pushCustomerContact(
			input: [
				'onderwerp' => 'Melding',
				'channel' => 'telefoon',
				'caseReference' => 'case-uuid-1',
				'sourceApp' => 'procest',
			]
		);

		$this->assertSame('kiss-id-1', $result['id']);
		$this->assertNotEmpty($result['localUuid']);

		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$this->assertSame('kiss-id-1', $saved['kissId']);
		$this->assertSame('pushed', $saved['direction']);
		$this->assertSame('procest', $saved['sourceApp']);
		$this->assertSame('case-uuid-1', $saved['caseReference']);

	}//end testPushWithCaseReferenceCreatesAndLinks()

	/**
	 * pushKlantcontact() without a caseReference creates the klantcontact but never links an onderwerpobject.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-a-push-without-a-case-reference-never-calls-the-linking-method
	 */
	public function testPushWithoutCaseReferenceSkipsLinking(): void {
		$this->sources[] = $this->sourceEntity();

		$this->restProvider->method('createCustomerContact')->willReturn('kiss-id-2');
		$this->restProvider->expects($this->never())->method('linkOnderwerpobject');

		$result = $this->service->pushCustomerContact(input: ['onderwerp' => 'Melding', 'channel' => 'e-mail']);

		$this->assertSame('kiss-id-2', $result['id']);
		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$this->assertNull($saved['caseReference']);

	}//end testPushWithoutCaseReferenceSkipsLinking()

	/**
	 * pullAll() sums what each source processed; a source that fails is logged and the sweep goes on.
	 *
	 * @return void
	 */
	public function testPullAllIsolatesAFailingSource(): void {
		$this->sources = [
			$this->sourceEntity([], 'source-ok'),
			$this->sourceEntity(['cursor' => ['lastRegistratiedatum' => 'broken']], 'source-broken'),
			$this->sourceEntity([], 'source-ok-too'),
		];
		$this->restProvider->method('listCustomerContacts')->willReturnCallback(
			static function (array $sourceConfiguration, ?string $since): array {
				if ($since === 'broken') {
					throw new \RuntimeException('KISS unreachable');
				}

				return [
					'items' => [['uuid' => 'kc-a', 'registratiedatum' => '2026-07-01T10:00:00+00:00']],
					'nextCursor' => '2026-07-01T10:00:00+00:00',
				];
			}
		);
		$this->logger->expects($this->once())->method('warning')->with(
			'KISS pull sweep failed for one source; cursor not advanced',
			['sourceUuid' => 'source-broken', 'exception' => 'KISS unreachable']
		);

		$this->assertSame(2, $this->service->pullAll(), 'the sources that pulled are summed');
		$this->assertCount(2, $this->saved[KissSyncService::SCHEMA_KLANTCONTACT]);
		$this->assertSame(['source-ok', 'source-ok-too'], array_column($this->saved[KissSyncService::SCHEMA_SOURCE], 'uuid'));
	}//end testPullAllIsolatesAFailingSource()

	/**
	 * A page size below 1 falls back to the default.
	 *
	 * @return void
	 */
	public function testANonPositivePageSizeFallsBackToTheDefault(): void {
		$this->restProvider->expects($this->once())
			->method('listCustomerContacts')
			->with($this->anything(), null, 100)
			->willReturn(['items' => [], 'nextCursor' => null]);

		$this->service->pullSource(source: $this->sourceEntity(['pageSize' => 0]));
	}//end testANonPositivePageSizeFallsBackToTheDefault()

	/**
	 * An onderwerpobject without an id or type is passed over; the next one that names a zaak is the case.
	 *
	 * @return void
	 */
	public function testAnIncompleteOnderwerpobjectIsPassedOver(): void {
		$this->restProvider->method('listCustomerContacts')->willReturn(
			[
				'items' => [
					[
						'uuid' => 'kc-a',
						'registratiedatum' => '2026-07-01T10:00:00+00:00',
						'onderwerpobjecten' => [
							['onderwerpobjectidentificator' => ['objectId' => '', 'codeObjecttype' => 'zaak']],
							['onderwerpobjectidentificator' => ['objectId' => 'zaak-0', 'codeObjecttype' => '']],
							['onderwerpobjectidentificator' => ['objectId' => 'zaak-1', 'codeObjecttype' => 'zaak']],
						],
					],
				],
				'nextCursor' => '2026-07-01T10:00:00+00:00',
			]
		);

		$this->service->pullSource(source: $this->sourceEntity());

		$saved = $this->saved[KissSyncService::SCHEMA_KLANTCONTACT][0]['object'];
		$this->assertSame('zaak-1', $saved['caseReference']);
		$this->assertSame('zaak', $saved['caseObjectType']);
	}//end testAnIncompleteOnderwerpobjectIsPassedOver()
}//end class

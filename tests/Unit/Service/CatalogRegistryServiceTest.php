<?php

/**
 * Unit tests for CatalogRegistryService (connector-catalog-ui).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/connector-catalog/spec.md#requirement-a-single-php-side-adapter-metadata-registry-is-the-source-of-truth-for-catalog-entries-req-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Repair\MaterializeCatalogItems;
use OCA\Integriq\Service\CatalogRegistryService;
use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCA\OpenRegister\Service\Integration\IntegrationProvider;
use OCA\OpenRegister\Service\Integration\IntegrationRegistry;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for CatalogRegistryService::collect() / resolveStatus() /
 * findSeedSourcePayload().
 */
#[CoversClass(\OCA\Integriq\Service\CatalogRegistryService::class)]
class CatalogRegistryServiceTest extends TestCase {
	/**
	 * @var IntegrationRegistry
	 */
	private IntegrationRegistry $registry;

	/**
	 * @var OrObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var IAppConfig|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $appConfig;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->registry = new IntegrationRegistry(new NullLogger());
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->appConfig = $this->createMock(IAppConfig::class);
	}//end setUp()

	/**
	 * Build the service under test with the shared fixtures.
	 *
	 * @return CatalogRegistryService
	 */
	private function makeService(?string $templateDir = null): CatalogRegistryService {
		return new CatalogRegistryService(
			$this->registry,
			$this->orObjectService,
			$this->appConfig,
			new NullLogger(),
			$templateDir
		);
	}//end makeService()

	/**
	 * The fixture template library.
	 *
	 * @return string
	 */
	private function fixtureLibrary(): string {
		return __DIR__ . '/../../fixtures/connector-templates';
	}//end fixtureLibrary()

	/**
	 * Build a minimal IntegrationProvider double.
	 *
	 * @param string $id Provider id.
	 * @param string $label Provider label.
	 *
	 * @return IntegrationProvider
	 */
	private function makeProvider(string $id, string $label): IntegrationProvider {
		$provider = $this->createMock(IntegrationProvider::class);
		$provider->method('getId')->willReturn($id);
		$provider->method('getLabel')->willReturn($label);
		$provider->method('getIcon')->willReturn('Database');
		$provider->method('getGroup')->willReturn(null);
		$provider->method('isEnabled')->willReturn(true);
		return $provider;
	}//end makeProvider()

	/**
	 * collect() returns one adapter entry per IntegrationRegistry provider,
	 * plus the 4 static descriptors, plus one source-template entry per
	 * register.d seed fragment carrying a source object (REQ-003).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/psp-source-template/spec.md#scenario-the-template-appears-in-the-catalogs-assembled-entries
	 */
	public function testCollectAssemblesFromAllThreeSources(): void {
		$this->registry->withProviders(
			[
				$this->makeProvider('data-infra-s3', 'S3 object storage'),
				$this->makeProvider('microsoft-365', 'Microsoft 365'),
			]
		);

		$entries = $this->makeService()->collect();
		$slugs = array_column($entries, 'slug');

		// (a) registry-sourced adapters.
		$this->assertContains('adapter:data-infra-s3', $slugs);
		$this->assertContains('adapter:microsoft-365', $slugs);

		// (b) static descriptors.
		$this->assertContains('adapter:pdok', $slugs);
		$this->assertContains('adapter:digikoppeling', $slugs);
		$this->assertContains('adapter:berichtenbox', $slugs);
		$this->assertContains('adapter:dso', $slugs);

		// (c) seed fragments (real files under lib/Settings/register.d).
		$this->assertContains('source-template:brp-haalcentraal', $slugs);
		$this->assertContains('source-template:kvk', $slugs);
		$this->assertContains('source-template:xwiki', $slugs);
		$this->assertContains('source-template:opencorporates', $slugs);
		// endoflife-date-source: seeded enabled/credential-free (unlike the
		// dormant presets above) — @spec openspec/specs/endoflife-date-source/spec.md#requirement-the-preset-is-automatically-visible-on-the-catalog-page
		$this->assertContains('source-template:endoflife-date', $slugs);
		// ideal-ouderbijdrage-source: dormant/mock payment source template —
		// @spec openspec/specs/psp-source-template/spec.md#requirement-a-seeded-mock-mode-ideal-payment-source-template-is-discoverable-in-the-catalog-req-001
		$this->assertContains('source-template:ideal-ouderbijdrage', $slugs);
		// The payment type's label is its category.
		$this->assertSame('Payments / open banking', $entries[array_search('source-template:ideal-ouderbijdrage', $slugs, true)]['category']);
		// slo-kerndoelen-import: dormant SLO curriculum source template:
		// @spec openspec/specs/slo-curriculum-import/spec.md#requirement-a-dormant-slo-source-template-carries-the-set-profiles-and-the-attribution-req-001
		$this->assertContains('source-template:slo-curriculum', $slugs);

		// sources-github-publiccode: the GitHub API (dormant, broker credential) and raw files.
		// @spec openspec/specs/github-publiccode-source/spec.md#requirement-github-is-a-source-template-that-holds-only-a-credential-reference-req-ghp-001
		$this->assertContains('source-template:github-api', $slugs);
		$this->assertContains('source-template:github-raw', $slugs);

		// No duplicates — slugs are the upsert keys.
		$this->assertSame(count($slugs), count(array_unique($slugs)));
	}//end testCollectAssemblesFromAllThreeSources()

	/**
	 * A newly registered provider appears in collect() with no code change
	 * (REQ-003 scenario).
	 *
	 * @return void
	 */
	public function testNewProviderAppearsWithoutCodeChange(): void {
		$service = $this->makeService();

		$this->registry->withProviders([$this->makeProvider('data-infra-s3', 'S3 object storage')]);
		$before = count($service->collect());

		$this->registry->withProviders(
			[
				$this->makeProvider('data-infra-s3', 'S3 object storage'),
				$this->makeProvider('fifth-provider', 'A fifth provider'),
			]
		);
		$after = $service->collect();

		$this->assertCount($before + 1, $after);
		$this->assertContains('adapter:fifth-provider', array_column($after, 'slug'));
	}//end testNewProviderAppearsWithoutCodeChange()

	/**
	 * The database adapter is listed in the store under data infrastructure.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
	 */
	public function testTheDatabaseAdapterIsListedUnderDataInfrastructure(): void {
		$this->registry->withProviders([$this->makeProvider('data-infra-database', 'Relational database (PostgreSQL, MySQL, MariaDB, SQL Server)')]);

		$bySlug = array_column($this->makeService()->collect(), null, 'slug');

		$this->assertArrayHasKey('adapter:data-infra-database', $bySlug);
		$this->assertSame('Data infrastructure', $bySlug['adapter:data-infra-database']['category']);
		$this->assertSame('adapter', $bySlug['adapter:data-infra-database']['kind']);
		$this->assertSame('Relational database (PostgreSQL, MySQL, MariaDB, SQL Server)', $bySlug['adapter:data-infra-database']['name']);
	}//end testTheDatabaseAdapterIsListedUnderDataInfrastructure()

	/**
	 * Seeded source templates carry the mock-seeded mechanism and their
	 * category override, distinct from flag-gated adapters (Risk 2 — two
	 * dormancy mechanisms modeled separately).
	 *
	 * @return void
	 */
	public function testSeedEntriesAreMockSeededWithCategoryOverride(): void {
		$entries = $this->makeService()->collect();
		$bySlug = array_column($entries, null, 'slug');

		$brp = $bySlug['source-template:brp-haalcentraal'];
		$this->assertSame('mock-seeded', $brp['mechanism']);
		$this->assertSame('Government registers', $brp['category']);
		$this->assertSame('brp-haalcentraal', $brp['sourceTemplateSlug']);
		$this->assertSame('source-template', $brp['kind']);

		$this->assertSame('Code hosting', $bySlug['source-template:github-api']['category']);
		$this->assertSame('Code hosting', $bySlug['source-template:github-raw']['category']);

		$pdok = $bySlug['adapter:pdok'];
		$this->assertSame('flag-gated', $pdok['mechanism']);
		$this->assertSame('pdok.feature_flag', $pdok['flagKey']);
	}//end testSeedEntriesAreMockSeededWithCategoryOverride()

	/**
	 * The RDW vehicle register and the two route planners are listed in their categories.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-integriq-answers-the-road-distance-between-two-postcodes-req-cc-002
	 */
	public function testRouteAndVehicleTemplatesAreListedInTheirCategories(): void {
		$bySlug = array_column($this->makeService()->collect(), null, 'slug');

		$this->assertSame('Government registers', $bySlug['source-template:rdw-open-data']['category']);
		$this->assertSame('Geo / Maps', $bySlug['source-template:route-planner-openrouteservice']['category']);
		$this->assertSame('Geo / Maps', $bySlug['source-template:route-planner-tomtom']['category']);
		$this->assertSame('route-planner-tomtom', $bySlug['source-template:route-planner-tomtom']['sourceTemplateSlug']);
	}//end testRouteAndVehicleTemplatesAreListedInTheirCategories()

	/**
	 * The Studytube learning platform and humaniq's people feed show under Education data.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-connectors-hr-data-exchange/specs/hr-data-exchange/spec.md#requirement-a-learning-platform-learns-who-works-where-and-finished-trainings-come-back-req-hrx-002
	 */
	public function testTheLearningPlatformTemplatesAreEducationData(): void {
		$bySlug = array_column($this->makeService()->collect(), null, 'slug');

		foreach (['studytube-lms', 'humaniq-learning-people'] as $slug) {
			$this->assertSame(expected: 'Education data', actual: $bySlug['source-template:' . $slug]['category'], message: $slug);
			$this->assertSame(expected: $slug, actual: $bySlug['source-template:' . $slug]['sourceTemplateSlug'], message: $slug);
		}
	}//end testTheLearningPlatformTemplatesAreEducationData()

	/**
	 * The three payroll bureau templates show under Payroll, one of shillinq's bookkeeping categories.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-connectors-hr-data-exchange/specs/hr-data-exchange/spec.md#requirement-a-ready-payroll-handoff-reaches-the-bureau-and-its-payslips-come-back-req-hrx-001
	 */
	public function testThePayrollBureauTemplatesArePayroll(): void {
		$bySlug = array_column($this->makeService()->collect(), null, 'slug');

		foreach (['loket-payroll', 'nmbrs-payroll', 'payroll-sftp-drop'] as $slug) {
			$this->assertSame(expected: 'Payroll', actual: $bySlug['source-template:' . $slug]['category'], message: $slug);
			$this->assertSame(expected: $slug, actual: $bySlug['source-template:' . $slug]['sourceTemplateSlug'], message: $slug);
		}

		$this->assertContains(needle: 'Payroll', haystack: CatalogRegistryService::BOOKKEEPING_CATEGORIES);
	}//end testThePayrollBureauTemplatesArePayroll()

	/**
	 * The three service desk templates show under Service management.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/service-desk-connectors/spec.md#scenario-an-administrator-links-topdesk-for-stackiq
	 */
	public function testServiceDeskTemplatesAreServiceManagement(): void {
		$bySlug = array_column($this->makeService()->collect(), null, 'slug');

		foreach (['topdesk', 'servicenow', 'glpi'] as $slug) {
			$entry = $bySlug['source-template:' . $slug];
			$this->assertSame('Service management', $entry['category'], $slug);
			$this->assertSame('mock-seeded', $entry['mechanism'], $slug);
		}
	}//end testServiceDeskTemplatesAreServiceManagement()

	/**
	 * resolveStatus(): a flag-gated entry is dormant while its app-config
	 * flag is unset and available once it is '1' (REQ-001 scenario).
	 *
	 * @return void
	 */
	public function testResolveStatusFlagGated(): void {
		$entry = [
			'mechanism' => 'flag-gated',
			'flagKey' => 'pdok.feature_flag',
		];

		$this->appConfig->method('getValueString')
			->willReturnOnConsecutiveCalls('0', '1');

		$service = $this->makeService();
		$this->assertSame('dormant', $service->resolveStatus($entry));
		$this->assertSame('available', $service->resolveStatus($entry));
	}//end testResolveStatusFlagGated()

	/**
	 * resolveStatus(): a mock-seeded entry reads the LIVE Source object —
	 * isEnabled:true means available even in mock mode (REQ-001 scenario:
	 * mock is reachable, just canned).
	 *
	 * @return void
	 */
	public function testResolveStatusMockSeededReadsLiveSource(): void {
		$sourceEntity = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'slug' => 'brp-haalcentraal',
				'isEnabled' => true,
				'configuration' => ['mock' => true],
			],
			'source-uuid-1'
		);
		// The slug is the object's own (@self.slug), and OpenRegister resolves it as the id (#1187).
		$sourceEntity->setSlug('brp-haalcentraal');

		$this->orObjectService->method('find')
			->willReturnCallback(static fn (string $id) => $id === 'brp-haalcentraal' ? $sourceEntity : throw new \OCP\AppFramework\Db\DoesNotExistException($id));

		$status = $this->makeService()->resolveStatus(
			[
				'mechanism' => 'mock-seeded',
				'sourceTemplateSlug' => 'brp-haalcentraal',
			]
		);

		$this->assertSame('available', $status);
	}//end testResolveStatusMockSeededReadsLiveSource()

	/**
	 * The endoflife.date card is listed with the other source templates and reads "available",
	 * because the source the app ships is enabled and needs no credential.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endoflife-date-source/spec.md#scenario-endoflife-date-appears-on-the-catalog-page-without-new-ui-code
	 */
	public function testTheEndoflifeDateCardIsAvailableBecauseItsShippedSourceIsEnabled(): void {
		$fragment = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/endoflife-date-source.json'), true);
		$shipped = null;
		foreach (($fragment['components']['objects'] ?? []) as $object) {
			if (($object['@self']['schema'] ?? null) === 'source' && ($object['@self']['slug'] ?? null) === 'endoflife-date') {
				$shipped = $object;
			}
		}

		$this->assertNotNull(actual: $shipped, message: 'the app ships an endoflife-date source');

		$entries = $this->makeService()->collect();
		$entry = $entries[array_search('source-template:endoflife-date', array_column($entries, 'slug'), true)];
		$this->assertSame(expected: 'endoflife.date', actual: $entry['name']);
		$this->assertSame(expected: 'mock-seeded', actual: $entry['mechanism']);
		$this->assertSame(expected: 'endoflife-date', actual: $entry['sourceTemplateSlug']);

		$sourceEntity = ObjectServiceMockBuilder::objectEntity($this, $shipped, 'source-uuid-eol');
		$sourceEntity->setSlug('endoflife-date');
		$this->orObjectService->method('find')->willReturnCallback(
			static function (string $id) use ($sourceEntity) {
				if ($id === 'endoflife-date') {
					return $sourceEntity;
				}

				throw new \OCP\AppFramework\Db\DoesNotExistException($id);
			}
		);

		$this->assertSame(expected: 'available', actual: $this->makeService()->resolveStatus($entry));
	}//end testTheEndoflifeDateCardIsAvailableBecauseItsShippedSourceIsEnabled()

	/**
	 * resolveStatus(): a mock-seeded entry whose Source is missing or
	 * disabled is dormant.
	 *
	 * @return void
	 */
	public function testResolveStatusMockSeededDormantWhenSourceMissing(): void {
		$this->orObjectService->method('find')
			->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('nonexistent-source'));

		$status = $this->makeService()->resolveStatus(
			[
				'mechanism' => 'mock-seeded',
				'sourceTemplateSlug' => 'nonexistent-source',
			]
		);

		$this->assertSame('dormant', $status);
	}//end testResolveStatusMockSeededDormantWhenSourceMissing()

	/**
	 * resolveStatus(): an enabled object that OpenRegister found under the slug but whose own
	 * slug differs (the slug matched another object's id) is not the template's Source: dormant.
	 *
	 * @return void
	 */
	public function testResolveStatusMockSeededDormantWhenTheFoundObjectHasAnotherSlug(): void {
		$other = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'other-source', 'isEnabled' => true], 'brp-haalcentraal');
		$other->setSlug('other-source');
		$this->orObjectService->method('find')->willReturn($other);

		$status = $this->makeService()->resolveStatus(
			[
				'mechanism' => 'mock-seeded',
				'sourceTemplateSlug' => 'brp-haalcentraal',
			]
		);

		$this->assertSame('dormant', $status);
	}//end testResolveStatusMockSeededDormantWhenTheFoundObjectHasAnotherSlug()

	/**
	 * findSeedSourcePayload() returns the full raw source payload for a
	 * known seed slug and null for an unknown one.
	 *
	 * @return void
	 */
	public function testFindSeedSourcePayload(): void {
		$service = $this->makeService();

		$payload = $service->findSeedSourcePayload('brp-haalcentraal');
		$this->assertIsArray($payload);
		$this->assertSame('brp-haalcentraal', $payload['slug']);
		$this->assertSame('BRP HaalCentraal Personen', $payload['name']);
		$this->assertArrayNotHasKey('@self', $payload);
		$this->assertArrayHasKey('configuration', $payload);

		$this->assertNull($service->findSeedSourcePayload('definitely-not-a-seed'));
	}//end testFindSeedSourcePayload()

	/**
	 * REQ-CCX-001: every template in the library is a Store card, with its
	 * tier and where it was checked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-lists-templates-it-does-not-install-req-ccx-001
	 */
	public function testEveryTemplateInTheLibraryIsACard(): void {
		$entries = $this->makeService(templateDir: $this->fixtureLibrary())->collect();
		$bySlug = array_column($entries, null, 'slug');

		$this->assertArrayHasKey('template:example-zaaksysteem', $bySlug);
		$curated = $bySlug['template:example-zaaksysteem'];
		$this->assertSame('source-template', $curated['kind']);
		$this->assertSame('example-zaaksysteem', $curated['sourceTemplateSlug']);
		$this->assertSame('curated', $curated['tier']);
		$this->assertSame('https://docs.oasis-open.org/cmis/CMIS/v1.1/CMIS-v1.1.html', $curated['verifiedAgainst']);
		$this->assertSame(['CMIS 1.1'], $curated['standards']);
		$this->assertSame('Document management', $curated['category']);

		$generated = $bySlug['template:example-crm'];
		$this->assertSame('generated', $generated['tier']);
		$this->assertSame('2026-09-29', $generated['snapshotDate']);
	}//end testEveryTemplateInTheLibraryIsACard()

	/**
	 * REQ-CCX-001: Instantiate reads the template's source payload, without
	 * the template block.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-lists-templates-it-does-not-install-req-ccx-001
	 */
	public function testInstantiateReadsTheTemplatePayload(): void {
		$payload = $this->makeService(templateDir: $this->fixtureLibrary())->findSeedSourcePayload(slug: 'example-crm');

		$this->assertNotNull($payload);
		$this->assertSame('example-crm', $payload['slug']);
		$this->assertSame('https://api.example.com/v1', $payload['location']);
		$this->assertSame('oauth', $payload['auth']);
		$this->assertArrayNotHasKey('x-template', $payload);
	}//end testInstantiateReadsTheTemplatePayload()

	/**
	 * REQ-CCX-001: the register import reads register.d only, so no template
	 * becomes a source on install: no library slug is seeded there.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-lists-templates-it-does-not-install-req-ccx-001
	 */
	public function testNoLibraryTemplateIsSeededAsASource(): void {
		$library = __DIR__ . '/../../../lib/Settings/connector-templates';
		$templateSlugs = [];
		foreach (glob($library . '/*/*.json') ?: [] as $file) {
			$data = json_decode((string)file_get_contents($file), true);
			if (isset($data['x-template']['slug']) === true) {
				$templateSlugs[] = $data['x-template']['slug'];
			}
		}

		$this->assertNotSame([], $templateSlugs, 'the library ships templates');

		$seeded = [];
		foreach (glob(__DIR__ . '/../../../lib/Settings/register.d/*.json') ?: [] as $file) {
			$data = json_decode((string)file_get_contents($file), true);
			foreach (($data['components']['objects'] ?? []) as $object) {
				if (($object['@self']['schema'] ?? '') === 'source') {
					$seeded[] = (string)($object['@self']['slug'] ?? '');
				}
			}
		}

		$this->assertSame([], array_values(array_intersect($templateSlugs, $seeded)));
		$this->assertStringNotContainsString('register.d', realpath($library));
	}//end testNoLibraryTemplateIsSeededAsASource()

	/**
	 * REQ-CCX-004: environment placeholders are not connectors, and a system
	 * with an adapter and a seeded source is listed once, as the adapter.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-counts-only-real-connectors-once-each-req-ccx-004
	 */
	public function testTheStoreCountsOnlyRealConnectorsOnce(): void {
		$slugs = array_column($this->makeService()->collect(), 'slug');

		$this->assertSame([], array_values(array_filter($slugs, static fn (string $slug): bool => str_contains($slug, 'environment-'))));
		$this->assertContains('adapter:smartdocuments', $slugs);
		$this->assertContains('adapter:xential', $slugs);
		$this->assertNotContains('source-template:smartdocuments', $slugs);
		$this->assertNotContains('source-template:xential', $slugs);
	}//end testTheStoreCountsOnlyRealConnectorsOnce()

	/**
	 * REQ-CCX-004: every card carries its tier, so the Store can count per
	 * tier.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-counts-only-real-connectors-once-each-req-ccx-004
	 */
	public function testEveryCardCarriesItsTier(): void {
		$this->registry->withProviders([$this->makeProvider('data-infra-s3', 'S3 object storage')]);
		$entries = array_column($this->makeService(templateDir: $this->fixtureLibrary())->collect(), 'tier', 'slug');

		$this->assertSame('adapter', $entries['adapter:data-infra-s3']);
		$this->assertSame('adapter', $entries['adapter:pdok']);
		$this->assertSame('curated', $entries['source-template:brp-haalcentraal']);
		$this->assertSame('curated', $entries['template:example-zaaksysteem']);
		$this->assertSame('generated', $entries['template:example-crm']);
		$this->assertSame([], array_diff(array_unique(array_values($entries)), ['adapter', 'curated', 'generated']));
	}//end testEveryCardCarriesItsTier()

	/**
	 * objecten-api-facade Task 6: the Objecten and Objecttypen APIs are one
	 * adapter card, always available (the routes answer once a token is
	 * configured), and the card the repair step writes is a valid
	 * catalog_item.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md#requirement-a-leaf-app-declares-the-objecttypes-it-publishes-req-oaf-006
	 */
	public function testTheObjectenApiIsOneAdapterCard(): void {
		$service = $this->makeService();
		$entries = array_column($service->collect(), null, 'slug');

		$this->assertArrayHasKey('adapter:objecten-api', $entries);
		$card = $entries['adapter:objecten-api'];
		$this->assertSame('adapter', $card['kind']);
		$this->assertSame('adapter', $card['tier']);
		$this->assertSame('always-available', $card['mechanism']);
		$this->assertSame(['Objecten API 2', 'Objecttypen API 2'], $card['standards']);
		$this->assertSame('available', $service->resolveStatus($card));
		$this->assertSame(1, count(array_filter(array_keys($entries), static fn (string $slug): bool => str_starts_with($slug, 'adapter:') && str_contains($slug, 'objecten'))));

		$repair = new MaterializeCatalogItems($this->createMock(ContainerInterface::class), new NullLogger());
		$payload = (new \ReflectionMethod($repair, 'payloadFor'))->invoke($repair, $card, 'adapter:objecten-api', 'available');
		$this->assertSame([], RegisterSchemaValidator::errors('catalog_item', $payload));
	}//end testTheObjectenApiIsOneAdapterCard()

	/**
	 * REQ-CAT-BK-001: the Peppol access point, the PSD2 bank aggregator, the
	 * corporate card feed and the Mollie account are dormant source templates
	 * under the bookkeeping categories, each holding its credential by broker
	 * reference only.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-21-platform-bookkeeping-catalogue-items/specs/connector-catalog/spec.md#requirement-bookkeeping-connectors-are-catalogue-templates-in-bookkeeping-categories-req-cat-bk-001
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-a-bookkeeper-looks-for-a-bank-feed
	 */
	public function testTheBookkeepingConnectorsAreDormantTemplatesInTheirCategories(): void {
		$service = $this->makeService();
		$bySlug = array_column($service->collect(), null, 'slug');
		$expected = [
			'peppol-access-point' => 'E-invoicing',
			'psd2-bank-aggregator' => 'Bank',
			'corporate-card-feed' => 'Bank',
			'mollie-payments' => 'Payments',
		];

		foreach ($expected as $slug => $category) {
			$entry = $bySlug['source-template:' . $slug];
			$this->assertSame('source-template', $entry['kind'], $slug);
			$this->assertSame('mock-seeded', $entry['mechanism'], $slug);
			$this->assertSame($category, $entry['category'], $slug);

			$source = $service->findSeedSourcePayload($slug);
			$this->assertFalse($source['isEnabled'], $slug . ' ships dormant');
			$authentication = $source['configuration']['authentication'];
			$this->assertSame(['credentialRef'], array_keys($authentication), $slug . ' holds only a broker reference');
			$this->assertNotSame('', $authentication['credentialRef']['credentialName'], $slug);
		}
	}//end testTheBookkeepingConnectorsAreDormantTemplatesInTheirCategories()

	/**
	 * REQ-CAT-BK-001: every bookkeeping connector template resolves to one of
	 * the six categories shillinq's integrations page filters on, so a
	 * template without a bookkeeping category fails here, named.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-21-platform-bookkeeping-catalogue-items/specs/connector-catalog/spec.md#requirement-bookkeeping-connectors-are-catalogue-templates-in-bookkeeping-categories-req-cat-bk-001
	 * @spec openspec/specs/connector-catalog/spec.md#scenario-a-new-bookkeeping-template-has-no-bookkeeping-category
	 */
	public function testEveryBookkeepingTemplateHasABookkeepingCategory(): void {
		$this->assertSame(['Bank', 'Payments', 'E-invoicing', 'Tax filing', 'Commerce', 'Payroll'], CatalogRegistryService::BOOKKEEPING_CATEGORIES);

		$categories = array_column($this->makeService()->collect(), 'category', 'slug');
		$bookkeeping = [
			'peppol-access-point',
			'psd2-bank-aggregator',
			'corporate-card-feed',
			'mollie-payments',
			'ecb-eurofxref-daily',
			'woocommerce-shop',
			'shopify-shop',
			'lightspeed-shop',
		];

		$wrong = [];
		foreach ($bookkeeping as $slug) {
			$category = ($categories['source-template:' . $slug] ?? '(no catalogue entry)');
			if (in_array($category, CatalogRegistryService::BOOKKEEPING_CATEGORIES, true) === false) {
				$wrong[$slug] = $category;
			}
		}

		$this->assertSame([], $wrong, 'bookkeeping templates outside the bookkeeping categories');
	}//end testEveryBookkeepingTemplateHasABookkeepingCategory()

	/**
	 * #3866: every template docs/features/connector-catalog.md names for one of
	 * shillinq's connection families is a catalogue entry that can be
	 * instantiated, so a family's `sourceTemplate` never points at nothing.
	 * Digipoort is listed as an adapter card that enables the `digipoort-sbr` seed.
	 *
	 * @return void
	 */
	public function testEveryShillinqFamilyTemplateIsInTheCatalogue(): void {
		$families = [
			'digipoort-sbr' => ['digipoort-sbr'],
			'salarisbureau' => ['nmbrs-payroll', 'loket-payroll', 'payroll-sftp-drop'],
			'mollie' => ['mollie-payments'],
			'deposit-payment' => ['mollie-payments'],
			'bunq' => ['psd2-bank-aggregator'],
			'treasury-rates' => ['ecb-eurofxref-daily'],
			'kvk' => ['kvk'],
			'cbs-iv3' => ['digipoort-sbr'],
			'bzk-sisa' => ['digipoort-sbr'],
			'cbs-bestanden' => ['digipoort-sbr'],
		];

		$service = $this->makeService();
		// A card names the seed its Instantiate enables, whether it is listed as a template or as an adapter.
		$instantiable = array_column($service->collect(), 'sourceTemplateSlug');
		$missing = [];
		foreach ($families as $family => $templates) {
			foreach ($templates as $template) {
				if (in_array($template, $instantiable, true) === false
					|| $service->findSeedSourcePayload($template) === null
				) {
					$missing[] = $family . ' -> ' . $template;
				}
			}
		}

		$this->assertSame([], $missing, 'shillinq families whose template left the catalogue');
	}//end testEveryShillinqFamilyTemplateIsInTheCatalogue()
	/**
	 * A provider in a group falls back to "<Group> integrations"; a contributed card is listed too.
	 *
	 * @return void
	 */
	public function testAGroupedProviderAndAContributedTemplate(): void {
		$provider = $this->createMock(IntegrationProvider::class);
		$provider->method('getId')->willReturn('some-grouped-adapter');
		$provider->method('getLabel')->willReturn('Grouped');
		$provider->method('getIcon')->willReturn('Database');
		$provider->method('getGroup')->willReturn('finance');
		$provider->method('isEnabled')->willReturn(true);
		$this->registry->withProviders([$provider]);

		$contributed = $this->createMock(\OCA\Integriq\Service\Catalog\ContributedTemplates::class);
		$contributed->expects($this->atLeastOnce())->method('cards')->willReturn(
			[['slug' => 'template:extension-card', 'name' => 'From an extension', 'sourceType' => 'api']]
		);

		$service = new CatalogRegistryService($this->registry, $this->orObjectService, $this->appConfig, new NullLogger(), null, $contributed);
		$bySlug = array_column($service->collect(), null, 'slug');

		$this->assertSame('Finance integrations', $bySlug['adapter:some-grouped-adapter']['category']);
		$this->assertArrayHasKey('template:extension-card', $bySlug);
		$this->assertSame('From an extension', $bySlug['template:extension-card']['name']);
		$this->assertArrayNotHasKey('sourceType', $bySlug['template:extension-card']);
		$this->assertArrayHasKey('icon', $bySlug['template:extension-card']);
	}//end testAGroupedProviderAndAContributedTemplate()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A seed fragment that cannot be read is skipped; the other templates are still listed.
	 *
	 * @return void
	 */
	public function testAnUnreadableSeedFragmentIsSkipped(): void {
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => str_ends_with((string)$args[0], '/brp-haalcentraal-source.json') ? false : $real(...$args)
		);

		$bySlug = array_column($this->makeService()->collect(), null, 'slug');

		$this->assertArrayNotHasKey('source-template:brp-haalcentraal', $bySlug);
		$this->assertArrayHasKey('source-template:github-api', $bySlug);
	}//end testAnUnreadableSeedFragmentIsSkipped()

	/**
	 * A seed fragment that is not a JSON object is skipped with a warning naming the file.
	 *
	 * @return void
	 */
	public function testAMalformedSeedFragmentIsSkippedWithAWarning(): void {
		FunctionShadow::override(
			'file_get_contents',
			static fn (array $args, callable $real): string|false => str_ends_with((string)$args[0], '/brp-haalcentraal-source.json') ? 'not json' : $real(...$args)
		);
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('[integriq] CatalogRegistryService: skipping malformed seed fragment brp-haalcentraal-source.json');

		$service = new CatalogRegistryService($this->registry, $this->orObjectService, $this->appConfig, $logger, null);
		$bySlug = array_column($service->collect(), null, 'slug');

		$this->assertArrayNotHasKey('source-template:brp-haalcentraal', $bySlug);
		$this->assertArrayHasKey('source-template:github-api', $bySlug);
	}//end testAMalformedSeedFragmentIsSkippedWithAWarning()
}//end class

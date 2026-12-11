<?php

/**
 * Golden tests for CatalogRegistryService over the shipped seed fragments:
 * the collected catalog, every seed payload, and the status of every mechanism.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/connector-catalog/spec.md#requirement-the-store-lists-templates-it-does-not-install-req-ccx-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CatalogRegistryService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Integration\IntegrationRegistry;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Pins the catalog and the seed lookups by digest, and the status matrix.
 */
class CatalogRegistrySeedGoldenTest extends TestCase {

	/**
	 * The service over the shipped fragments and templates.
	 *
	 * @param IAppConfig|null      $appConfig     The app config.
	 * @param OrObjectService|null $objectService The object service.
	 * @param LoggerInterface|null $logger        The logger.
	 *
	 * @return CatalogRegistryService
	 */
	private function service(?IAppConfig $appConfig = null, ?OrObjectService $objectService = null, ?LoggerInterface $logger = null): CatalogRegistryService {
		return new CatalogRegistryService(
			new IntegrationRegistry(new NullLogger()),
			$objectService ?? $this->createMock(OrObjectService::class),
			$appConfig ?? $this->createMock(IAppConfig::class),
			$logger ?? new NullLogger()
		);

	}//end service()

	/**
	 * The collected catalog, and no warning, are as before.
	 *
	 * @return void
	 */
	public function testCollectIsUnchanged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$entries = $this->service(logger: $logger)->collect();

		$this->assertSame(
			expected: '469eaa3cfd846c6b6a7009644074f6ff2bab5401cb7e17fa158ede6c62d7b30e',
			actual: hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR))
		);

	}//end testCollectIsUnchanged()

	/**
	 * The ECB reference rates are listed under Bank (sources-ecb-exchange-rates D4).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-21-sources-ecb-exchange-rates/specs/exchange-rate-source/spec.md#requirement-the-ecb-reference-rates-are-stored-every-working-day-req-fx-001
	 */
	public function testTheEcbRatesAreListedUnderBank(): void {
		$entries = array_values(array_filter(
			$this->service()->collect(),
			static fn (array $entry): bool => $entry['slug'] === 'source-template:ecb-eurofxref-daily'
		));

		$this->assertCount(1, $entries);
		$this->assertSame('Bank', $entries[0]['category']);
		$this->assertSame('ecb-eurofxref-daily', $entries[0]['sourceTemplateSlug']);

	}//end testTheEcbRatesAreListedUnderBank()

	/**
	 * The SBB training company source is listed as a mock-seeded source (sources-sbb-training-company-lookup).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function testTheSbbSourceIsListedAsMockSeeded(): void {
		$entries = array_values(array_filter(
			$this->service()->collect(),
			static fn (array $entry): bool => $entry['slug'] === 'source-template:sbb'
		));

		$this->assertCount(expectedCount: 1, haystack: $entries);
		$this->assertSame(expected: 'mock-seeded', actual: $entries[0]['mechanism']);
		$this->assertSame(expected: 'sbb', actual: $entries[0]['sourceTemplateSlug']);

	}//end testTheSbbSourceIsListedAsMockSeeded()

	/**
	 * The AFAS HR source is listed under Education data, beside humaniq's people feed (connectors-hr-learner-profiles D5).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-connectors-hr-learner-profiles/specs/hr-learner-profile-feed/spec.md#requirement-the-hr-templates-ship-dormant-and-need-the-lookup-allowlist-req-hlp-003
	 */
	public function testTheAfasHrSourceIsListedUnderEducationData(): void {
		$entries = array_values(array_filter(
			$this->service()->collect(),
			static fn (array $entry): bool => $entry['slug'] === 'source-template:afas-profit-hr'
		));

		$this->assertCount(expectedCount: 1, haystack: $entries);
		$this->assertSame(expected: 'Education data', actual: $entries[0]['category']);
		$this->assertSame(expected: 'afas-profit-hr', actual: $entries[0]['sourceTemplateSlug']);

	}//end testTheAfasHrSourceIsListedUnderEducationData()

	/**
	 * The TED source is listed like the other gathering sources
	 * (native-data-gathering-provider, Wave 1).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-native-data-gathering-provider/tasks.md#wave-1--enable-drafts-unblocked-by-now-landed-capabilities
	 */
	public function testTheTedSourceIsListedLikeTheOtherGatheringSources(): void {
		$entries = array_values(array_filter(
			$this->service()->collect(),
			static fn (array $entry): bool => $entry['slug'] === 'source-template:ted-eu'
		));

		$this->assertCount(expectedCount: 1, haystack: $entries);
		$this->assertSame(expected: 'API integrations', actual: $entries[0]['category']);
		$this->assertSame(expected: 'ted-eu', actual: $entries[0]['sourceTemplateSlug']);

	}//end testTheTedSourceIsListedLikeTheOtherGatheringSources()

	/**
	 * Every seed payload, and the misses, are as before.
	 *
	 * @return void
	 */
	public function testSeedPayloadsAreUnchanged(): void {
		$service = $this->service();
		$payloads = [];
		foreach ($service->collect() as $entry) {
			$slug = (string)($entry['sourceTemplateSlug'] ?? '');
			if ($slug !== '') {
				$payloads[$slug] = $service->findSeedSourcePayload($slug);
			}
		}

		$payloads['no-such-seed'] = $service->findSeedSourcePayload('no-such-seed');
		$payloads[''] = $service->findSeedSourcePayload('');

		$this->assertNull($payloads['no-such-seed']);
		$this->assertSame(
			expected: '4dcc1a9629f7c28945116a5f0961c0bf45f9e4244d7b1fb98e30b9931f10f92c',
			actual: hash('sha256', json_encode($payloads, JSON_THROW_ON_ERROR))
		);

	}//end testSeedPayloadsAreUnchanged()

	/**
	 * Each entry, the configured flag value, the found source, and its status.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string,2:array<string,mixed>|null,3:string}>
	 */
	public static function statuses(): array {
		return [
			'flag without key' => [['mechanism' => 'flag-gated'], '1', null, 'dormant'],
			'flag on' => [['mechanism' => 'flag-gated', 'flagKey' => 'k'], '1', null, 'available'],
			'flag TRUE' => [['mechanism' => 'flag-gated', 'flagKey' => 'k'], 'TRUE', null, 'available'],
			'flag off' => [['mechanism' => 'flag-gated', 'flagKey' => 'k'], 'yes', null, 'dormant'],
			'seed without slug' => [['mechanism' => 'mock-seeded'], '', ['slug' => 's', 'isEnabled' => true], 'dormant'],
			'seed missing' => [['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 'other'], '', ['slug' => 's', 'isEnabled' => true], 'dormant'],
			'seed enabled' => [['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 's'], '', ['slug' => 's', 'isEnabled' => true], 'available'],
			'seed disabled' => [['mechanism' => 'mock-seeded', 'sourceTemplateSlug' => 's'], '', ['slug' => 's', 'isEnabled' => 1], 'dormant'],
			'fallback on' => [['_fallbackEnabled' => true], '', null, 'available'],
			'fallback off' => [['mechanism' => 'always-available', '_fallbackEnabled' => 'yes'], '', null, 'dormant'],
			'fallback null' => [['_fallbackEnabled' => null], '', null, 'dormant'],
			'always' => [[], '', null, 'available'],
			'unknown mechanism' => [['mechanism' => 'other', '_fallbackEnabled' => false], '', null, 'dormant'],
		];

	}//end statuses()

	/**
	 * Each mechanism resolves its status as before.
	 *
	 * @param array<string,mixed>      $entry    The entry.
	 * @param string                   $flag     The configured flag value.
	 * @param array<string,mixed>|null $source   The seeded source the object service holds, or null.
	 * @param string                   $expected The status.
	 *
	 * @return void
	 */
	#[DataProvider('statuses')]
	public function testStatusResolves(array $entry, string $flag, ?array $source, string $expected): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($flag);
		$objectService = $this->createMock(OrObjectService::class);
		$entity = null;
		if ($source !== null) {
			$entity = new ObjectEntity();
			$entity->setObject($source);
			// The slug is the object's own (@self.slug); OpenRegister resolves it as the id (#1187).
			$entity->setSlug($source['slug']);
		}

		$objectService->method('find')->willReturnCallback(
			static fn (string $id) => ($entity !== null && $entity->getSlug() === $id) ? $entity : throw new \OCP\AppFramework\Db\DoesNotExistException($id)
		);

		$this->assertSame($expected, $this->service($appConfig, $objectService)->resolveStatus($entry));

	}//end testStatusResolves()
}//end class

<?php

/**
 * Unit tests for the Slovenian, Romanian and Croatian OCDS bulk gathering connectors.
 *
 * Reads the real `lib/Settings/register.d/slovenia-ocds-connector.json` and
 * `romania-seap-connector.json` and `croatia-eojn-connector.json` and runs their real Mappings over OCDS
 * releases in the shape the Open Contracting Partnership's exports carry.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Tests\Support\OpenRegisterMappingEngine;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Loader\ArrayLoader;

/**
 * The OCDS bulk connectors read a gzipped JSONL export in batches and map a
 * release onto the spectr tender schema, leaving absent fields out.
 *
 * @spec openspec/changes/archive/2026-12-05-native-data-gathering-provider/tasks.md#wave-1--enable-drafts-unblocked-by-now-landed-capabilities
 */
class OcdsBulkConnectorFragmentTest extends TestCase {

	/**
	 * Fragment => [country, source value].
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const FRAGMENTS = [
		'slovenia-ocds-connector.json' => ['SI', 'slovenia-ocds'],
		'romania-seap-connector.json'  => ['RO', 'romania-seap'],
		'croatia-eojn-connector.json'  => ['HR', 'croatia-eojn'],
	];

	/**
	 * The fragments as a data provider.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function fragmentProvider(): array {
		$cases = [];
		foreach (self::FRAGMENTS as $filename => [$country, $source]) {
			$cases[$filename] = [$filename, $country, $source];
		}

		return $cases;
	}//end fragmentProvider()

	/**
	 * The first 1 argument(s) of each case of fragmentProvider(), for the tests that need no more.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function fragmentProviderFirst1(): array {
		return array_map(static fn (array $case): array => array_slice($case, 0, 1), self::fragmentProvider());
	}//end fragmentProviderFirst1()

	/**
	 * A fragment's objects, by schema.
	 *
	 * @param string $filename The fragment's basename.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function objects(string $filename): array {
		$path     = __DIR__ . '/../../../lib/Settings/register.d/' . $filename;
		$fragment = json_decode(json: (string)file_get_contents(filename: $path), associative: true);
		$this->assertIsArray(actual: $fragment, message: $filename . ' must be valid JSON.');

		$bySchema = [];
		foreach ($fragment['components']['objects'] as $object) {
			$bySchema[(string)$object['@self']['schema']] = $object;
		}

		return $bySchema;
	}//end objects()

	/**
	 * A mapping service over the real Twig runtime.
	 *
	 * @return MappingService
	 */
	private function mappingService(): MappingService {
		return OpenRegisterMappingEngine::mappingService(
			test: $this,
			callService: $this->createMock(type: CallService::class),
			fileService: $this->createMock(type: FileService::class),
			objectService: $this->createMock(type: ObjectService::class),
			orObjectService: $this->createMock(type: OrObjectService::class),
			synchronizationContractService: $this->createMock(type: SynchronizationContractService::class),
		);
	}//end mappingService()

	/**
	 * The Synchronization reads the bulk file as JSONL, without pages, and the
	 * Job ships disabled above version 1.0.0.
	 *
	 * @param string $filename The fragment's basename.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('fragmentProviderFirst1')]
	public function testTheExportIsReadAsJsonlAndTheJobShipsDisabled(string $filename): void {
		$objects      = $this->objects(filename: $filename);
		$sourceConfig = $objects['synchronization']['sourceConfig'];

		$this->assertTrue(condition: $objects['source']['isEnabled']);
		$this->assertSame(expected: 'jsonl', actual: $sourceConfig['format']);
		$this->assertFalse(condition: $sourceConfig['usesPagination']);
		$this->assertSame(expected: 'ocid', actual: $sourceConfig['idPosition']);
		$this->assertFalse(condition: $objects['job']['isEnabled']);
		$this->assertTrue(condition: version_compare(version1: (string)$objects['job']['version'], version2: '1.0.0', operator: '>'));

	}//end testTheExportIsReadAsJsonlAndTheJobShipsDisabled()

	/**
	 * A full release maps onto the tender schema: the date part of the
	 * tender period's start, the CPV code as an array, the value as text.
	 *
	 * @param string $filename The fragment's basename.
	 * @param string $country  The country the connector writes.
	 * @param string $source   The source value the connector writes.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('fragmentProvider')]
	public function testAFullReleaseMapsOntoTheTender(string $filename, string $country, string $source): void {
		$release = [
			'ocid'   => 'ocds-70d2nz-00063171',
			'date'   => '2007-07-05T00:00:00.000Z',
			'buyer'  => ['name' => 'Primaria Municipiului Galati'],
			'tender' => [
				'title'                   => 'Furnizare echipamente',
				'description'             => 'Echipamente IT',
				'tenderPeriod'            => ['startDate' => '2007-03-01T00:00:00.000Z', 'endDate' => '2007-04-26T00:00:00.000Z'],
				'value'                   => ['amount' => 220000, 'currency' => 'RON'],
				'mainProcurementCategory' => 'goods',
				'items'                   => [['classification' => ['id' => '36123000', 'scheme' => 'CPV']]],
			],
		];

		$tender = $this->mappingService()->executeMapping(mapping: $this->objects(filename: $filename)['mapping'], input: $release);

		$this->assertSame(expected: 'ocds-70d2nz-00063171', actual: $tender['sourceRef']);
		$this->assertSame(expected: $source, actual: $tender['source']);
		$this->assertSame(expected: $country, actual: $tender['country']);
		$this->assertSame(expected: 'Furnizare echipamente', actual: $tender['title']);
		$this->assertSame(expected: 'Primaria Municipiului Galati', actual: $tender['organisation']);
		$this->assertSame(expected: '2007-03-01', actual: $tender['publicationDate']);
		$this->assertSame(expected: '2007-04-26T00:00:00.000Z', actual: $tender['closingDate']);
		$this->assertSame(expected: '220000', actual: (string)$tender['estimatedValue']);
		$this->assertSame(expected: ['36123000'], actual: $tender['cpvCodes']);
		$this->assertSame(expected: 'goods', actual: $tender['typeOpdracht']);

	}//end testAFullReleaseMapsOntoTheTender()

	/**
	 * A sparse release (no title, no tender period, no value), as many in the
	 * exports are, falls back to the release date and a generated title, and
	 * leaves the absent fields out instead of writing an empty string the
	 * tender schema's date formats refuse.
	 *
	 * @param string $filename The fragment's basename.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('fragmentProviderFirst1')]
	public function testASparseReleaseLeavesAbsentFieldsOut(string $filename): void {
		$release = [
			'ocid'   => 'ocds-70d2nz-000ee428',
			'date'   => '2006-01-01T00:00:00.000Z',
			'tender' => [
				'mainProcurementCategory' => 'goods',
				'items'                   => [['classification' => ['id' => '28824200', 'scheme' => 'CPV']]],
			],
		];

		$tender = $this->mappingService()->executeMapping(mapping: $this->objects(filename: $filename)['mapping'], input: $release);

		$this->assertStringEndsWith(suffix: 'ocds-70d2nz-000ee428', string: $tender['title']);
		$this->assertSame(expected: '2006-01-01', actual: $tender['publicationDate']);
		foreach (['closingDate', 'estimatedValue', 'description', 'organisation'] as $absent) {
			$this->assertArrayNotHasKey(key: $absent, array: $tender, message: $absent);
		}

	}//end testASparseReleaseLeavesAbsentFieldsOut()

}//end class

<?php

/**
 * Unit tests for the Estonian procurement register (RHR) connector draft.
 *
 * Runs the real `SynchronizationService::xmlToArray()` over an eForms
 * ContractNotice in the register's shape, then the real Mapping of
 * `lib/Settings/register.d/estonia-rhr-connector.json` over the result.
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
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SimpleXMLElement;
use Twig\Loader\ArrayLoader;

/**
 * An eForms notice converts to an array the Mapping can read, and maps onto
 * the spectr tender schema's formats.
 *
 * @spec openspec/changes/archive/2026-12-05-native-data-gathering-provider/tasks.md#wave-1--enable-drafts-unblocked-by-now-landed-capabilities
 */
class EstoniaRhrConnectorFragmentTest extends TestCase {

	/**
	 * Two notices: one with a single lot, one with two lots.
	 */
	private const XML = '<OPEN-DATA>'
		. '<ContractNotice xmlns="urn:oasis:names:specification:ubl:schema:xsd:ContractNotice-2"'
		. ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"'
		. ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">'
		. '<cbc:ID schemeName="notice-id">aaa-111</cbc:ID><cbc:IssueDate>2026-10-28+02:00</cbc:IssueDate>'
		. '<cac:TenderingProcess>'
		. '<cbc:ProcedureCode listName="procurement-procedure-type">open</cbc:ProcedureCode>'
		. '</cac:TenderingProcess>'
		. '<cac:ProcurementProject><cbc:Name languageID="EST">Kontoritarbed</cbc:Name>'
		. '<cbc:Description languageID="EST">Kontoritarvete ost</cbc:Description>'
		. '<cac:MainCommodityClassification>'
		. '<cbc:ItemClassificationCode listName="cpv">30197000</cbc:ItemClassificationCode>'
		. '</cac:MainCommodityClassification>'
		. '</cac:ProcurementProject>'
		. '<cac:ProcurementProjectLot><cbc:ID schemeName="Lot">LOT-0001</cbc:ID>'
		. '<cac:TenderingProcess><cac:TenderSubmissionDeadlinePeriod><cbc:EndDate>2026-11-11+02:00</cbc:EndDate>'
		. '<cbc:EndTime>12:00:00+02:00</cbc:EndTime></cac:TenderSubmissionDeadlinePeriod></cac:TenderingProcess>'
		. '<cac:TenderingTerms><cac:CallForTendersDocumentReference><cac:Attachment><cac:ExternalReference>'
		. '<cbc:URI>https://riigihanked.riik.ee/rhr-web/#/procurement/1/documents</cbc:URI>'
		. '</cac:ExternalReference></cac:Attachment></cac:CallForTendersDocumentReference></cac:TenderingTerms>'
		. '</cac:ProcurementProjectLot></ContractNotice>'
		. '<ContractNotice xmlns="urn:oasis:names:specification:ubl:schema:xsd:ContractNotice-2"'
		. ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"'
		. ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">'
		. '<cbc:ID schemeName="notice-id">bbb-222</cbc:ID><cbc:IssueDate>2026-10-29+02:00</cbc:IssueDate>'
		. '<cac:ProcurementProject><cbc:Name languageID="EST">Ehitus</cbc:Name></cac:ProcurementProject>'
		. '<cac:ProcurementProjectLot><cac:TenderingProcess><cac:TenderSubmissionDeadlinePeriod>'
		. '<cbc:EndDate>2026-12-01+02:00</cbc:EndDate></cac:TenderSubmissionDeadlinePeriod></cac:TenderingProcess></cac:ProcurementProjectLot>'
		. '<cac:ProcurementProjectLot><cac:TenderingProcess><cac:TenderSubmissionDeadlinePeriod>'
		. '<cbc:EndDate>2026-12-15+02:00</cbc:EndDate></cac:TenderSubmissionDeadlinePeriod></cac:TenderingProcess></cac:ProcurementProjectLot>'
		. '</ContractNotice></OPEN-DATA>';

	/**
	 * The fragment's objects, by schema.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function objects(): array {
		$path     = __DIR__ . '/../../../lib/Settings/register.d/estonia-rhr-connector.json';
		$fragment = json_decode(json: (string)file_get_contents(filename: $path), associative: true);
		$this->assertIsArray(actual: $fragment, message: 'estonia-rhr-connector.json must be valid JSON.');

		$bySchema = [];
		foreach ($fragment['components']['objects'] as $object) {
			$bySchema[(string)$object['@self']['schema']] = $object;
		}

		return $bySchema;
	}//end objects()

	/**
	 * The notices as the engine sees them after its XML fallback.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function notices(): array {
		$reflection = new ReflectionClass(objectOrClass: SynchronizationService::class);
		$converted  = $reflection->getMethod(name: 'xmlToArray')->invokeArgs(
			object: $reflection->newInstanceWithoutConstructor(),
			args: [new SimpleXMLElement(data: self::XML)]
		);

		return $converted[$this->objects()['synchronization']['sourceConfig']['resultsPosition']];
	}//end notices()

	/**
	 * A tender, mapped by the fragment's own Mapping.
	 *
	 * @param array<string, mixed> $notice The converted notice.
	 *
	 * @return array<string, mixed>
	 */
	private function map(array $notice): array {
		$service = OpenRegisterMappingEngine::mappingService(
			test: $this,
			callService: $this->createMock(originalClassName: CallService::class),
			fileService: $this->createMock(originalClassName: FileService::class),
			objectService: $this->createMock(originalClassName: ObjectService::class),
			orObjectService: $this->createMock(originalClassName: OrObjectService::class),
			synchronizationContractService: $this->createMock(originalClassName: SynchronizationContractService::class),
		);

		return $service->executeMapping(mapping: $this->objects()['mapping'], input: $notice);
	}//end map()

	/**
	 * The draft ships with its Source and Job off.
	 *
	 * @return void
	 */
	public function testTheDraftShipsDisabled(): void {
		$this->assertFalse(condition: $this->objects()['source']['isEnabled']);
		$this->assertFalse(condition: $this->objects()['job']['isEnabled']);

	}//end testTheDraftShipsDisabled()

	/**
	 * A single-lot notice maps with its id, dates as the schema's formats,
	 * its CPV code and its tender URL.
	 *
	 * @return void
	 */
	public function testASingleLotNoticeMapsOntoTheTender(): void {
		$notices = $this->notices();
		$this->assertCount(expectedCount: 2, haystack: $notices);

		$tender = $this->map(notice: $notices[0]);

		$this->assertSame(expected: 'aaa-111', actual: $tender['sourceRef']);
		$this->assertSame(expected: 'Kontoritarbed', actual: $tender['title']);
		$this->assertSame(expected: 'Kontoritarvete ost', actual: $tender['description']);
		$this->assertSame(expected: '2026-10-28', actual: $tender['publicationDate']);
		$this->assertSame(expected: '2026-11-11T12:00:00+02:00', actual: $tender['closingDate']);
		$this->assertSame(expected: ['30197000'], actual: $tender['cpvCodes']);
		$this->assertSame(expected: 'open', actual: $tender['procedure']);
		$this->assertSame(expected: 'https://riigihanked.riik.ee/rhr-web/#/procurement/1/documents', actual: $tender['tenderUrl']);

	}//end testASingleLotNoticeMapsOntoTheTender()

	/**
	 * A notice with two lots takes the first lot's deadline, at the start of
	 * the day with the day's offset when no time is given, and leaves the
	 * absent fields out.
	 *
	 * @return void
	 */
	public function testAMultiLotNoticeTakesTheFirstLot(): void {
		$tender = $this->map(notice: $this->notices()[1]);

		$this->assertSame(expected: 'bbb-222', actual: $tender['sourceRef']);
		$this->assertSame(expected: '2026-12-01T00:00:00+02:00', actual: $tender['closingDate']);
		$this->assertArrayNotHasKey(key: 'tenderUrl', array: $tender);
		$this->assertArrayNotHasKey(key: 'description', array: $tender);

	}//end testAMultiLotNoticeTakesTheFirstLot()

}//end class

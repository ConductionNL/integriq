<?php

/**
 * Unit tests for the TED (Tenders Electronic Daily) gathering connector.
 *
 * Reads the real `lib/Settings/register.d/ted-eu-connector.json` and runs its
 * real pieces: the POST body the Source sends, the page number
 * `CallService::applyBodyPagination()` writes into that body for page two, and
 * the Mapping over a notice in the shape TED's v3 search answers with.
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
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Twig\Loader\ArrayLoader;

/**
 * The TED connector pages through its POST body, newest first, and maps a
 * notice onto the spectr tender schema's formats.
 *
 * @spec openspec/changes/archive/2026-12-05-native-data-gathering-provider/tasks.md#wave-1--enable-drafts-unblocked-by-now-landed-capabilities
 */
class TedEuConnectorFragmentTest extends TestCase {

	/**
	 * The fragment's path.
	 */
	private const FRAGMENT = __DIR__ . '/../../../lib/Settings/register.d/ted-eu-connector.json';

	/**
	 * The fragment's objects, by schema.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function objects(): array {
		$fragment = json_decode(json: (string)file_get_contents(filename: self::FRAGMENT), associative: true);
		$this->assertIsArray(actual: $fragment, message: 'ted-eu-connector.json must be valid JSON.');

		$bySchema = [];
		foreach ($fragment['components']['objects'] as $object) {
			$bySchema[(string)$object['@self']['schema']] = $object;
		}

		return $bySchema;
	}//end objects()

	/**
	 * The Source's search body, decoded.
	 *
	 * @return array<string, mixed>
	 */
	private function body(): array {
		$body = json_decode(json: (string)$this->objects()['source']['configuration']['body'], associative: true);
		$this->assertIsArray(actual: $body, message: 'The Source body must be a JSON object.');

		return $body;
	}//end body()

	/**
	 * The Source posts a static JSON body that starts at page 1 and sorts by
	 * publication number, newest first: unsorted, TED answers oldest first,
	 * and sorted by publication date it pages unstably because most notices
	 * of a day share that date.
	 *
	 * @return void
	 */
	public function testTheSourcePostsABodyThatSortsNewestFirstByPublicationNumber(): void {
		$source = $this->objects()['source'];
		$body   = $this->body();

		$this->assertTrue(condition: $source['isEnabled']);
		$this->assertSame(expected: 'integriq', actual: $source['@self']['register']);
		$this->assertSame(expected: 'POST', actual: $source['configuration']['listMethod']);
		$this->assertSame(expected: 1, actual: $body['page']);
		$this->assertGreaterThan(expected: 0, actual: $body['limit']);
		$this->assertStringEndsWith(suffix: 'SORT BY publication-number DESC', string: $body['query']);

	}//end testTheSourcePostsABodyThatSortsNewestFirstByPublicationNumber()

	/**
	 * The Synchronization pages through the body, more than one page per run.
	 *
	 * @return void
	 */
	public function testTheSynchronizationPagesThroughTheBody(): void {
		$sourceConfig = $this->objects()['synchronization']['sourceConfig'];

		$this->assertTrue(condition: $sourceConfig['usesPagination']);
		$this->assertSame(expected: 'body', actual: $sourceConfig['paginationIn']);
		$this->assertSame(expected: 'page', actual: $sourceConfig['paginationQuery']);
		$this->assertGreaterThan(expected: 1, actual: $sourceConfig['maxPages']);

	}//end testTheSynchronizationPagesThroughTheBody()

	/**
	 * Page two is written into the Source's own body, and nothing else in
	 * the body changes, so the query and its sort stay on every page.
	 *
	 * @return void
	 */
	public function testPageTwoIsWrittenIntoTheSourceBody(): void {
		$sourceConfig = $this->objects()['synchronization']['sourceConfig'];
		$reflection  = new ReflectionClass(objectOrClass: CallService::class);
		$callService = $reflection->newInstanceWithoutConstructor();
		$apply       = $reflection->getMethod(name: 'applyBodyPagination');
		$apply->setAccessible(accessible: true);

		$config = $apply->invokeArgs(
			object: $callService,
			args: [
				[
					'body'       => $this->objects()['source']['configuration']['body'],
					'pagination' => [
						'paginationQuery' => $sourceConfig['paginationQuery'],
						'paginationIn'    => $sourceConfig['paginationIn'],
						'page'            => 2,
					],
				],
			]
		);

		$expected         = $this->body();
		$expected['page'] = 2;
		$this->assertSame(expected: $expected, actual: json_decode(json: $config['body'], associative: true));

	}//end testPageTwoIsWrittenIntoTheSourceBody()

	/**
	 * The Job ships disabled, above version 1.0.0, like the Wave-0 jobs: an
	 * administrator opts in to the external feed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/native-data-gathering-provider/spec.md#scenario-a-live-verified-connector-ships-with-its-job-disabled
	 */
	public function testTheJobShipsDisabled(): void {
		$job = $this->objects()['job'];

		$this->assertFalse(condition: $job['isEnabled']);
		$this->assertTrue(condition: version_compare(version1: (string)$job['version'], version2: '1.0.0', operator: '>'));
		$this->assertSame(expected: 'ted-eu-to-spectr-tender', actual: $job['arguments']['synchronizationId']);

	}//end testTheJobShipsDisabled()

	/**
	 * A mapping service over the real Twig runtime.
	 *
	 * @return MappingService
	 */
	private function mappingService(): MappingService {
		return OpenRegisterMappingEngine::mappingService(
			test: $this,
			callService: $this->createMock(originalClassName: CallService::class),
			fileService: $this->createMock(originalClassName: FileService::class),
			objectService: $this->createMock(originalClassName: ObjectService::class),
			orObjectService: $this->createMock(originalClassName: OrObjectService::class),
			synchronizationContractService: $this->createMock(originalClassName: SynchronizationContractService::class),
		);
	}//end mappingService()

	/**
	 * A notice as TED's v3 search answers it: dates with an offset, the
	 * buyer's country as a three-letter code, texts per language.
	 *
	 * @return array<string, mixed>
	 */
	private function notice(): array {
		return [
			'publication-number'               => '831110-2026',
			'notice-title'                     => ['pol' => 'Budowa systemu bezpieczeństwa'],
			'buyer-name'                       => ['pol' => ['Tyskie Linie Trolejbusowe']],
			'buyer-country'                    => ['POL'],
			'description-proc'                 => ['pol' => 'Przedmiotem zamówienia jest budowa systemu.'],
			'publication-date'                 => '2026-11-30+01:00',
			'deadline-receipt-tender-date-lot' => ['2027-01-04+01:00'],
			'classification-cpv'               => ['72260000', '31682210'],
			'contract-nature'                  => ['supplies'],
			'procedure-type'                   => 'open',
			'links'                            => ['xml' => ['MUL' => 'https://ted.europa.eu/en/notice/831110-2026/xml']],
		];
	}//end notice()

	/**
	 * A notice maps onto the tender schema's formats: the publication date as
	 * a `date`, the deadline as a `date-time`, the two-letter country, and the
	 * first language's text.
	 *
	 * @return void
	 */
	public function testANoticeMapsOntoTheTenderFormats(): void {
		$tender = $this->mappingService()->executeMapping(
			mapping: $this->objects()['mapping'],
			input: $this->notice()
		);

		$this->assertSame(expected: '831110-2026', actual: $tender['sourceRef']);
		$this->assertSame(expected: 'TED-831110-2026', actual: $tender['publicatieId']);
		$this->assertSame(expected: 'Budowa systemu bezpieczeństwa', actual: $tender['title']);
		$this->assertSame(expected: 'Tyskie Linie Trolejbusowe', actual: $tender['organisation']);
		$this->assertSame(expected: 'Przedmiotem zamówienia jest budowa systemu.', actual: $tender['description']);
		$this->assertSame(expected: 'PL', actual: $tender['country']);
		$this->assertSame(expected: '2026-11-30', actual: $tender['publicationDate']);
		$this->assertSame(expected: '2027-01-04T00:00:00+01:00', actual: $tender['closingDate']);
		$this->assertSame(expected: ['72260000', '31682210'], actual: $tender['cpvCodes']);
		$this->assertSame(expected: 'supplies', actual: $tender['typeOpdracht']);
		$this->assertTrue(condition: $tender['isEuropean']);
		$this->assertSame(expected: 'https://ted.europa.eu/en/notice/831110-2026/xml', actual: $tender['tenderUrl']);

	}//end testANoticeMapsOntoTheTenderFormats()

	/**
	 * Countries whose two-letter code is not the first two letters of the
	 * three-letter one map through the table; a code outside the table falls
	 * back to its first two letters.
	 *
	 * @return void
	 */
	public function testTheCountryTableCoversCodesThatDoNotTruncate(): void {
		$expected = ['AUT' => 'AT', 'EST' => 'EE', 'SWE' => 'SE', 'PRT' => 'PT', 'SVN' => 'SI', 'SRB' => 'RS', 'NLD' => 'NL', 'XYZ' => 'XY'];

		foreach ($expected as $code => $country) {
			$notice = $this->notice();
			$notice['buyer-country'] = [$code];
			$tender = $this->mappingService()->executeMapping(mapping: $this->objects()['mapping'], input: $notice);
			$this->assertSame(expected: $country, actual: $tender['country'], message: $code);
		}

	}//end testTheCountryTableCoversCodesThatDoNotTruncate()

	/**
	 * A notice without a deadline, a description or a buyer country leaves
	 * those fields out instead of writing an empty string the schema's
	 * formats refuse, or the field's path as text.
	 *
	 * @return void
	 */
	public function testAbsentOptionalFieldsAreLeftOut(): void {
		$notice = $this->notice();
		unset($notice['deadline-receipt-tender-date-lot'], $notice['description-proc'], $notice['buyer-country']);

		$tender = $this->mappingService()->executeMapping(mapping: $this->objects()['mapping'], input: $notice);

		$this->assertArrayNotHasKey(key: 'closingDate', array: $tender);
		$this->assertArrayNotHasKey(key: 'description', array: $tender);
		$this->assertArrayNotHasKey(key: 'country', array: $tender);
		$this->assertStringNotContainsString(needle: 'deadline-receipt', haystack: (string)json_encode(value: $tender));

	}//end testAbsentOptionalFieldsAreLeftOut()

}//end class

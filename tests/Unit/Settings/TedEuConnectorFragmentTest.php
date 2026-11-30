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
 * @spec openspec/changes/native-data-gathering-provider/tasks.md#wave-1--enable-drafts-unblocked-by-now-landed-capabilities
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
		$fragment = json_decode((string)file_get_contents(self::FRAGMENT), true);
		$this->assertIsArray($fragment, 'ted-eu-connector.json must be valid JSON.');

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
		$body = json_decode((string)$this->objects()['source']['configuration']['body'], true);
		$this->assertIsArray($body, 'The Source body must be a JSON object.');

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

		$this->assertTrue($source['isEnabled']);
		$this->assertSame('integriq', $source['@self']['register']);
		$this->assertSame('POST', $source['configuration']['listMethod']);
		$this->assertSame(1, $body['page']);
		$this->assertGreaterThan(0, $body['limit']);
		$this->assertStringEndsWith('SORT BY publication-number DESC', $body['query']);

	}//end testTheSourcePostsABodyThatSortsNewestFirstByPublicationNumber()

	/**
	 * The Synchronization pages through the body, more than one page per run.
	 *
	 * @return void
	 */
	public function testTheSynchronizationPagesThroughTheBody(): void {
		$sourceConfig = $this->objects()['synchronization']['sourceConfig'];

		$this->assertTrue($sourceConfig['usesPagination']);
		$this->assertSame('body', $sourceConfig['paginationIn']);
		$this->assertSame('page', $sourceConfig['paginationQuery']);
		$this->assertGreaterThan(1, $sourceConfig['maxPages']);

	}//end testTheSynchronizationPagesThroughTheBody()

	/**
	 * Page two is written into the Source's own body, and nothing else in
	 * the body changes, so the query and its sort stay on every page.
	 *
	 * @return void
	 */
	public function testPageTwoIsWrittenIntoTheSourceBody(): void {
		$sourceConfig = $this->objects()['synchronization']['sourceConfig'];
		$callService  = (new ReflectionClass(CallService::class))->newInstanceWithoutConstructor();
		$method       = new ReflectionClass(CallService::class);
		$apply        = $method->getMethod('applyBodyPagination');
		$apply->setAccessible(true);

		$config = $apply->invoke(
			$callService,
			[
				'body'       => $this->objects()['source']['configuration']['body'],
				'pagination' => [
					'paginationQuery' => $sourceConfig['paginationQuery'],
					'paginationIn'    => $sourceConfig['paginationIn'],
					'page'            => 2,
				],
			]
		);

		$expected         = $this->body();
		$expected['page'] = 2;
		$this->assertSame($expected, json_decode($config['body'], true));

	}//end testPageTwoIsWrittenIntoTheSourceBody()

	/**
	 * The Job ships disabled, above version 1.0.0, like the Wave-0 jobs: an
	 * administrator opts in to the external feed.
	 *
	 * @return void
	 */
	public function testTheJobShipsDisabled(): void {
		$job = $this->objects()['job'];

		$this->assertFalse($job['isEnabled']);
		$this->assertTrue(version_compare((string)$job['version'], '1.0.0', '>'));
		$this->assertSame('ted-eu-to-spectr-tender', $job['arguments']['synchronizationId']);

	}//end testTheJobShipsDisabled()

	/**
	 * A mapping service over the real Twig runtime.
	 *
	 * @return MappingService
	 */
	private function mappingService(): MappingService {
		return new MappingService(
			new ArrayLoader([]),
			$this->createMock(CallService::class),
			$this->createMock(FileService::class),
			$this->createMock(ObjectService::class),
			$this->createMock(OrObjectService::class),
			$this->createMock(SynchronizationContractService::class),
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

		$this->assertSame('831110-2026', $tender['sourceRef']);
		$this->assertSame('TED-831110-2026', $tender['publicatieId']);
		$this->assertSame('Budowa systemu bezpieczeństwa', $tender['title']);
		$this->assertSame('Tyskie Linie Trolejbusowe', $tender['organisation']);
		$this->assertSame('Przedmiotem zamówienia jest budowa systemu.', $tender['description']);
		$this->assertSame('PL', $tender['country']);
		$this->assertSame('2026-11-30', $tender['publicationDate']);
		$this->assertSame('2027-01-04T00:00:00+01:00', $tender['closingDate']);
		$this->assertSame(['72260000', '31682210'], $tender['cpvCodes']);
		$this->assertSame('supplies', $tender['typeOpdracht']);
		$this->assertTrue($tender['isEuropean']);
		$this->assertSame('https://ted.europa.eu/en/notice/831110-2026/xml', $tender['tenderUrl']);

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
			$this->assertSame($country, $tender['country'], $code);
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

		$this->assertArrayNotHasKey('closingDate', $tender);
		$this->assertArrayNotHasKey('description', $tender);
		$this->assertArrayNotHasKey('country', $tender);
		$this->assertStringNotContainsString('deadline-receipt', json_encode($tender));

	}//end testAbsentOptionalFieldsAreLeftOut()

}//end class

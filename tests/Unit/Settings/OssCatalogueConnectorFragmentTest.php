<?php

/**
 * Unit tests for the four open-source catalogue gathering connectors.
 *
 * Reads the real `lib/Settings/register.d/awesome-selfhosted-connector.json`,
 * `openalternative-connector.json`, `don-oss-register-connector.json` and
 * `wikipedia-comparisons-connector.json`, parses a body in the shape each
 * live page served on 30 Nov 2026 with the engine's own markdown and HTML
 * parsers, and runs each fragment's real Mapping over the records.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Twig\Loader\ArrayLoader;

/**
 * The catalogue connectors read a markdown list or an HTML listing and write
 * one spectr ossProduct row per catalogue entry, never a competitor row.
 *
 * @spec openspec/changes/archive/2026-12-05-native-data-gathering-provider/tasks.md#wave-1--enable-drafts-unblocked-by-now-landed-capabilities
 */
class OssCatalogueConnectorFragmentTest extends TestCase {

	/**
	 * Fragment => the `source` value its rows carry.
	 *
	 * @var array<string, string>
	 */
	private const FRAGMENTS = [
		'awesome-selfhosted-connector.json'    => 'awesome_selfhosted',
		'openalternative-connector.json'       => 'openalternative',
		'don-oss-register-connector.json'      => 'don_oss_register',
		'wikipedia-comparisons-connector.json' => 'wikipedia_comparisons',
	];

	/**
	 * The fields spectr ossProduct requires.
	 *
	 * @var array<int, string>
	 */
	private const REQUIRED = ['sourceRef', 'displayName', 'name', 'url', 'source'];

	/**
	 * The fragments as a data provider.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function fragmentProvider(): array {
		$cases = [];
		foreach (self::FRAGMENTS as $filename => $source) {
			$cases[$filename] = [$filename, $source];
		}

		return $cases;
	}//end fragmentProvider()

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
			callService: $this->createMock(originalClassName: CallService::class),
			fileService: $this->createMock(originalClassName: FileService::class),
			objectService: $this->createMock(originalClassName: ObjectService::class),
			orObjectService: $this->createMock(originalClassName: OrObjectService::class),
			synchronizationContractService: $this->createMock(originalClassName: SynchronizationContractService::class),
		);
	}//end mappingService()

	/**
	 * A description paragraph, or nothing for an empty description.
	 *
	 * @param string $text The description.
	 *
	 * @return string The paragraph markup.
	 */
	private static function paragraph(string $text): string {
		if ($text === '') {
			return '';
		}

		return '<p>' . $text . '</p>';
	}//end paragraph()

	/**
	 * Parses a body the way the engine does for the fragment's Source format.
	 *
	 * @param string $filename The fragment's basename.
	 * @param string $body     The response body.
	 *
	 * @return array<int, array<string, mixed>> The records.
	 */
	private function parse(string $filename, string $body): array {
		$configuration = $this->objects(filename: $filename)['source']['configuration'];
		$reflection    = new ReflectionClass(objectOrClass: SynchronizationService::class);
		$service       = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty(name: 'logger')->setValue($service, new NullLogger());

		if ($configuration['format'] === 'markdown') {
			return $reflection->getMethod(name: 'parseMarkdownResponse')->invoke($service, $body);
		}

		return $reflection->getMethod(name: 'parseHtmlResponse')->invoke($service, $body, $configuration);
	}//end parse()

	/**
	 * Parses, applies the synchronization's conditions, and maps.
	 *
	 * @param string $filename The fragment's basename.
	 * @param string $body     The response body.
	 *
	 * @return array<int, array<string, mixed>> The rows the synchronization writes.
	 */
	private function rows(string $filename, string $body): array {
		$objects    = $this->objects(filename: $filename);
		$conditions = ($objects['synchronization']['conditions'] ?? []);
		$holds      = new ReflectionMethod(objectOrMethod: SynchronizationService::class, method: 'conditionsHold');

		$rows = [];
		foreach ($this->parse(filename: $filename, body: $body) as $record) {
			if ($holds->invoke(null, $conditions, $record) === false) {
				continue;
			}

			$rows[] = $this->mappingService()->executeMapping(mapping: $objects['mapping'], input: $record);
		}

		return $rows;
	}//end rows()

	/**
	 * Every connector writes spectr ossProduct, never competitor; its Source is
	 * on, its weekly Job ships off, and it names its rows' catalogue.
	 *
	 * @param string $filename The fragment's basename.
	 * @param string $source   The source value the rows carry.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('fragmentProvider')]
	public function testTheConnectorWritesOssProductAndItsJobShipsOff(string $filename, string $source): void {
		$objects = $this->objects(filename: $filename);

		$this->assertSame(expected: 'spectr/ossProduct', actual: $objects['synchronization']['targetId']);
		$this->assertTrue(condition: $objects['source']['isEnabled']);
		$this->assertFalse(condition: $objects['job']['isEnabled']);
		$this->assertSame(expected: 604800, actual: $objects['job']['interval']);
		$this->assertSame(expected: $source, actual: $objects['mapping']['mapping']['source']);
		$this->assertContains(
			needle: $objects['source']['configuration']['format'],
			haystack: ['markdown', 'html']
		);

	}//end testTheConnectorWritesOssProductAndItsJobShipsOff()

	/**
	 * The awesome-selfhosted README: one row per linked list item, the first
	 * tag as the licence; anchors, headings, prose and link-less items are
	 * skipped, and an entry without tags gets no licence.
	 *
	 * @return void
	 */
	public function testAwesomeSelfhostedListItemsBecomeRows(): void {
		$body = implode(
			"\n",
			[
				'# Awesome-Selfhosted',
				'- [Software](#software)',
				'### Analytics',
				'- [ANALOG](https://github.com/orangecoloured/analog) - Minimal analytics tool. Tracks events in a span of 10-30 days. `MIT` `Nodejs/Docker`',
				'- [Aptabase](https://aptabase.com/) - Privacy first analytics. ([Source Code](https://github.com/aptabase/aptabase)) `AGPL-3.0` `Docker`',
				'- `0BSD` - BSD Zero Clause License',
				'- [Awesome Sysadmin](https://github.com/awesome-foss/awesome-sysadmin) - Curated list of open source sysadmin resources.',
			]
		);

		$rows = $this->rows(filename: 'awesome-selfhosted-connector.json', body: $body);

		$this->assertCount(expectedCount: 3, haystack: $rows);
		$this->assertSame(expected: 'ANALOG', actual: $rows[0]['name']);
		$this->assertSame(expected: 'https://github.com/orangecoloured/analog', actual: $rows[0]['url']);
		$this->assertSame(expected: 'https://github.com/orangecoloured/analog', actual: $rows[0]['sourceRef']);
		$this->assertSame(expected: 'MIT', actual: $rows[0]['license']);
		$this->assertSame(expected: ['MIT', 'Nodejs/Docker'], actual: $rows[0]['tags']);
		$this->assertSame(
			expected: 'Minimal analytics tool. Tracks events in a span of 10-30 days.',
			actual: $rows[0]['description']
		);
		$this->assertSame(expected: 'AGPL-3.0', actual: $rows[1]['license']);
		$this->assertArrayNotHasKey(key: 'license', array: $rows[2]);
		$this->assertSame(expected: [], actual: $rows[2]['tags']);

	}//end testAwesomeSelfhostedListItemsBecomeRows()

	/**
	 * An OpenAlternative listing page: tool cards become rows with an absolute
	 * openalternative.co URL; a sponsor card (no `h3 a`) is skipped by the
	 * condition, and a page with no cards yields nothing, which ends the run.
	 *
	 * @return void
	 */
	public function testOpenAlternativeToolCardsBecomeRowsAndSponsorCardsAreSkipped(): void {
		$card = static fn (int $order, string $slug, string $name, string $text): string => implode(
			'',
			[
				'<div class="group relative flex border bg-card p-5 rounded-lg" style="order:' . $order . '">',
				'<div class="flex"><h3 class="text-xl"><a href="/' . $slug . '">',
				'<span class="absolute inset-0 z-10"></span>' . $name . '</a></h3></div>',
				'<div class="relative"><div class="w-full line-clamp-2 text-sm/normal">' . $text . '</div></div></div>',
			]
		);
		$body = '<html><body><div class="grid">'
			. $card(0, 'firecrawl', 'Firecrawl', 'Turn any website into clean, AI-ready data via API')
			. '<div class="flex border bg-card p-5" style="order:1"><p>Advertise here</p></div>'
			. $card(2, 'baserow', 'Baserow', 'No-code database and app builder you can self-host')
			. '<div class="bg-card">Newsletter</div>'
			. '</div></body></html>';

		$rows = $this->rows(filename: 'openalternative-connector.json', body: $body);

		$this->assertCount(expectedCount: 2, haystack: $rows);
		$this->assertSame(expected: 'Firecrawl', actual: $rows[0]['name']);
		$this->assertSame(expected: 'https://openalternative.co/firecrawl', actual: $rows[0]['url']);
		$this->assertSame(expected: 'https://openalternative.co/firecrawl', actual: $rows[0]['sourceRef']);
		$this->assertSame(expected: 'No-code database and app builder you can self-host', actual: $rows[1]['description']);
		$empty = $this->parse(filename: 'openalternative-connector.json', body: '<html><body><p>No tools</p></body></html>');
		$this->assertSame(expected: [], actual: $empty);

		// The synchronization schema types `conditions` as a list: an object
		// there fails the import and the synchronization never lands.
		$synchronization = $this->objects(filename: 'openalternative-connector.json')['synchronization'];
		$this->assertTrue(condition: array_is_list($synchronization['conditions']));

		$sourceConfig = $synchronization['sourceConfig'];
		$this->assertTrue(condition: $sourceConfig['usesPagination']);
		$this->assertSame(expected: 'page', actual: $sourceConfig['paginationQuery']);

	}//end testOpenAlternativeToolCardsBecomeRowsAndSponsorCardsAreSkipped()

	/**
	 * A DON OSS register page: each repository card becomes a row with the
	 * repository URL minus `.git` and the organisation as its tag; a card
	 * without a description leaves the description out.
	 *
	 * @return void
	 */
	public function testDonRegisterCardsBecomeRowsWithTheOrganisationAsTag(): void {
		$card = static fn (int $position, string $name, string $org, string $text, string $repo): string => implode(
			'',
			[
				'<li aria-posinset="' . $position . '" aria-setsize="20">',
				'<div class="rhc-card-as-link"><div class="rhc-card-as-link__content">',
				'<div class="rhc-card-as-link__heading"><hgroup>',
				'<h2 class="nl-heading nl-heading--level-4 rhc-heading">' . $name . '</h2>',
				'<div class="subtitle"><p class="nl-paragraph"><span itemprop="name">',
				'<span class="utrecht-data-badge"><span class="rhc-data-badge-button__label">',
				'<a class="_badgeLink_1j1wa_2" href="https://oss.developer.overheid.nl/repositories/?organisation=x">' . $org . '</a>',
				'</span></span></span></p>',
				'<div class="header-meta"><a href="' . $repo . '" class="repo-link moveAbove">GitHub</a></div></div></hgroup></div>',
				'<div class="rhc-card-as-link__description"><div class="description utrecht-html">',
				self::paragraph(text: $text),
				'</div></div></div></div></li>',
			]
		);
		$body = '<html><body><h2 class="rhc-heading">Filters</h2><ol class="_cardsList_tyaqf_1">'
			. $card(
				1,
				'amt',
				'Binnenlandse Zaken en Koninkrijksrelaties',
				'AMT is a toolkit for Managing Algorithmic systems',
				'https://github.com/MinBZK/amt.git'
			)
			. $card(2, 'quality-time', 'Stichting ICTU', '', 'https://github.com/ICTU/quality-time')
			. '</ol></body></html>';

		$rows = $this->rows(filename: 'don-oss-register-connector.json', body: $body);

		$this->assertCount(expectedCount: 2, haystack: $rows);
		$this->assertSame(expected: 'amt', actual: $rows[0]['name']);
		$this->assertSame(expected: 'https://github.com/MinBZK/amt', actual: $rows[0]['url']);
		$this->assertSame(expected: 'https://github.com/MinBZK/amt', actual: $rows[0]['sourceRef']);
		$this->assertSame(expected: ['Binnenlandse Zaken en Koninkrijksrelaties'], actual: $rows[0]['tags']);
		$this->assertSame(expected: 'AMT is a toolkit for Managing Algorithmic systems', actual: $rows[0]['description']);
		$this->assertSame(expected: 'https://github.com/ICTU/quality-time', actual: $rows[1]['url']);
		$this->assertArrayNotHasKey(key: 'description', array: $rows[1]);

		$sourceConfig = $this->objects(filename: 'don-oss-register-connector.json')['synchronization']['sourceConfig'];
		$this->assertSame(expected: '/repositories', actual: $sourceConfig['endpoint']);
		$this->assertTrue(condition: $sourceConfig['usesPagination']);

	}//end testDonRegisterCardsBecomeRowsWithTheOrganisationAsTag()

	/**
	 * A Wikipedia comparison article: the General table's rows become rows
	 * with an absolute article URL (from a relative or an absolute link), the
	 * languages as tags and the creator in the description; the header row and
	 * the Features table are not read.
	 *
	 * @return void
	 */
	public function testWikipediaGeneralTableRowsBecomeRows(): void {
		$row = static fn (string $name, string $href, string $creator, string $license, string $tech): string => implode(
			'',
			[
				'<tr><td><a href="' . $href . '" title="' . $name . '">' . $name . '</a></td>',
				'<td>' . $creator . '</td><td>1.0</td><td>2020</td>',
				'<td>' . $license . '</td><td>' . $tech . '</td></tr>',
			]
		);
		$body = '<html><body><table class="sortable sort-under wikitable"><tbody>'
			. '<tr><th>Systems</th><th>Creator</th><th>Version</th><th>Release</th><th>License</th><th>Implementation</th></tr>'
			. $row('Act! CRM', '/wiki/Act!_CRM', 'Pat Sullivan and Mike Muhney', 'Proprietary or SaaS', 'C#, .NET')
			. $row('Adempiere', 'https://en.wikipedia.org/wiki/Adempiere', 'Jorg Janke', 'GPLv2', 'Java')
			. '</tbody></table><table class="sortable wikitable"><tbody>'
			. '<tr><th>Systems</th></tr><tr><td>Feature row</td></tr></tbody></table></body></html>';

		$rows = $this->rows(filename: 'wikipedia-comparisons-connector.json', body: $body);

		$this->assertCount(expectedCount: 2, haystack: $rows);
		$this->assertSame(expected: 'Act! CRM', actual: $rows[0]['name']);
		$this->assertSame(expected: 'https://en.wikipedia.org/wiki/Act!_CRM', actual: $rows[0]['url']);
		$this->assertSame(expected: 'Proprietary or SaaS', actual: $rows[0]['license']);
		$this->assertSame(expected: ['C#', '.NET'], actual: $rows[0]['tags']);
		$this->assertSame(expected: 'Created by Pat Sullivan and Mike Muhney.', actual: $rows[0]['description']);
		$this->assertSame(expected: 'https://en.wikipedia.org/wiki/Adempiere', actual: $rows[1]['sourceRef']);
		$this->assertSame(expected: ['Java'], actual: $rows[1]['tags']);

	}//end testWikipediaGeneralTableRowsBecomeRows()

	/**
	 * Every row any connector writes carries every field ossProduct requires.
	 *
	 * @return void
	 */
	public function testEveryRowCarriesTheRequiredFields(): void {
		$rows = array_merge(
			$this->rows(
				filename: 'awesome-selfhosted-connector.json',
				body: '- [Kiwix](https://github.com/kiwix/kiwix-tools) - Wikis from ZIM files. `GPL-3.0` `C++`'
			),
			$this->rows(
				filename: 'wikipedia-comparisons-connector.json',
				body: '<table class="sort-under"><tbody><tr><th>x</th></tr><tr><td><a href="/wiki/Odoo">Odoo</a></td></tr></tbody></table>'
			)
		);

		$this->assertCount(expectedCount: 2, haystack: $rows);
		foreach ($rows as $row) {
			foreach (self::REQUIRED as $field) {
				$this->assertNotSame(expected: '', actual: (string)($row[$field] ?? ''), message: $field);
			}
		}

	}//end testEveryRowCarriesTheRequiredFields()

}//end class

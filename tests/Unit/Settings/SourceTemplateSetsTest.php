<?php

/**
 * Contract tests for the bookkeeping, company data and mobility source templates.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-a-fresh-install-seeds-no-sources-req-cts-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Repair\InitializeRegister;
use OCA\Integriq\Service\CatalogRegistryService;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;

/**
 * Mollie, the PSD2 bank aggregator, the corporate card feed, OpenCorporates, the two route planners
 * and RDW open data are templates: each
 * validates against the real source schema, ships disabled without a
 * credential, sits in the catalogue in its category, and is no longer seeded
 * by the register.
 */
class SourceTemplateSetsTest extends TestCase {

	/**
	 * Template slug to its set folder and Store category.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function templates(): array {
		return [
			'mollie-payments'                => ['mollie-payments', 'bookkeeping', 'Payments'],
			'psd2-bank-aggregator'           => ['psd2-bank-aggregator', 'bookkeeping', 'Bank'],
			'corporate-card-feed'            => ['corporate-card-feed', 'bookkeeping', 'Bank'],
			'opencorporates'                 => ['opencorporates', 'company', 'Company data'],
			'route-planner-openrouteservice' => ['route-planner-openrouteservice', 'mobility', 'Geo / Maps'],
			'route-planner-tomtom'           => ['route-planner-tomtom', 'mobility', 'Geo / Maps'],
			'rdw-open-data'                  => ['rdw-open-data', 'mobility', 'Government registers'],
		];
	}//end templates()

	/**
	 * The register as InitializeRegister imports it: base plus every fragment.
	 *
	 * @return array<string, mixed>
	 */
	private static function mergedRegister(): array {
		$root = dirname(path: __DIR__, levels: 3);
		$base = (string)file_get_contents(filename: $root . '/lib/Settings/integriq_register.json');
		$descriptor = json_decode(json: $base, associative: true, flags: JSON_THROW_ON_ERROR);

		$merge = new ReflectionMethod(objectOrMethod: InitializeRegister::class, method: 'deepMergeConfig');
		$fragments = glob(pattern: $root . '/lib/Settings/register.d/*.json');
		sort(array: $fragments);
		foreach ($fragments as $fragmentPath) {
			$fragment = json_decode(json: (string)file_get_contents(filename: $fragmentPath), associative: true);
			if (is_array(value: $fragment) === false) {
				continue;
			}

			$descriptor = $merge->invoke(null, $descriptor, $fragment);
		}

		return $descriptor;
	}//end mergedRegister()

	/**
	 * The template file of one slug, decoded.
	 *
	 * @param string $slug The template slug.
	 * @param string $set  The set folder.
	 *
	 * @return array<string, mixed>
	 */
	private static function template(string $slug, string $set): array {
		$path = dirname(path: __DIR__, levels: 3) . '/lib/Settings/connector-templates/' . $set . '/' . $slug . '.json';
		self::assertFileExists(filename: $path);

		return json_decode(json: (string)file_get_contents(filename: $path), associative: true, flags: JSON_THROW_ON_ERROR);
	}//end template()

	/**
	 * The template's slug is the slug Instantiate creates, in its Store category.
	 *
	 * @param string $slug     The template slug.
	 * @param string $set      The set folder.
	 * @param string $category The Store category.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateCarriesItsSlugAndCategory(string $slug, string $set, string $category): void {
		$meta = self::template(slug: $slug, set: $set)['x-template'];

		$this->assertSame(expected: $slug, actual: $meta['slug']);
		$this->assertSame(expected: 'curated', actual: $meta['tier']);
		$this->assertSame(expected: $category, actual: $meta['category']);
		$this->assertStringStartsWith(prefix: 'https://', string: $meta['verifiedAgainst']);
	}//end testTemplateCarriesItsSlugAndCategory()

	/**
	 * The template's source passes the real source schema.
	 *
	 * @param string $slug     The template slug.
	 * @param string $set      The set folder.
	 * @param string $category The Store category.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateValidatesAgainstTheSourceSchema(string $slug, string $set, string $category): void {
		$source = self::template(slug: $slug, set: $set)['source'];
		$schema = self::mergedRegister()['components']['schemas']['source'];

		$result = (new Validator())->validate(
			json_decode(json: json_encode(value: $source, flags: JSON_THROW_ON_ERROR)),
			json_encode(value: $schema, flags: JSON_THROW_ON_ERROR)
		);
		$errors = [];
		if ($result->isValid() === false) {
			$errors = (new ErrorFormatter())->format(error: $result->error());
		}

		$this->assertSame(expected: [], actual: $errors);
	}//end testTemplateValidatesAgainstTheSourceSchema()

	/**
	 * The template ships disabled at an https base URL.
	 *
	 * @param string $slug     The template slug.
	 * @param string $set      The set folder.
	 * @param string $category The Store category.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateIsDormant(string $slug, string $set, string $category): void {
		$source = self::template(slug: $slug, set: $set)['source'];

		$this->assertFalse(condition: $source['isEnabled']);
		$this->assertStringStartsWith(prefix: 'https://', string: $source['location']);
	}//end testTemplateIsDormant()

	/**
	 * Mollie, the bank aggregator and the card feed hold only a broker reference,
	 * and the base URL is the same in both places it is read from.
	 *
	 * @return void
	 */
	public function testTheBookkeepingTemplatesHoldOnlyABrokerReference(): void {
		$references = [
			'mollie-payments'      => 'mollie-payments-api-key',
			'psd2-bank-aggregator' => 'psd2-bank-aggregator-client-credentials',
			'corporate-card-feed'  => 'corporate-card-feed-api-key',
		];
		foreach ($references as $slug => $name) {
			$source = self::template(slug: $slug, set: 'bookkeeping')['source'];
			$this->assertSame(expected: ['credentialRef' => ['credentialName' => $name]], actual: $source['configuration']['authentication']);
			$this->assertSame(expected: $source['location'], actual: $source['configuration']['baseUrl']);
		}
	}//end testTheBookkeepingTemplatesHoldOnlyABrokerReference()

	/**
	 * The route planners carry the provider shape RouteDistanceService reads and
	 * name their API key by a broker reference; RDW open data needs no key.
	 *
	 * @return void
	 */
	public function testTheMobilityTemplatesCarryTheirProviderAndKeyReference(): void {
		$planners = [
			'route-planner-openrouteservice' => ['openrouteservice', 'openrouteservice'],
			'route-planner-tomtom'           => ['tomtom', 'tomtom-routing'],
		];
		foreach ($planners as $slug => [$provider, $name]) {
			$configuration = self::template(slug: $slug, set: 'mobility')['source']['configuration'];
			$this->assertSame(expected: $provider, actual: $configuration['routeProvider']);
			$this->assertSame(expected: ['credentialRef' => ['credentialName' => $name]], actual: $configuration['authentication']);
		}

		$rdw = self::template(slug: 'rdw-open-data', set: 'mobility')['source'];
		$this->assertSame(expected: 'none', actual: $rdw['auth']);
		$this->assertArrayNotHasKey(key: 'authentication', array: $rdw['configuration']);
	}//end testTheMobilityTemplatesCarryTheirProviderAndKeyReference()

	/**
	 * OpenCorporates answers from its mock fixture until mock mode is turned off.
	 *
	 * @return void
	 */
	public function testOpencorporatesAnswersFromItsMockFixture(): void {
		$configuration = self::template(slug: 'opencorporates', set: 'company')['source']['configuration'];

		$this->assertTrue(condition: $configuration['mock']);
		$this->assertNotEmpty(actual: $configuration['mockResponse']['results']['companies']);
	}//end testOpencorporatesAnswersFromItsMockFixture()

	/**
	 * The register no longer seeds the source (REQ-CTS-001).
	 *
	 * @param string $slug     The template slug.
	 * @param string $set      The set folder.
	 * @param string $category The Store category.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTheRegisterDoesNotSeedIt(string $slug, string $set, string $category): void {
		foreach ((self::mergedRegister()['components']['objects'] ?? []) as $object) {
			$this->assertNotSame(expected: $slug, actual: ($object['@self']['slug'] ?? null), message: $slug . ' is still seeded by the register');
		}
	}//end testTheRegisterDoesNotSeedIt()

	/**
	 * The catalogue lists the template in its category.
	 *
	 * @param string $slug     The template slug.
	 * @param string $set      The set folder.
	 * @param string $category The Store category.
	 *
	 * @return void
	 */
	#[DataProvider('templates')]
	public function testTemplateIsListedInItsCategory(string $slug, string $set, string $category): void {
		$overrides = (new ReflectionClassConstant(class: CatalogRegistryService::class, constant: 'SLUG_CATEGORY_OVERRIDES'))->getValue();

		$this->assertSame(expected: $category, actual: ($overrides[$slug] ?? null));
	}//end testTemplateIsListedInItsCategory()
}//end class

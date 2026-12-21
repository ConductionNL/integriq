<?php

/**
 * Structural tests for the decidesk RIS import configuration bundle.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Reads `configurations/decidesk-ris-import/` the way an importer would:
 * sources, mappings, synchronizations and the README.
 *
 * @spec openspec/specs/decidesk-ris-import/spec.md
 */
class DecideskRisImportBundleTest extends TestCase {

	private const BUNDLE = __DIR__ . '/../../../configurations/decidesk-ris-import';

	/**
	 * Decode one JSON file of the bundle.
	 *
	 * @param string $relative Path inside the bundle.
	 *
	 * @return array The decoded file.
	 */
	private function json(string $relative): array {
		$decoded = json_decode((string)file_get_contents(self::BUNDLE . '/' . $relative), true);
		$this->assertIsArray($decoded, $relative . ' is not valid JSON');
		return $decoded;

	}//end json()

	/**
	 * The iBabs source is an apikey api source with empty placeholders, off.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-ibabs-source-has-empty-apikey-and-organisation-placeholders
	 */
	public function testTheIbabsSourceShipsEmptyPlaceholdersAndDisabled(): void {
		$source = $this->json('sources/ibabs-ris-v1.json');

		$this->assertSame('api', $source['type']);
		$this->assertSame('apikey', $source['auth']);
		$this->assertSame('', $source['configuration']['headers.Authorization']);
		$this->assertSame('', $source['configuration']['organisatieId']);
		$this->assertFalse($source['isEnabled']);

	}//end testTheIbabsSourceShipsEmptyPlaceholdersAndDisabled()

	/**
	 * The Notubiz source reads the public API; organisation and OAuth empty.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-notubiz-source-targets-the-public-read-api-with-optional-auth
	 */
	public function testTheNotubizSourceTargetsThePublicApiWithAnEmptyOptionalOauthBlock(): void {
		$source = $this->json('sources/notubiz-ris-v1.json');

		$this->assertSame('https://api.notubiz.nl', $source['location']);
		$this->assertSame('', $source['configuration']['organisation_id']);
		$oauth = array_filter(
			$source['configuration'],
			static fn (string $key): bool => str_starts_with($key, 'oauth.'),
			ARRAY_FILTER_USE_KEY
		);
		$this->assertNotEmpty($oauth);
		$this->assertSame(array_fill_keys(array_keys($oauth), ''), $oauth);
		$this->assertFalse($source['isEnabled']);

	}//end testTheNotubizSourceTargetsThePublicApiWithAnEmptyOptionalOauthBlock()

	/**
	 * Both decision mappings make a motion Decision and map the RIS outcome.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-a-motion-besluit-maps-to-a-decision-with-decisiontype-motion
	 */
	public function testADecisionMappingMakesAMotionAndMapsTheOutcome(): void {
		$cases = [
			'mappings/Mapping-iBabs Besluit to Decision-v0.0.1.json' => 'besluitStatus',
			'mappings/Mapping-Notubiz Decision to Decision-v0.0.1.json' => 'result',
		];
		$twig = new Environment(new ArrayLoader());

		foreach ($cases as $file => $statusField) {
			$mapping = $this->json($file)['mapping'];
			$this->assertSame('motion', $mapping['decisionType'], $file);

			$outcome = $twig->createTemplate($mapping['outcome']);
			$this->assertSame('adopted', $outcome->render(['values' => [$statusField => 'Aangenomen']]), $file);
			$this->assertSame('rejected', $outcome->render(['values' => [$statusField => 'verworpen']]), $file);
			$this->assertSame('', $outcome->render(['values' => [$statusField => 'aangehouden']]), $file);
		}

	}//end testADecisionMappingMakesAMotionAndMapsTheOutcome()

	/**
	 * Eight mappings: iBabs and Notubiz for each of the four object types, in
	 * the key shape of the other bundles' mappings.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-each-ris-object-type-has-both-an-ibabs-and-a-notubiz-mapping
	 */
	public function testEachObjectTypeHasAnIbabsAndANotubizMapping(): void {
		$files = glob(self::BUNDLE . '/mappings/*.json');
		$this->assertCount(8, $files);

		$pairs = [];
		foreach ($files as $file) {
			$this->assertSame(1, preg_match('/^Mapping-(iBabs|Notubiz) .+ to (\w+)-v[\d.]+\.json$/', basename($file), $m), basename($file));
			$pairs[$m[2]][] = $m[1];
		}

		ksort($pairs);
		$this->assertSame(['AgendaItem', 'Decision', 'Meeting', 'Vote'], array_keys($pairs));
		foreach ($pairs as $type => $systems) {
			sort($systems);
			$this->assertSame(['Notubiz', 'iBabs'], $systems, $type);
		}

		$reference = glob(__DIR__ . '/../../../configurations/xxllnc-zoekendpoint-woo/mappings/*.json')[0];
		$shape = array_keys(json_decode((string)file_get_contents($reference), true));
		sort($shape);
		foreach ($files as $file) {
			$keys = array_keys(json_decode((string)file_get_contents($file), true));
			sort($keys);
			$this->assertSame($shape, $keys, basename($file));
		}

	}//end testEachObjectTypeHasAnIbabsAndANotubizMapping()

	/**
	 * Every synchronization writes into decidesk's matching schema through a
	 * mapping the bundle ships.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-a-synchronization-targets-the-decidesk-register-and-schema
	 */
	public function testEverySynchronizationTargetsTheMatchingDecideskSchema(): void {
		$mappings = [];
		foreach (glob(self::BUNDLE . '/mappings/*.json') as $file) {
			$this->assertSame(1, preg_match('/ to (\w+)-v/', basename($file), $m));
			$mappings[json_decode((string)file_get_contents($file), true)['name']] = strtolower($m[1]);
		}

		$files = glob(self::BUNDLE . '/synchronizations/*.json');
		$this->assertCount(8, $files);
		foreach ($files as $file) {
			$sync = json_decode((string)file_get_contents($file), true);
			$this->assertSame('register/schema', $sync['targetType'], basename($file));
			$this->assertArrayHasKey($sync['sourceTargetMapping'], $mappings, basename($file));
			$this->assertSame('decidesk/' . $mappings[$sync['sourceTargetMapping']], $sync['targetId'], basename($file));
		}

	}//end testEverySynchronizationTargetsTheMatchingDecideskSchema()

	/**
	 * The README names the credentials, the targetId substitution and the
	 * per-run variables, and says ingestion cannot run without them.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-the-bundle-readme-states-the-per-instance-wiring-requirements
	 */
	public function testTheReadmeStatesThePerInstanceWiring(): void {
		$readme = (string)file_get_contents(self::BUNDLE . '/README.md');

		foreach (['headers.Authorization', 'organisatieId', 'organisation_id', 'decidesk/<schema>', '{{vergaderingId}}', '{{event_id}}'] as $needle) {
			$this->assertStringContainsString($needle, $readme);
		}

		$this->assertMatchesRegularExpression('/Runtime ingestion cannot be exercised without per-municipality\s+credentials/', $readme);

	}//end testTheReadmeStatesThePerInstanceWiring()
}//end class

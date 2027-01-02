<?php

/**
 * Unit tests for the PDOK Locatieserver source fragment.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The register ships the source dossiq's address search calls by slug.
 */
class PdokLocatieserverSourceFragmentTest extends TestCase {

	/**
	 * The source object of the fragment.
	 *
	 * @return array<string, mixed>
	 */
	private function source(): array {
		$raw = file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/pdok-locatieserver-source.json');
		$this->assertNotFalse($raw);

		$fragment = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		$objects = $fragment['components']['objects'];
		$this->assertCount(1, $objects);

		return $objects[0];
	}

	/**
	 * The source has the slug dossiq reads, is a public API on the Locatieserver and is switched on.
	 */
	public function testTheSourceIsThePublicLocatieserverUnderTheSlugDossiqReads(): void {
		$source = $this->source();

		$this->assertSame(['register' => 'integriq', 'schema' => 'source', 'slug' => 'pdok-locatieserver'], $source['@self']);
		$this->assertSame('api', $source['type']);
		$this->assertSame('none', $source['auth']);
		$this->assertSame('https://api.pdok.nl/bzk/locatieserver/search/v3_1', $source['location']);
		$this->assertTrue($source['isEnabled']);
		$this->assertArrayNotHasKey('mock', $source['configuration']);
	}

	/**
	 * The source asks for JSON and paces its calls, so one busy search cannot flood PDOK.
	 */
	public function testTheSourceAsksForJsonAndPacesItsCalls(): void {
		$source = $this->source();

		$this->assertSame('application/json', $source['configuration']['headers']['Accept']);
		$this->assertSame(['maxCalls' => 100, 'perSeconds' => 60], $source['pace']);
	}
}

<?php

/**
 * The UWLR / Edu-V adapter adds no navigation of its own.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\Catalogue
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/uwlr-eduv-adapter/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\Catalogue;

use OCA\Integriq\Adapters\UwlrEduV\UwlrEduVAdapter;
use PHPUnit\Framework\TestCase;

/**
 * The adapter is a catalogue card: its routes are API routes only, and the
 * app manifest gains no menu item or page for it.
 */
final class UwlrEduVNavigationTest extends TestCase {

	/**
	 * No `/beheer` route, no page route and no manifest menu entry or page
	 * belongs to the UWLR / Edu-V adapter.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#scenario-the-catalogue-card-carries-no-new-navigation-surface
	 */
	public function testTheCatalogueCardCarriesNoNewNavigationSurface(): void {
		$root = dirname(__DIR__, 4);
		$this->assertSame('uwlr-eduv', (new UwlrEduVAdapter())->id());

		preg_match_all("/'url'\s*=>\s*'([^']+)'/", (string)file_get_contents($root . '/appinfo/routes.php'), $matches);
		$adapterUrls = array_values(
			array_filter($matches[1], static fn (string $url): bool => preg_match('/uwlr|edu-?v|basispoort|entree/i', $url) === 1)
		);
		$this->assertNotEmpty($adapterUrls, 'the adapter has its API routes');
		foreach ($adapterUrls as $url) {
			$this->assertStringStartsWith('/api/', $url, 'only API routes, no page or /beheer route');
		}

		$manifests = array_merge([$root . '/src/manifest.json'], (glob($root . '/src/manifest.d/*.json') ?: []));
		foreach ($manifests as $manifest) {
			$this->assertDoesNotMatchRegularExpression('/uwlr|edu-?v/i', (string)file_get_contents($manifest), basename($manifest) . ': no menu item or page for the adapter');
		}

	}//end testTheCatalogueCardCarriesNoNewNavigationSurface()
}//end class

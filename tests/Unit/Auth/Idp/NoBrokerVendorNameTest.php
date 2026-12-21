<?php

/**
 * The identity provider adapter names no broker vendor in shipped code.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/idp-broker-configuration/spec.md#scenario-no-vendor-name-ships-in-code
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * REQ-IDPC-001: the adapter has two vendor-neutral kinds (SAML SP, OIDC RP). The
 * vendor is only the URLs, identifiers and mappings a registration holds, so no
 * file under lib/ (including lib/Settings/), src/ or appinfo/ names a broker.
 */
class NoBrokerVendorNameTest extends TestCase {

	/**
	 * Identity broker vendors for DigiD, eHerkenning and eIDAS (design.md D1 names the first two).
	 */
	private const VENDORS = ['Signicat', 'OneWelcome', 'iWelcome', 'Connectis', 'Digidentity'];

	/**
	 * The shipped trees the scenario searches.
	 */
	private const TREES = ['lib', 'src', 'appinfo'];

	/**
	 * Every file in the shipped trees whose text names a broker vendor.
	 *
	 * @param list<string> $trees   The trees under the app root to search.
	 * @param list<string> $vendors The vendor names, matched case-insensitively.
	 *
	 * @return list<string> "path: vendor" for every hit.
	 */
	public static function vendorHits(array $trees, array $vendors): array {
		$root = dirname(__DIR__, 4);
		$pattern = '/' . implode('|', array_map(static fn (string $v): string => preg_quote($v, '/'), $vendors)) . '/i';
		$hits = [];
		foreach ($trees as $tree) {
			$directory = $root . '/' . $tree;
			if (is_dir($directory) === false) {
				continue;
			}

			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));
			foreach ($files as $file) {
				if ($file->isFile() === false || preg_match('/\.(php|js|ts|vue|json|xml|md)$/', $file->getFilename()) !== 1) {
					continue;
				}

				if (preg_match($pattern, (string)file_get_contents($file->getPathname()), $match) === 1) {
					$hits[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $match[0];
				}
			}
		}

		return $hits;
	}//end vendorHits()

	/**
	 * No broker vendor is named anywhere in lib/, src/ or appinfo/.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/idp-broker-configuration/spec.md#scenario-no-vendor-name-ships-in-code
	 */
	public function testNoBrokerVendorIsNamedInShippedCode(): void {
		$this->assertTrue(is_dir(dirname(__DIR__, 4) . '/lib/Auth/Idp'), 'the search must look at the real adapter tree');
		$this->assertSame([], self::vendorHits(trees: self::TREES, vendors: self::VENDORS));
	}//end testNoBrokerVendorIsNamedInShippedCode()

	/**
	 * The search finds a vendor name when one is there, so an empty answer means something.
	 *
	 * @return void
	 */
	public function testTheSearchFindsAVendorNameWhenOneIsThere(): void {
		$this->assertNotSame([], self::vendorHits(trees: ['openspec/changes/archive'], vendors: ['Signicat']));
	}//end testTheSearchFindsAVendorNameWhenOneIsThere()
}//end class

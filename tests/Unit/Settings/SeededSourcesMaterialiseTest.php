<?php

/**
 * The pre-built sources are in the register descriptor InitializeRegister imports, once each by slug.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Repair\InitializeRegister;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Merges lib/Settings/integriq_register.json with every register.d fragment
 * in the order InitializeRegister does, and reads the seeded `source` objects
 * from the result. OpenRegister's import matches an object by `@self.slug`, so
 * one object per slug is what keeps a re-import from adding a duplicate.
 *
 * @spec openspec/specs/source-management/spec.md#requirement-pre-built-brp-haalcentraal-source-seed
 * @spec openspec/specs/source-management/spec.md#requirement-pre-built-kvk-and-opencorporates-source-seeds
 * @spec openspec/specs/source-management/spec.md#requirement-pre-built-outbound-messaging-source-seeds
 * @spec openspec/specs/source-management/spec.md#requirement-pre-built-xwiki-source-seed
 */
class SeededSourcesMaterialiseTest extends TestCase {

	/**
	 * The `source` objects of the merged descriptor, by slug, each a list of every object carrying it.
	 *
	 * @var array<string, list<array<string, mixed>>>|null
	 */
	private static ?array $sources = null;

	/**
	 * The merged descriptor's `source` objects, grouped by slug.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function sourcesBySlug(): array {
		if (self::$sources !== null) {
			return self::$sources;
		}

		$settings = dirname(path: __DIR__, levels: 3) . '/lib/Settings';
		$base = (string)file_get_contents(filename: $settings . '/integriq_register.json');
		$descriptor = json_decode(json: $base, associative: true, flags: JSON_THROW_ON_ERROR);
		$merge = new ReflectionMethod(objectOrMethod: InitializeRegister::class, method: 'deepMergeConfig');

		$fragments = glob(pattern: $settings . '/register.d/*.json');
		sort(array: $fragments);
		foreach ($fragments as $fragment) {
			$overlay = json_decode(json: (string)file_get_contents(filename: $fragment), associative: true, flags: JSON_THROW_ON_ERROR);
			$descriptor = $merge->invoke(null, $descriptor, $overlay);
		}

		self::$sources = [];
		foreach (($descriptor['components']['objects'] ?? []) as $object) {
			if (($object['@self']['schema'] ?? '') === 'source') {
				self::$sources[(string)($object['@self']['slug'] ?? '')][] = $object;
			}
		}

		return self::$sources;
	}//end sourcesBySlug()

	/**
	 * The one seeded source with this slug.
	 *
	 * @param string $slug The source slug.
	 *
	 * @return array<string, mixed>
	 */
	private function seeded(string $slug): array {
		$found = (self::sourcesBySlug()[$slug] ?? []);
		$this->assertCount(expectedCount: 1, haystack: $found, message: 'Exactly one ' . $slug . ' source is imported, so a re-import matches it by slug.');

		return $found[0];
	}//end seeded()

	/**
	 * Asserts a seeded source's register, location and auth, and that it is
	 * either dormant or answers from its mock fixture (no live upstream call).
	 *
	 * @param string $slug The source slug.
	 * @param string $location The expected base URL, or '' for any non-empty one.
	 * @param string $auth The expected auth type.
	 *
	 * @return void
	 */
	private function assertSeeded(string $slug, string $location, string $auth): void {
		$source = $this->seeded(slug: $slug);

		$this->assertSame(expected: 'integriq', actual: $source['@self']['register']);
		$this->assertSame(expected: 'source', actual: $source['@self']['schema']);
		$this->assertSame(expected: $auth, actual: $source['auth']);
		if ($location === '') {
			$this->assertNotSame(expected: '', actual: (string)$source['location']);
		} else {
			$this->assertSame(expected: $location, actual: $source['location']);
		}

		$mock = (($source['configuration']['mock'] ?? false) === true);
		$this->assertTrue(
			condition: ($source['isEnabled'] === false || $mock === true),
			message: $slug . ' is enabled only in mock mode, so a fresh install never calls the real upstream.'
		);
		if ($mock === true) {
			$this->assertNotEmpty(actual: ($source['configuration']['mockResponse'] ?? null), message: $slug . ' carries its mock fixture.');
		}
	}//end assertSeeded()

	/**
	 * The brp-haalcentraal source is imported once, with OAuth, at the HaalCentraal Personen v2.0 base URL.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-brp-haalcentraal-source-materialises-on-install
	 * @spec openspec/specs/source-management/spec.md#scenario-brp-seed-re-import-is-idempotent
	 */
	public function testTheBrpHaalCentraalSourceMaterialisesOnce(): void {
		$this->assertSeeded(slug: 'brp-haalcentraal', location: 'https://api.haalcentraal.nl/brp/v2.0', auth: 'oauth');
	}//end testTheBrpHaalCentraalSourceMaterialisesOnce()

	/**
	 * The kvk and opencorporates sources are imported once each, with an API key, at their production base URLs.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-kvk-and-opencorporates-sources-materialise-on-install
	 * @spec openspec/specs/source-management/spec.md#scenario-kvk-and-opencorporates-seed-re-import-is-idempotent
	 */
	public function testTheKvkAndOpencorporatesSourcesMaterialiseOnce(): void {
		$this->assertSeeded(slug: 'kvk', location: 'https://api.kvk.nl/api/v2', auth: 'apikey');
		$this->assertSeeded(slug: 'opencorporates', location: 'https://api.opencorporates.com/v0.4', auth: 'apikey');
	}//end testTheKvkAndOpencorporatesSourcesMaterialiseOnce()

	/**
	 * The five messaging sources are imported once each, with an API key.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-messaging-sources-materialise-on-install
	 * @spec openspec/specs/source-management/spec.md#scenario-messaging-seed-re-import-is-idempotent
	 */
	public function testTheMessagingSourcesMaterialiseOnce(): void {
		foreach (['cmcom-sms', 'messagebird-sms', 'twilio-sms', 'whatsapp-cloud-api', 'whatsapp-bsp'] as $slug) {
			$this->assertSeeded(slug: $slug, location: '', auth: 'apikey');
		}
	}//end testTheMessagingSourcesMaterialiseOnce()

	/**
	 * The xwiki source is imported once, dormant, without auth, with a placeholder base URL.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-xwiki-source-materialises-on-install
	 * @spec openspec/specs/source-management/spec.md#scenario-xwiki-seed-re-import-is-idempotent
	 */
	public function testTheXwikiSourceMaterialisesOnceAndDormant(): void {
		$this->assertSeeded(slug: 'xwiki', location: '', auth: 'none');
		$this->assertFalse(condition: $this->seeded(slug: 'xwiki')['isEnabled']);
	}//end testTheXwikiSourceMaterialisesOnceAndDormant()

	/**
	 * The public endoflife.date source is imported once by slug, live and keyless.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endoflife-date-source/spec.md#scenario-seed-re-import-is-idempotent
	 */
	public function testTheEndoflifeDateSourceMaterialisesOnceAndLive(): void {
		$source = $this->seeded(slug: 'endoflife-date');
		$this->assertSame(expected: 'integriq', actual: $source['@self']['register']);
		$this->assertSame(expected: 'https://endoflife.date/api', actual: $source['location']);
		$this->assertSame(expected: 'none', actual: $source['auth']);
		$this->assertTrue(condition: $source['isEnabled'], message: 'endoflife-date needs no credential, so it ships enabled.');
	}//end testTheEndoflifeDateSourceMaterialisesOnceAndLive()

	/**
	 * No seeded source slug is carried by two objects, so no re-import duplicates one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/endoflife-date-source/spec.md#scenario-seed-re-import-is-idempotent
	 * @spec openspec/specs/source-management/spec.md#scenario-xwiki-seed-re-import-is-idempotent
	 * @spec openspec/specs/source-management/spec.md#scenario-messaging-seed-re-import-is-idempotent
	 * @spec openspec/specs/source-management/spec.md#scenario-kvk-and-opencorporates-seed-re-import-is-idempotent
	 * @spec openspec/specs/source-management/spec.md#scenario-brp-seed-re-import-is-idempotent
	 */
	public function testNoSeededSourceSlugIsDeclaredTwice(): void {
		$twice = array_keys(array_filter(self::sourcesBySlug(), static fn (array $objects): bool => count($objects) > 1));
		$this->assertSame(expected: [], actual: $twice);
		$this->assertArrayNotHasKey(key: '', array: self::sourcesBySlug(), message: 'Every seeded source names its slug.');
	}//end testNoSeededSourceSlugIsDeclaredTwice()
}//end class

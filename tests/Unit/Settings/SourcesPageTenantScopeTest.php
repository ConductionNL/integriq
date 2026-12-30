<?php

/**
 * The Sources page leaves the organisation scope to OpenRegister.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The Sources page is an index page over OpenRegister's object API, so the
 * organisation filter is OpenRegister's. Integriq must not widen it: neither
 * the page nor the source schema may carry a multitenancy or RBAC override.
 *
 * @spec openspec/specs/tenant-scoping/spec.md#scenario-an-admin-without-the-override-stays-in-their-organisation
 */
class SourcesPageTenantScopeTest extends TestCase {

	/**
	 * Every key, at any depth, of a decoded JSON value.
	 *
	 * @param mixed $value The value.
	 *
	 * @return array<int, string>
	 */
	private static function keys(mixed $value): array {
		$keys = [];
		foreach ((array) $value as $key => $item) {
			$keys[] = (string) $key;
			if (is_array($item) === true) {
				$keys = array_merge($keys, self::keys(value: $item));
			}
		}

		return $keys;
	}//end keys()

	/**
	 * The Sources index page lists integriq's sources and asks for no override.
	 *
	 * @return void
	 */
	public function testTheSourcesPageAsksForNoScopeOverride(): void {
		$manifest = json_decode((string) file_get_contents(__DIR__.'/../../../src/manifest.json'), true);
		$pages    = array_values(array_filter($manifest['pages'], static fn (array $page): bool => ($page['id'] ?? '') === 'Sources'));

		$this->assertCount(1, $pages);
		$this->assertSame('index', $pages[0]['type']);
		$this->assertSame(['integriq', 'source'], [$pages[0]['config']['register'], $pages[0]['config']['schema']]);
		$this->assertSame([], preg_grep('/multitenancy|_rbac|allOrganisations|crossOrganisation/i', self::keys(value: $pages[0])));
	}//end testTheSourcesPageAsksForNoScopeOverride()

	/**
	 * The source schema declares no override of OpenRegister's organisation filter,
	 * neither in the register nor in a register.d fragment that extends it.
	 *
	 * @return void
	 */
	public function testTheSourceSchemaDeclaresNoScopeOverride(): void {
		$settings = __DIR__.'/../../../lib/Settings';
		$files    = array_merge([$settings.'/integriq_register.json'], glob($settings.'/register.d/*.json'));
		$checked  = 0;
		foreach ($files as $file) {
			$register = json_decode((string) file_get_contents($file), true);
			$schema   = ($register['components']['schemas']['source'] ?? null);
			if ($schema === null) {
				continue;
			}

			unset($schema['properties']);
			$checked++;
			$this->assertSame([], preg_grep('/multitenancy|tenant|_rbac|allOrganisations|crossOrganisation/i', self::keys(value: $schema)), basename($file));
		}

		$this->assertGreaterThan(1, $checked, 'the register and at least one fragment define the source schema');
	}//end testTheSourceSchemaDeclaresNoScopeOverride()
}//end class

<?php

/**
 * Integriq Schema Seed Hoist.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Lists the register descriptor's per-schema `x-openregister-seed` blocks as
 * `components.objects`, the only place OpenRegister seeds from.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V. <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

/**
 * Moves schema seed blocks into the descriptor's listed objects.
 *
 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-register-descriptor-import-via-or-configurationservice-on-install-upgrade-req-001
 */
class SchemaSeedHoist {

	/**
	 * Move every schema's `x-openregister-seed` list into `components.objects`.
	 *
	 * OpenRegister seeds only `components.objects` (and the top-level `objects`);
	 * it drops a schema's `x-openregister-seed` key as unknown, so those seeds
	 * never reached an install. A seed without `@self.slug` is left out: the
	 * import finds a seed again by register, schema and slug, so one without a
	 * slug would be created again on every upgrade.
	 *
	 * @param array<mixed> $descriptor The merged register descriptor.
	 *
	 * @return array<mixed> The descriptor with the seeds listed as objects and the key removed.
	 *
	 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-register-descriptor-import-via-or-configurationservice-on-install-upgrade-req-001
	 */
	public function hoist(array $descriptor): array {
		$schemas = ($descriptor['components']['schemas'] ?? null);
		if (is_array($schemas) === false) {
			return $descriptor;
		}

		$objects = ($descriptor['components']['objects'] ?? []);
		$listed  = array_fill_keys(array_map(static fn (mixed $object): string => self::seedKey(seed: $object), $objects), true);
		$hoisted = [];
		foreach ($schemas as $schemaKey => $schema) {
			if (is_array($schema) === false || array_key_exists('x-openregister-seed', $schema) === false) {
				continue;
			}

			$hoisted = array_merge($hoisted, self::unlistedSeeds(seeds: $schema['x-openregister-seed'], listed: $listed));
			unset($descriptor['components']['schemas'][$schemaKey]['x-openregister-seed']);
		}

		$objects = array_merge($objects, self::referencedFirst(seeds: $hoisted));
		if ($objects !== []) {
			$descriptor['components']['objects'] = $objects;
		}

		return $descriptor;
	}//end hoist()

	/**
	 * The seeds of one schema that no fragment lists yet, marking them listed.
	 *
	 * An object a fragment already lists wins; two seeds of one identity would overwrite each other on every import.
	 *
	 * @param mixed                $seeds  The schema's x-openregister-seed value.
	 * @param array<string, bool> $listed Identities already listed, updated in place.
	 *
	 * @return array<int, mixed>
	 */
	private static function unlistedSeeds(mixed $seeds, array &$listed): array {
		$fresh = [];
		foreach (self::slugSeeds(seeds: $seeds) as $seed) {
			if (isset($listed[self::seedKey(seed: $seed)]) === false) {
				$listed[self::seedKey(seed: $seed)] = true;
				$fresh[] = $seed;
			}
		}

		return $fresh;
	}//end unlistedSeeds()

	/**
	 * The seeds reordered so a seed comes after every hoisted seed its `@ref:<schema>:<slug>` values name.
	 *
	 * The schemas are walked in merge order, and a fragment that only touches a
	 * schema (a `99-*-lockdown` file sorts before the fragment that declares it)
	 * moves that schema, and so its seeds, ahead of the seeds they reference.
	 * The import resolves a reference against the objects imported before it, so
	 * the order matters. Otherwise stable; a reference cycle keeps its order.
	 *
	 * @param list<array<mixed>> $seeds The hoisted seeds in schema order.
	 *
	 * @return list<array<mixed>>
	 */
	private static function referencedFirst(array $seeds): array {
		$pending = [];
		foreach ($seeds as $seed) {
			$pending[(string)($seed['@self']['schema'] ?? '') . ':' . (string)$seed['@self']['slug']] = $seed;
		}

		$ordered = [];
		while ($pending !== []) {
			$progress = false;
			foreach ($pending as $key => $seed) {
				if (array_diff(array_intersect(self::references(seed: $seed), array_keys($pending)), [$key]) === []) {
					$ordered[] = $seed;
					unset($pending[$key]);
					$progress = true;
				}
			}

			if ($progress === false) {
				return array_merge($ordered, array_values($pending));
			}
		}

		return $ordered;
	}//end referencedFirst()

	/**
	 * The `<schema>:<slug>` targets of every `@ref:` value in a seed.
	 *
	 * @param array<mixed> $seed The seed object.
	 *
	 * @return list<string>
	 */
	private static function references(array $seed): array {
		$targets = [];
		array_walk_recursive(
			$seed,
			static function (mixed $value) use (&$targets): void {
				if (is_string($value) === true && str_starts_with($value, '@ref:') === true) {
					$targets[] = substr($value, 5);
				}
			}
		);

		return $targets;
	}//end references()

	/**
	 * A seed's identity as the import finds it again: register, schema and slug.
	 *
	 * @param mixed $seed The seed object.
	 *
	 * @return string
	 */
	private static function seedKey(mixed $seed): string {
		if (is_array($seed) === false) {
			return '';
		}

		$self = ($seed['@self'] ?? []);
		return (string)($self['register'] ?? '') . '/' . (string)($self['schema'] ?? '') . '/' . (string)($self['slug'] ?? '');
	}//end seedKey()

	/**
	 * The seeds of one block that carry a `@self.slug`.
	 *
	 * @param mixed $seeds The block's value.
	 *
	 * @return list<array<mixed>>
	 */
	private static function slugSeeds(mixed $seeds): array {
		if (is_array($seeds) === false) {
			return [];
		}

		$kept = [];
		foreach ($seeds as $seed) {
			if (is_array($seed) === true && (string)($seed['@self']['slug'] ?? '') !== '') {
				$kept[] = $seed;
			}
		}

		return $kept;
	}//end slugSeeds()
}//end class

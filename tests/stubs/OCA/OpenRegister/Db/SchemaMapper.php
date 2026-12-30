<?php

/**
 * Stub for OCA\OpenRegister\Db\SchemaMapper.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db;

/**
 * Minimal stub for OCA\OpenRegister\Db\SchemaMapper.
 */
class SchemaMapper {
	/**
	 * Mirrors the real signature, which is `string|int $id` — schemas are
	 * routinely looked up by SLUG (`find('extendview')`, `find('source')`).
	 * The stub said `int` and so TypeError'd on every slug lookup, which is a
	 * stub that quietly disagrees with the class it stands in for. The
	 * `$_extend` / `$_rbac` / `$_multitenancy` parameters mirror the real
	 * signature for the same reason.
	 */
	public function find(
		string|int $id,
		?array $_extend = [],
		bool $_rbac = true,
		bool $_multitenancy = true,
	): ?object {
		return null;
	}

	public function findAll(int $limit = 50, int $offset = 0, array $filters = []): array {
		return [];
	}

	public function findBySlug(string $slug): ?object {
		return null;
	}

	/**
	 * Mirrors the real signature: the first schema with this slug (case-insensitive) among the given ids.
	 *
	 * @param string $slug      The slug.
	 * @param array  $schemaIds The candidate schema ids.
	 *
	 * @return object|null
	 */
	public function findBySlugInIds(string $slug, array $schemaIds): ?object {
		return null;
	}
}

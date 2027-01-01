<?php

/**
 * Contract of the DatabaseAdapter.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\DataInfra
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\DataInfra;

use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseSourceException;

/**
 * Public operations of {@see DatabaseAdapter} that other components call.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
 */
interface DatabaseSourceInterface {

	/**
	 * The source `type` a database source carries.
	 */
	public const SOURCE_TYPE = 'database';

	/**
	 * Read one page of a declared read statement.
	 *
	 * @param array<string,mixed> $source     The source object.
	 * @param string              $statement  The statement's name.
	 * @param array<string,mixed> $parameters The values, by parameter name.
	 * @param string|int|null     $after      The last key of the previous page, or null for the first.
	 * @param int|null            $limit      The page size, capped.
	 *
	 * @return array{rows:array<int,array<string,mixed>>,next:string|int|null,pageSize:int,durationMs:int}
	 *         The rows, the key the next page reads after (null when this was the last page),
	 *         the page size used and how long the statement took.
	 *
	 * @throws DatabaseSourceException When the statement is not declared, not a read, or the database fails it.
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-synchronization-reads-from-a-database-page-by-page-req-dbsf-002
	 */
	public function read(array $source, string $statement, array $parameters = [], string|int|null $after = null, ?int $limit = null): array;

	/**
	 * The tables and views of the source's database, with their columns.
	 *
	 * @param array<string,mixed> $source The source object.
	 *
	 * @return array{tables:array<int,array<string,mixed>>,durationMs:int}
	 *
	 * @throws DatabaseSourceException When the database cannot be reached or read.
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
	 */
	public function discover(array $source): array;
}//end interface

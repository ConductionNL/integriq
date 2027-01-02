<?php

/**
 * Tests for DatasourceQuery: cache keys and request config.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Datasource;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\Datasource\DatasourceQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A dashboard query keys its cache by source, expression and parameters, order independent.
 */
#[CoversClass(DatasourceQuery::class)]
class DatasourceQueryTest extends TestCase {

	/**
	 * Parameter order does not change the cache key.
	 *
	 * @return void
	 */
	public function testKeysIgnoreParameterOrder(): void {
		$first  = new DatasourceQuery(sourceId: 's1', valueExpr: '$.n', params: ['a' => '1', 'b' => '2'], ttl: null);
		$second = new DatasourceQuery(sourceId: 's1', valueExpr: '$.n', params: ['b' => '2', 'a' => '1'], ttl: 60);

		$this->assertSame($first->freshKey(), $second->freshKey());
		$this->assertSame($first->staleKey(), $second->staleKey());
	}//end testKeysIgnoreParameterOrder()

	/**
	 * Fresh and stale keys differ by prefix, and any input change changes the key.
	 *
	 * @return void
	 */
	public function testKeysDifferByPrefixAndByInput(): void {
		$query = new DatasourceQuery(sourceId: 's1', valueExpr: '$.n', params: [], ttl: null);

		$this->assertStringStartsWith('fresh_oc_ddc_', $query->freshKey());
		$this->assertStringStartsWith('stale_oc_ddc_', $query->staleKey());
		$this->assertNotSame($query->freshKey(), $query->staleKey());

		$otherSource = new DatasourceQuery(sourceId: 's2', valueExpr: '$.n', params: [], ttl: null);
		$otherExpr   = new DatasourceQuery(sourceId: 's1', valueExpr: '$.m', params: [], ttl: null);
		$otherParams = new DatasourceQuery(sourceId: 's1', valueExpr: '$.n', params: ['x' => 'y'], ttl: null);
		$this->assertNotSame($query->freshKey(), $otherSource->freshKey());
		$this->assertNotSame($query->freshKey(), $otherExpr->freshKey());
		$this->assertNotSame($query->freshKey(), $otherParams->freshKey());
	}//end testKeysDifferByPrefixAndByInput()

	/**
	 * Without parameters the request config is empty; with them they go in as caller query input.
	 *
	 * @return void
	 */
	public function testRequestConfigCarriesParamsAsCallerQuery(): void {
		$none = new DatasourceQuery(sourceId: 's1', valueExpr: '$.n', params: [], ttl: null);
		$some = new DatasourceQuery(sourceId: 's1', valueExpr: '$.n', params: ['q' => 'x'], ttl: 30);

		$this->assertSame([], $none->requestConfig());
		$this->assertSame([CallServiceInterface::CALLER_INPUT => ['query' => ['q' => 'x']]], $some->requestConfig());
		$this->assertSame(30, $some->ttl);
	}//end testRequestConfigCarriesParamsAsCallerQuery()
}//end class

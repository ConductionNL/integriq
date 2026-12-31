<?php

/**
 * Unit tests: the proxied-call value object carries what the answer needs.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointProxiedCall;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The object holds its eight parts as given.
 */
#[CoversClass(\OCA\Integriq\Service\EndpointProxiedCall::class)]
class EndpointProxiedCallTest extends TestCase
{

	/**
	 * Every part reads back as it was passed in.
	 *
	 * @return void
	 */
	public function testEveryPartReadsBackAsGiven(): void {
		$endpoint = new ObjectEntity();
		$source   = new ObjectEntity();
		$callLog  = new ObjectEntity();
		$request  = $this->createMock(IRequest::class);
		$cache    = ['ttl' => 60];
		$findings = [['field' => 'id', 'message' => 'required']];

		$call = new EndpointProxiedCall(
			endpoint: $endpoint,
			source: $source,
			request: $request,
			path: 'items/7',
			callLog: $callLog,
			graphql: ['operation' => 'query'],
			cache: $cache,
			validationFindings: $findings
		);

		$this->assertSame($endpoint, $call->endpoint);
		$this->assertSame($source, $call->source);
		$this->assertSame($request, $call->request);
		$this->assertSame('items/7', $call->path);
		$this->assertSame($callLog, $call->callLog);
		$this->assertSame(['operation' => 'query'], $call->graphql);
		$this->assertSame($cache, $call->cache);
		$this->assertSame($findings, $call->validationFindings);
	}//end testEveryPartReadsBackAsGiven()

	/**
	 * A call that is not cached and not governed holds null for both.
	 *
	 * @return void
	 */
	public function testAnUncachedUngovernedCallHoldsNull(): void {
		$call = new EndpointProxiedCall(
			endpoint: new ObjectEntity(),
			source: new ObjectEntity(),
			request: $this->createMock(IRequest::class),
			path: '',
			callLog: new ObjectEntity(),
			graphql: null,
			cache: null,
			validationFindings: []
		);

		$this->assertNull($call->graphql);
		$this->assertNull($call->cache);
		$this->assertSame([], $call->validationFindings);
	}//end testAnUncachedUngovernedCallHoldsNull()
}//end class

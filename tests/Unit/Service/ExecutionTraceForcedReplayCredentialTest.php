<?php

/**
 * A forced replay never sends the redacted call snapshot.
 *
 * A trace's `call` step keeps the outbound request as the call log stores it,
 * with `***REDACTED***` in place of the source's credential. A forced replay
 * re-enters the endpoint with the original rule request only, so the outbound
 * call is built again by CallService from the source as it is now.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/execution-trace/spec.md#scenario-forced-replay-resolves-live-credentials-never-the-redacted-snapshot
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\ExecutionTraceService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\Response;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The forced replay of a traced endpoint call.
 */
final class ExecutionTraceForcedReplayCredentialTest extends TestCase {

	/**
	 * The forced replay hands the endpoint only the rule request, never the call snapshot.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-forced-replay-resolves-live-credentials-never-the-redacted-snapshot
	 */
	public function testAForcedReplayNeverCarriesTheRedactedSnapshot(): void {
		$original = [
			'entryPoint' => 'endpoint',
			'entryPointId' => 'ep-1',
			'steps' => [
				['type' => 'rule', 'name' => 'map-in', 'input' => ['path' => '/zaken', 'parameters' => ['q' => 1]]],
				[
					'type' => 'call',
					'name' => 'POST /zaken',
					'output' => [
						'request' => ['method' => 'POST', 'headers' => ['Authorization' => '***REDACTED***']],
						'response' => ['statusCode' => 201],
					],
				],
			],
		];

		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, $original, 'orig-1'));
		$objects->method('saveObject')->willReturnCallback(
			fn (array $payload): ObjectEntity => ObjectServiceMockBuilder::objectEntity($this, $payload, 'replay-1')
		);

		$replayed = [];
		$endpoints = $this->createMock(EndpointService::class);
		$endpoints->method('getEndpointById')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['uuid' => 'ep-1'], 'ep-1'));
		$endpoints->expects($this->once())->method('replay')->willReturnCallback(
			function (ObjectEntity $endpoint, array $requestSnapshot, ExecutionTraceContext $trace, bool $dryRun) use (&$replayed): Response {
				$replayed = ['snapshot' => $requestSnapshot, 'dryRun' => $dryRun, 'steps' => $trace->getSteps()];

				return new Response();
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $class) => ($class === EndpointService::class) ? $endpoints : null
		);

		(new ExecutionTraceService($objects, $container, $this->createMock(LoggerInterface::class)))
			->replay(traceId: 'orig-1', actorUid: 'admin', force: true);

		$this->assertFalse(condition: $replayed['dryRun'], message: 'A forced replay performs the real write');
		$this->assertSame(expected: ['path' => '/zaken', 'parameters' => ['q' => 1]], actual: $replayed['snapshot'], message: 'Only the rule request is replayed');
		$this->assertStringNotContainsString(
			needle: '***REDACTED***',
			haystack: (string)json_encode($replayed),
			message: 'The redacted call snapshot never reaches the replayed request'
		);
	}//end testAForcedReplayNeverCarriesTheRedactedSnapshot()
}//end class

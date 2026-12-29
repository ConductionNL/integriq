<?php

/**
 * Tests that one endpoint request's rules and its synchronization share one trace.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-execution-id-minted-at-every-entry-point-and-propagated-through-the-pipeline-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\OpenRegister\Db\Mapping;
use OCA\Integriq\Service\EndpointRuleDispatch;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * A mapping rule and a synchronization rule of one request record on, and hand on, the same trace.
 */
class EndpointServiceTraceSharingTest extends TestCase {
	/**
	 * Build the entity of one rule.
	 *
	 * @param string $name          The rule name.
	 * @param string $type          The rule type.
	 * @param int    $order         The rule order.
	 * @param array  $configuration The rule configuration.
	 *
	 * @return ObjectEntity
	 */
	private function rule(string $name, string $type, int $order, array $configuration): ObjectEntity {
		$entity = $this->createMock(originalClassName: ObjectEntity::class);
		$entity->method('getObject')->willReturn(
			['name' => $name, 'type' => $type, 'order' => $order, 'timing' => 'before', 'configuration' => $configuration]
		);
		$entity->method('getUuid')->willReturn($name . '-uuid');
		return $entity;
	}

	/**
	 * The mapping and synchronization rule steps carry the request's one trace,
	 * and the synchronization (which records its outbound call steps on the
	 * trace it is given) receives that same trace.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/execution-trace/spec.md#scenario-an-endpoint-call-mints-one-traceid-shared-by-every-downstream-step
	 */
	public function testTheRulesAndTheSynchronizationShareTheRequestTrace(): void {
		$rules = [
			'r1' => $this->rule(name: 'map-in', type: 'mapping', order: 1, configuration: ['mapping' => 'zaak-in']),
			'r2' => $this->rule(name: 'push-out', type: 'synchronization', order: 2, configuration: ['synchronization' => 'zaak-sync']),
		];
		$objects = $this->createMock(originalClassName: ORObjectService::class);
		$objects->method('find')->willReturnCallback(fn (...$args) => $rules[$args['id'] ?? $args[0]]);

		$mappings = $this->createMock(originalClassName: MappingService::class);
		$mappings->method('getRuleMapping')->willReturn($this->createMock(originalClassName: Mapping::class));
		$mappings->expects($this->once())->method('executeMapping')->willReturnCallback(static fn ($mapping, array $body): array => $body + ['mapped' => true]);

		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', triggeredBy: 'http');
		$traceId = $trace->getTraceId();

		$synchronization = $this->createMock(originalClassName: ObjectEntity::class);
		$synchronization->method('getUuid')->willReturn('zaak-sync');
		$synchronization->method('getObject')->willReturn([]);
		$synchronizations = $this->createMock(originalClassName: SynchronizationService::class);
		$synchronizations->method('getSynchronization')->willReturn($synchronization);
		$received = [];
		$synchronizations->expects($this->once())->method('synchronize')->willReturnCallback(
			function (...$args) use (&$received): array {
				// PHPUnit hands a mock its arguments by position; name them again.
				foreach ((new \ReflectionMethod(SynchronizationService::class, 'synchronize'))->getParameters() as $index => $parameter) {
					$received[$parameter->getName()] = ($args[$index] ?? null);
				}

				return [];
			}
		);

		$reflection = new ReflectionClass(EndpointService::class);
		$service = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('orObjectService')->setValue($service, $objects);
		$reflection->getProperty('logger')->setValue($service, $this->createMock(originalClassName: LoggerInterface::class));
		$reflection->getProperty('mappingService')->setValue($service, $mappings);
		$reflection->getProperty('synchronizationService')->setValue($service, $synchronizations);

		$endpoint = $this->createMock(originalClassName: ObjectEntity::class);
		$endpoint->method('getObject')->willReturn(['name' => 'zaken-intake', 'rules' => ['r1', 'r2']]);

		$rulesRun = EndpointRuleDispatch::forRun(
			endpoint: $endpoint,
			request: $this->createMock(originalClassName: IRequest::class),
			timing: 'before'
		);
		$rulesRun->flowToken = new FlowToken();
		$rulesRun->trace = $trace;
		$out = $reflection->getMethod('processRules')->invoke($service, $rulesRun, ['body' => ['title' => 'Zaak']]);

		$this->assertIsArray($out);
		$this->assertTrue($received['data']['mapped'] ?? false, 'the synchronization is handed the mapped body');
		$this->assertSame($trace, $received['trace'] ?? null, 'the synchronization runs on the request trace');
		$this->assertSame($traceId, $trace->getTraceId(), 'the trace id never changes during the run');
		$steps = $trace->getSteps();
		$this->assertSame(['map-in', 'push-out'], array_column($steps, 'name'));
		$this->assertSame(['rule', 'rule'], array_column($steps, 'type'));
	}
}

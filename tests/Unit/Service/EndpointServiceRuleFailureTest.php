<?php

/**
 * Tests for the HTTP 500 a throwing rule gives the endpoint pipeline.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-ordered-rule-pipeline-execution-req-rule-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * A rule that throws ends the pipeline with a 500 and runs no further rule.
 */
class EndpointServiceRuleFailureTest extends TestCase {
	/**
	 * Build the entity of one rule.
	 *
	 * @param string $name  The rule name.
	 * @param string $type  The rule type.
	 * @param int    $order The rule order.
	 *
	 * @return ObjectEntity
	 */
	private function rule(string $name, string $type, int $order): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn(['name' => $name, 'type' => $type, 'order' => $order, 'configuration' => []]);
		return $entity;
	}

	public function testAThrowingRuleAnswers500AndStopsThePipeline(): void {
		$rules = ['r1' => $this->rule('broken', 'bogus-type', 1), 'r2' => $this->rule('later', 'error', 2)];
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('find')->willReturnCallback(fn (...$args) => $rules[$args['id'] ?? $args[0]]);
		$messages = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(function (string $message) use (&$messages): void {
			$messages[] = $message;
		});

		$reflection = new ReflectionClass(EndpointService::class);
		$service = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('orObjectService')->setValue($service, $objects);
		$reflection->getProperty('logger')->setValue($service, $logger);

		$endpoint = $this->createMock(ObjectEntity::class);
		$endpoint->method('getObject')->willReturn(['name' => 'zaken-intake', 'rules' => ['r1', 'r2']]);

		$out = $reflection->getMethod('processRules')->invoke($service, $endpoint, $this->createMock(IRequest::class), ['body' => []], 'before', null, new FlowToken());

		$this->assertInstanceOf(JSONResponse::class, $out);
		$this->assertSame(500, $out->getStatus());
		$this->assertCount(1, $messages);
		$this->assertStringContainsString('zaken-intake', $messages[0]);
		$this->assertStringContainsString('broken', $messages[0]);
		$this->assertStringContainsString('bogus-type', $messages[0]);
		$this->assertStringContainsString('Unsupported rule type', $messages[0]);
	}
}

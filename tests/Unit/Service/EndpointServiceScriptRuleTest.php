<?php

/**
 * Tests for EndpointService's `script` rule handler.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Service\EndpointRuleDispatch;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Script\ScriptRule;
use OCA\Integriq\Service\Script\ScriptRunnerInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The `script` rule hands the request to ScriptRule and takes back what it may change.
 */
class EndpointServiceScriptRuleTest extends TestCase {
	/**
	 * Build the service with only the collaborators the handler reads.
	 *
	 * @param ScriptRule|null $scriptRule The script rule, or null when not wired.
	 *
	 * @return EndpointService
	 */
	private function service(?ScriptRule $scriptRule, ?ORObjectService $objects=null): EndpointService {
		$reflection = new ReflectionClass(EndpointService::class);
		$service = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('scriptRule')->setValue($service, $scriptRule);
		$reflection->getProperty('orObjectService')->setValue($service, $objects ?? $this->createMock(ORObjectService::class));
		$reflection->getProperty('logger')->setValue($service, $this->createMock(LoggerInterface::class));
		return $service;
	}

	/**
	 * A runner that uppercases the body's name and adds a header.
	 *
	 * @return ScriptRunnerInterface
	 */
	private function runner(): ScriptRunnerInterface {
		return new class implements ScriptRunnerInterface {
			public ?array $sent = null;

			public function isAvailable(): bool {
				return true;
			}

			public function run(array $request): array {
				$this->sent = $request;
				$item = $request['items'][0];
				$item['body']['naam'] = strtoupper($item['body']['naam']);
				$item['headers']['x-script'] = 'yes';
				$item['query']['extra'] = '1';
				return ['items' => [$item], 'logs' => [], 'durationMs' => 2];
			}
		};
	}

	/**
	 * Dispatch one `script` rule over the data.
	 *
	 * @param EndpointService      $service The service.
	 * @param array<string, mixed> $config  The rule configuration.
	 * @param array<string, mixed> $data    The pipeline data.
	 *
	 * @return array<string, mixed>
	 */
	private function dispatch(EndpointService $service, array $config, array $data): array {
		$rule = $this->createMock(ObjectEntity::class);
		$rule->method('getObject')->willReturn(['name' => 'shout', 'type' => 'script', 'configuration' => $config]);
		$rule->method('getUuid')->willReturn('rule-1');
		$endpoint = new ObjectEntity();
		$endpoint->setUuid('endpoint-1');
		$context = new EndpointRuleDispatch();
		$context->rule = $rule;
		$context->endpoint = $endpoint;
		$context->timing = 'before';
		$method = (new ReflectionClass(EndpointService::class))->getMethod('processScriptRule');
		return $method->invoke($service, $context, $data);
	}

	public function testTheScriptReshapesTheRequestAndSeesNoCredential(): void {
		$runner = $this->runner();
		$data = [
			'method'     => 'POST',
			'path'       => 'zaken',
			'parameters' => ['p' => '1'],
			'headers'    => ['Authorization' => 'Bearer s', 'Accept' => 'application/json'],
			'body'       => ['naam' => 'x'],
			'utility'    => ['currentDate' => 'now'],
		];
		$out = $this->dispatch($this->service(new ScriptRule($runner)), ['source' => 'return item'], $data);

		$this->assertSame(['naam' => 'X'], $out['body']);
		$this->assertSame(['p' => '1', 'extra' => '1'], $out['parameters']);
		$this->assertSame('yes', $out['headers']['x-script']);
		$this->assertSame('Bearer s', $out['headers']['Authorization']);
		$this->assertSame(['currentDate' => 'now'], $out['utility']);
		$this->assertArrayNotHasKey('authorization', $runner->sent['items'][0]['headers']);
		$this->assertSame([], $runner->sent['limits']['egress']);
	}

	public function testLimitsAboveTheCeilingAreRefused(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('ceiling of 5000 ms');
		$this->dispatch($this->service(new ScriptRule($this->runner())), ['source' => 'return item', 'timeoutMs' => 9000], ['body' => []]);
	}

	public function testARuleWithoutSourceIsRefused(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('has no source');
		$this->dispatch($this->service(new ScriptRule($this->runner())), [], ['body' => []]);
	}

	public function testEachRunLeavesACallLogRow(): void {
		$rows = [];
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			function (...$args) use (&$rows) {
				$rows[] = ($args['object'] ?? $args[0]);
				return new ObjectEntity();
			}
		);
		$this->dispatch($this->service(new ScriptRule($this->runner()), $objects), ['source' => 'return item'], ['body' => ['naam' => 'x']]);

		$this->assertCount(1, $rows);
		$this->assertSame(200, $rows[0]['statusCode']);
		$this->assertSame('flow-code-runner', $rows[0]['target']);
		$this->assertSame(2, $rows[0]['durationMs']);
		$this->assertSame(hash('sha256', 'return item'), $rows[0]['request']['sourceHash']);
		$this->assertSame('rule-1', $rows[0]['request']['rule']);
		$this->assertSame('endpoint-1', $rows[0]['request']['endpoint']);
	}

	public function testAFailedRunLeavesAFailedCallLogRow(): void {
		$rows = [];
		$objects = $this->createMock(ORObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			function (...$args) use (&$rows) {
				$rows[] = ($args['object'] ?? $args[0]);
				return new ObjectEntity();
			}
		);
		$failing = new class implements ScriptRunnerInterface {
			public function isAvailable(): bool {
				return true;
			}

			public function run(array $request): array {
				throw new \OCA\Integriq\Service\Script\ScriptRunFailedException('The script failed: code ran longer than 200 ms');
			}
		};
		try {
			$this->dispatch($this->service(new ScriptRule($failing), $objects), ['source' => 'while(true){}', 'timeoutMs' => 200], ['body' => []]);
			$this->fail('The run should fail.');
		} catch (Exception $e) {
			$this->assertStringContainsString('longer than 200 ms', $e->getMessage());
		}

		$this->assertCount(1, $rows);
		$this->assertSame(500, $rows[0]['statusCode']);
		$this->assertStringContainsString('longer than 200 ms', $rows[0]['statusMessage']);
		$this->assertSame(hash('sha256', 'while(true){}'), $rows[0]['request']['sourceHash']);
	}
}

<?php

/**
 * Tests for ScriptRule.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Script;

use OCA\Integriq\Service\Script\ScriptRule;
use OCA\Integriq\Service\Script\ScriptRunFailedException;
use OCA\Integriq\Service\Script\ScriptRunnerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The script rule's contract across the runner boundary.
 */
class ScriptRuleTest extends TestCase {
	/**
	 * A stub runner that records the request and answers with a callback.
	 *
	 * @param callable $answer Maps the sent item to the returned item.
	 * @param bool     $up     Whether the runner is available.
	 *
	 * @return ScriptRunnerInterface&\stdClass
	 */
	private function runner(callable $answer, bool $up=true): ScriptRunnerInterface {
		return new class($answer, $up) implements ScriptRunnerInterface {
			public ?array $sent = null;

			public function __construct(private $answer, private bool $up) {
			}

			public function isAvailable(): bool {
				return $this->up;
			}

			public function run(array $request): array {
				$this->sent = $request;
				return ['items' => [($this->answer)($request['items'][0])], 'logs' => ['hi'], 'durationMs' => 3];
			}
		};
	}

	private function request(): array {
		return [
			'timing'  => 'before',
			'method'  => 'POST',
			'path'    => '/orders',
			'query'   => ['a' => '1'],
			'headers' => ['Authorization' => 'Bearer secret', 'Content-Type' => 'application/json'],
			'body'    => ['n' => 1],
		];
	}

	public function testAScriptReshapesTheBodyAndTheRunIsTraced(): void {
		$runner = $this->runner(fn (array $item) => ['body' => $item['body'] + ['reshaped' => true]] + $item);
		$result = (new ScriptRule($runner))->run('return item', $this->request());

		$this->assertSame(['n' => 1, 'reshaped' => true], $result['request']['body']);
		$this->assertSame(3, $result['durationMs']);
		$this->assertSame(['hi'], $result['logs']);
		$this->assertSame(hash('sha256', 'return item'), $result['sourceHash']);
	}

	/**
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-script-never-sees-a-credential
	 */
	public function testTheRunnerGetsNoCredentialAndNoNetwork(): void {
		$runner = $this->runner(fn (array $item) => $item);
		(new ScriptRule($runner))->run('return item', $this->request(), 200, 16);

		$sent = $runner->sent;
		$this->assertSame(['content-type' => 'application/json'], $sent['items'][0]['headers']);
		$this->assertSame(['timeoutMs' => 200, 'memoryMb' => 16, 'egress' => []], $sent['limits']);
		$this->assertSame('perItem', $sent['mode']);
	}

	/**
	 * @spec openspec/specs/rule-pipeline/spec.md#scenario-a-script-never-sees-a-credential
	 */
	public function testAScriptCannotAddACredentialOrChangeTheRoute(): void {
		$runner = $this->runner(fn (array $item) => ['headers' => ['authorization' => 'Bearer other', 'x-a' => 'b'], 'method' => 'DELETE', 'path' => '/x', 'status' => 201] + $item);
		$result = (new ScriptRule($runner))->run('return item', $this->request());

		$this->assertSame(['x-a' => 'b', 'Authorization' => 'Bearer secret'], $result['request']['headers']);
		$this->assertSame('POST', $result['request']['method']);
		$this->assertSame('/orders', $result['request']['path']);
		$this->assertArrayNotHasKey('status', $result['request']);
	}

	public function testAnAfterRuleMayChangeTheStatus(): void {
		$runner = $this->runner(fn (array $item) => ['status' => 202] + $item);
		$request = ['timing' => 'after', 'status' => 200] + $this->request();
		$this->assertSame(202, (new ScriptRule($runner))->run('return item', $request)['request']['status']);
	}

	public function testWithoutTheRunnerTheRuleFailsNamingIt(): void {
		$this->expectException(ScriptRunFailedException::class);
		$this->expectExceptionMessage('flow-code-runner');
		(new ScriptRule($this->runner(fn (array $item) => $item, false)))->run('return item', $this->request());
	}

	public function testAScriptThatReturnsNoRequestFails(): void {
		$runner = $this->runner(fn (array $item) => 'not a request');
		$this->expectException(ScriptRunFailedException::class);
		$this->expectExceptionMessage('returned no request');
		(new ScriptRule($runner))->run('return 1', $this->request());
	}

	public function testAnAnswerOverOneMegabyteFails(): void {
		$runner = $this->runner(fn (array $item) => ['body' => str_repeat('x', ScriptRule::MAX_OUTPUT_BYTES)] + $item);
		$this->expectException(ScriptRunFailedException::class);
		$this->expectExceptionMessage('more than 1 MB');
		(new ScriptRule($runner))->run('return item', $this->request());
	}

	public function testTheCeilingsComeFromTheSettingsOrTheDefaults(): void {
		$runner = $this->runner(fn (array $item) => $item);
		$this->assertSame(['timeoutMs' => 5000, 'memoryMb' => 64], (new ScriptRule($runner))->ceilings());

		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->method('getValueInt')->willReturnMap([
			['integriq', ScriptRule::SETTING_MAX_TIMEOUT, 5000, false, 2000],
			['integriq', ScriptRule::SETTING_MAX_MEMORY, 64, false, 0],
		]);
		$this->assertSame(['timeoutMs' => 2000, 'memoryMb' => 64], (new ScriptRule($runner, $config))->ceilings());
	}

	public function testLimitsAboveTheCeilingAreRefusedNamingIt(): void {
		$this->assertNull(ScriptRule::refuseLimits(1000, 32, 5000, 64));
		$this->assertStringContainsString('5000 ms', (string)ScriptRule::refuseLimits(6000, 32, 5000, 64));
		$this->assertStringContainsString('64 MB', (string)ScriptRule::refuseLimits(1000, 128, 5000, 64));
		$this->assertNotNull(ScriptRule::refuseLimits(1000, 4, 5000, 64));
	}
}

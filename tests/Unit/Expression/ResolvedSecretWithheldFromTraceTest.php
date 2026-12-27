<?php

/**
 * A resolved `env:` value never reaches a trace's step buffer.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Expression
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/expression-value-sources/spec.md#requirement-a-resolved-external-value-is-redacted-before-it-is-buffered-req-evs-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Expression;

use OCA\Integriq\Expression\EnvironmentAllowlist;
use OCA\Integriq\Expression\ExpressionValueSourceInterface;
use OCA\Integriq\Expression\ExpressionValueSourceRegistry;
use OCA\Integriq\Expression\Source\EnvironmentValueSource;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Verifies REQ-EVS-004 with the real recorder, the real registry and the real
 * `env:` source: no double stands in for the buffer that must not hold the value.
 */
class ResolvedSecretWithheldFromTraceTest extends TestCase {

	/**
	 * What app config holds.
	 *
	 * @var array<string, string>
	 */
	private array $config = [];

	/**
	 * A registry with the `env:` source over a fake environment, SMTP_* allowlisted.
	 *
	 * @param array<string, string> $environment The fake environment.
	 *
	 * @return ExpressionValueSourceRegistry The registry.
	 */
	private function registry(array $environment): ExpressionValueSourceRegistry {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default)
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		$allowlist = new EnvironmentAllowlist(appConfig: $config, logger: $this->createMock(originalClassName: LoggerInterface::class));
		$allowlist->add(key: 'SMTP_HOST', principal: 'beheerder');
		$allowlist->add(key: 'SMTP_PASSWORD', principal: 'beheerder');

		$registry = new ExpressionValueSourceRegistry(logger: $this->createMock(originalClassName: LoggerInterface::class));
		$registry->register(
			source: new EnvironmentValueSource(
				allowlist: $allowlist,
				environmentRead: static fn (string $key) => ($environment[$key] ?? false)
			)
		);

		return $registry;
	}//end registry()

	/**
	 * An allowlisted secret never reaches a trace: the step holds the marker,
	 * under a key name-based redaction does not recognise.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/expression-value-sources/spec.md#scenario-redaction-happens-before-the-write-not-on-read
	 * @spec openspec/specs/expression-value-sources/spec.md#scenario-an-allowlisted-secret-never-reaches-a-trace
	 */
	public function testAnAllowlistedSecretNeverReachesATrace(): void {
		$registry = $this->registry(environment: ['SMTP_PASSWORD' => 'hunter2-s3cret']);
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint');

		$value = $registry->resolve(
			reference: 'env:SMTP_PASSWORD',
			context: [ExpressionValueSourceRegistry::WITHHOLD_CONTEXT_KEY => $trace->withholdValue(...)]
		);
		$this->assertSame(expected: 'hunter2-s3cret', actual: $value, message: 'the caller still gets the value it asked for');

		$trace->addStep(
			type: 'rule',
			name: 'send mail',
			status: 'success',
			detail: [
				'timing' => 'before',
				'input' => ['smtp' => ['login' => $value]],
				'output' => ['log' => 'connected with hunter2-s3cret as user', 'n' => 3],
			]
		);

		$step = $trace->getSteps()[0];
		$this->assertSame(expected: SensitiveFieldRegistry::PLACEHOLDER, actual: $step['input']['smtp']['login']);
		$this->assertSame(
			expected: 'connected with ' . SensitiveFieldRegistry::PLACEHOLDER . ' as user',
			actual: $step['output']['log']
		);
		$this->assertSame(expected: 3, actual: $step['output']['n'], message: 'everything else is kept as it was');
		$this->assertStringNotContainsString(needle: 'hunter2-s3cret', haystack: json_encode($trace->getSteps()));
	}//end testAnAllowlistedSecretNeverReachesATrace()

	/**
	 * Redaction happens before the write: a step buffered BEFORE the value was
	 * resolved is scrubbed the moment it is, so the buffer never holds it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/expression-value-sources/spec.md#scenario-redaction-happens-before-the-write-not-on-read
	 */
	public function testABufferedStepIsScrubbedWhenTheSecretIsResolvedLater(): void {
		$registry = $this->registry(environment: ['SMTP_HOST' => 'mail.example.org']);
		$trace = new ExecutionTraceContext(entryPoint: 'job');
		$trace->addStep(type: 'call', name: 'probe', status: 'success', detail: ['timing' => null, 'output' => ['host' => 'mail.example.org']]);

		$registry->resolve(reference: 'env:SMTP_HOST', context: [ExpressionValueSourceRegistry::WITHHOLD_CONTEXT_KEY => $trace->withholdValue(...)]);

		$this->assertSame(expected: SensitiveFieldRegistry::PLACEHOLDER, actual: $trace->getSteps()[0]['output']['host']);
	}//end testABufferedStepIsScrubbedWhenTheSecretIsResolvedLater()

	/**
	 * Without a trace in the context nothing is withheld anywhere, and a value
	 * a source does NOT declare secret is left in the trace.
	 *
	 * @return void
	 */
	public function testOnlyADeclaredSecretIsWithheld(): void {
		$public = new class implements ExpressionValueSourceInterface {
			/**
			 * The prefix.
			 *
			 * @return string The prefix.
			 */
			public function prefix(): string {
				return 'const';
			}

			/**
			 * A value derived from the key.
			 *
			 * @param string               $key     The key.
			 * @param array<string, mixed> $context The context.
			 *
			 * @return mixed The value.
			 */
			public function resolve(string $key, array $context = []): mixed {
				return 'value-of-' . $key;
			}

			/**
			 * The description.
			 *
			 * @return array{prefix: string, writable: bool, allowlisted: bool, description: string} The description.
			 */
			public function describe(): array {
				return ['prefix' => 'const', 'writable' => false, 'allowlisted' => false, 'description' => 'test'];
			}

			/**
			 * Nothing this source answers is a secret.
			 *
			 * @param string $key The key.
			 *
			 * @return bool Always false.
			 */
			public function isSecret(string $key): bool {
				return false;
			}
		};
		$registry = new ExpressionValueSourceRegistry(logger: $this->createMock(originalClassName: LoggerInterface::class));
		$registry->register(source: $public);
		$trace = new ExecutionTraceContext(entryPoint: 'event');

		$registry->resolve(reference: 'const:A', context: [ExpressionValueSourceRegistry::WITHHOLD_CONTEXT_KEY => $trace->withholdValue(...)]);
		$trace->addStep(type: 'rule', name: 'r', status: 'success', detail: ['timing' => null, 'input' => ['a' => 'value-of-A']]);

		$this->assertSame(expected: 'value-of-A', actual: $trace->getSteps()[0]['input']['a']);
	}//end testOnlyADeclaredSecretIsWithheld()

	/**
	 * A short secret is withheld where it is the whole value, not inside every
	 * string: replacing each "25" would erase the trace.
	 *
	 * @return void
	 */
	public function testAShortSecretIsWithheldOnlyAsAWholeValue(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint');
		$trace->withholdValue(value: ['port' => 25, 'empty' => '', 'flag' => true]);

		$trace->addStep(
			type: 'call',
			name: 'c',
			status: 'success',
			detail: ['timing' => null, 'input' => ['port' => 25, 'portText' => '25', 'note' => 'took 250 ms', 'ok' => true, 'none' => null]]
		);

		$input = $trace->getSteps()[0]['input'];
		$this->assertSame(expected: SensitiveFieldRegistry::PLACEHOLDER, actual: $input['port']);
		$this->assertSame(expected: SensitiveFieldRegistry::PLACEHOLDER, actual: $input['portText']);
		$this->assertSame(expected: 'took 250 ms', actual: $input['note']);
		$this->assertTrue(condition: $input['ok'], message: 'a boolean is never withheld: true is not a secret');
		$this->assertNull(actual: $input['none']);
		$this->assertSame(expected: SensitiveFieldRegistry::PLACEHOLDER, actual: ExecutionTraceContext::WITHHELD_MARKER);
	}//end testAShortSecretIsWithheldOnlyAsAWholeValue()
	/**
	 * Withholding nothing new (an already withheld value, an empty string, a
	 * boolean) leaves the buffered steps exactly as they were.
	 *
	 * @return void
	 */
	public function testWithholdingNothingNewLeavesTheStepsAlone(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint');
		$trace->withholdValue(value: 'hunter2-s3cret');
		$trace->addStep(type: 'call', name: 'c', status: 'success', detail: ['timing' => null, 'input' => ['a' => 'hunter2-s3cret', 'b' => 'plain']]);
		$before = $trace->getSteps();

		$trace->withholdValue(value: 'hunter2-s3cret');
		$trace->withholdValue(value: ['', false]);

		$this->assertSame(expected: $before, actual: $trace->getSteps());
		$this->assertSame(expected: SensitiveFieldRegistry::PLACEHOLDER, actual: $before[0]['input']['a']);
		$this->assertSame(expected: 'plain', actual: $before[0]['input']['b']);
	}//end testWithholdingNothingNewLeavesTheStepsAlone()
}//end class

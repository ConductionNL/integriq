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
 * @spec openspec/changes/allowlisted-expression-sources/specs/expression-value-sources/spec.md#requirement-a-resolved-external-value-is-redacted-before-it-is-buffered-req-evs-004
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
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default)
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			}
		);

		$allowlist = new EnvironmentAllowlist(appConfig: $config, logger: $this->createMock(LoggerInterface::class));
		$allowlist->add(key: 'SMTP_HOST', principal: 'beheerder');
		$allowlist->add(key: 'SMTP_PASSWORD', principal: 'beheerder');

		$registry = new ExpressionValueSourceRegistry(logger: $this->createMock(LoggerInterface::class));
		$registry->register(
			new EnvironmentValueSource(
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
	 */
	public function testAnAllowlistedSecretNeverReachesATrace(): void {
		$registry = $this->registry(environment: ['SMTP_PASSWORD' => 'hunter2-s3cret']);
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint');

		$value = $registry->resolve(
			reference: 'env:SMTP_PASSWORD',
			context: [ExpressionValueSourceRegistry::TRACE_CONTEXT_KEY => $trace]
		);
		$this->assertSame('hunter2-s3cret', $value, 'the caller still gets the value it asked for');

		$trace->addStep(
			type: 'rule',
			name: 'send mail',
			timing: 'before',
			status: 'success',
			input: ['smtp' => ['login' => $value]],
			output: ['log' => 'connected with hunter2-s3cret as user', 'n' => 3]
		);

		$step = $trace->getSteps()[0];
		$this->assertSame(SensitiveFieldRegistry::PLACEHOLDER, $step['input']['smtp']['login']);
		$this->assertSame('connected with ' . SensitiveFieldRegistry::PLACEHOLDER . ' as user', $step['output']['log']);
		$this->assertSame(3, $step['output']['n'], 'everything else is kept as it was');
		$this->assertStringNotContainsString('hunter2-s3cret', json_encode($trace->getSteps()));
	}//end testAnAllowlistedSecretNeverReachesATrace()

	/**
	 * Redaction happens before the write: a step buffered BEFORE the value was
	 * resolved is scrubbed the moment it is, so the buffer never holds it.
	 *
	 * @return void
	 */
	public function testABufferedStepIsScrubbedWhenTheSecretIsResolvedLater(): void {
		$registry = $this->registry(environment: ['SMTP_HOST' => 'mail.example.org']);
		$trace = new ExecutionTraceContext(entryPoint: 'job');
		$trace->addStep(type: 'call', name: 'probe', timing: null, status: 'success', output: ['host' => 'mail.example.org']);

		$registry->resolve(reference: 'env:SMTP_HOST', context: [ExpressionValueSourceRegistry::TRACE_CONTEXT_KEY => $trace]);

		$this->assertSame(SensitiveFieldRegistry::PLACEHOLDER, $trace->getSteps()[0]['output']['host']);
	}//end testABufferedStepIsScrubbedWhenTheSecretIsResolvedLater()

	/**
	 * Without a trace in the context nothing is withheld anywhere, and a value
	 * a source does NOT declare secret is left in the trace.
	 *
	 * @return void
	 */
	public function testOnlyADeclaredSecretIsWithheld(): void {
		$public = new class implements ExpressionValueSourceInterface {
			public function prefix(): string {
				return 'const';
			}

			public function resolve(string $key, array $context = []): mixed {
				return 'value-of-' . $key;
			}

			public function describe(): array {
				return ['prefix' => 'const', 'writable' => false, 'allowlisted' => false, 'description' => 'test'];
			}

			public function isSecret(string $key): bool {
				return false;
			}
		};
		$registry = new ExpressionValueSourceRegistry(logger: $this->createMock(LoggerInterface::class));
		$registry->register($public);
		$trace = new ExecutionTraceContext(entryPoint: 'event');

		$registry->resolve(reference: 'const:A', context: [ExpressionValueSourceRegistry::TRACE_CONTEXT_KEY => $trace]);
		$trace->addStep(type: 'rule', name: 'r', timing: null, status: 'success', input: ['a' => 'value-of-A']);

		$this->assertSame('value-of-A', $trace->getSteps()[0]['input']['a']);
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
			timing: null,
			status: 'success',
			input: ['port' => 25, 'portText' => '25', 'note' => 'took 250 ms', 'ok' => true, 'none' => null]
		);

		$input = $trace->getSteps()[0]['input'];
		$this->assertSame(SensitiveFieldRegistry::PLACEHOLDER, $input['port']);
		$this->assertSame(SensitiveFieldRegistry::PLACEHOLDER, $input['portText']);
		$this->assertSame('took 250 ms', $input['note']);
		$this->assertTrue($input['ok'], 'a boolean is never withheld: true is not a secret');
		$this->assertNull($input['none']);
	}//end testAShortSecretIsWithheldOnlyAsAWholeValue()
}//end class

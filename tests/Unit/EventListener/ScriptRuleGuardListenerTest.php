<?php

/**
 * Unit tests for ScriptRuleGuardListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ScriptRuleGuardListener;
use OCA\Integriq\Service\Script\ScriptRule;
use OCA\Integriq\Service\Script\ScriptRunnerInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A script rule the instance cannot run is not stored.
 */
class ScriptRuleGuardListenerTest extends TestCase {

	/**
	 * Without the runner a script rule is refused on create and on update, naming the runner.
	 *
	 * @return void
	 */
	public function testWithoutTheRunnerAScriptRuleIsRefused(): void {
		$create = new ObjectCreatingEvent($this->rule(type: 'script', configuration: ['source' => 'return item']));
		$this->guard(available: false)->handle($create);
		$update = new ObjectUpdatingEvent($this->rule(type: 'script', configuration: ['source' => 'return item']), $this->rule(type: 'mapping', configuration: []));
		$this->guard(available: false)->handle($update);

		foreach ([$create, $update] as $event) {
			$this->assertTrue($event->isPropagationStopped());
			$this->assertSame(['script_runner_absent', 422], [$event->getErrors()['code'], $event->getErrors()['status']]);
			$this->assertStringContainsString('flow-code-runner', $event->getErrors()['message']);
		}
	}//end testWithoutTheRunnerAScriptRuleIsRefused()

	/**
	 * Limits above the ceilings and an empty source are refused, naming the ceiling.
	 *
	 * @return void
	 */
	public function testLimitsAboveTheCeilingAndNoSourceAreRefused(): void {
		$cases = [
			'script_limit_above_ceiling' => ['source' => 'return item', 'timeoutMs' => 9000],
			'script_source_missing' => ['source' => '  '],
		];
		foreach ($cases as $code => $configuration) {
			$event = new ObjectCreatingEvent($this->rule(type: 'script', configuration: $configuration));
			$this->guard(available: true)->handle($event);
			$this->assertTrue($event->isPropagationStopped(), $code);
			$this->assertSame($code, $event->getErrors()['code']);
		}

		$memory = $this->guard(available: true)->refusal(['source' => 'return item', 'memoryMb' => 128]);
		$this->assertStringContainsString('ceiling of 64 MB', $memory['message']);
	}//end testLimitsAboveTheCeilingAndNoSourceAreRefused()

	/**
	 * A well-formed script rule with the runner, another rule type, or another schema pass.
	 *
	 * @return void
	 */
	public function testARunnableScriptRuleAndOtherObjectsPass(): void {
		$ok = new ObjectCreatingEvent($this->rule(type: 'script', configuration: ['source' => 'return item', 'timeoutMs' => 200, 'memoryMb' => 16]));
		$this->guard(available: true)->handle($ok);
		$this->assertFalse($ok->isPropagationStopped());

		$mapping = new ObjectCreatingEvent($this->rule(type: 'mapping', configuration: []));
		$this->guard(available: false)->handle($mapping);
		$this->assertFalse($mapping->isPropagationStopped());

		$other = new ObjectCreatingEvent($this->rule(type: 'script', configuration: []));
		$this->guard(available: false, schema: 'call_log')->handle($other);
		$this->assertFalse($other->isPropagationStopped());
	}//end testARunnableScriptRuleAndOtherObjectsPass()

	/**
	 * Limits below the minimum are refused as too low.
	 *
	 * @return void
	 */
	public function testLimitsBelowTheMinimumAreRefused(): void {
		$refusal = $this->guard(available: true)->refusal(['source' => 'return item', 'timeoutMs' => 0, 'memoryMb' => 16]);

		$this->assertSame('script_limit_too_low', $refusal['code']);
		$this->assertSame('A script needs a time limit of at least 1 ms and a memory limit of at least 8 MB.', $refusal['message']);
	}//end testLimitsBelowTheMinimumAreRefused()

	/**
	 * An unrelated event and an object whose register cannot be resolved pass untouched.
	 *
	 * @return void
	 */
	public function testOtherEventsAndUnresolvableObjectsPass(): void {
		$event = $this->createMock(\OCP\EventDispatcher\Event::class);
		$event->expects($this->never())->method('stopPropagation');
		$this->guard(available: false)->handle($event);

		$script = new ObjectCreatingEvent($this->rule(type: 'script', configuration: []));
		$this->guard(available: false, unresolvable: true)->handle($script);
		$this->assertFalse($script->isPropagationStopped());
	}//end testOtherEventsAndUnresolvableObjectsPass()

	/**
	 * A rule of the given type.
	 *
	 * @param string $type          The rule type.
	 * @param array  $configuration The configuration.
	 *
	 * @return ObjectEntity The object.
	 */
	private function rule(string $type, array $configuration): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('r1');
		$entity->setRegister('1');
		$entity->setSchema('2');
		$entity->setObject(['name' => 'Regel', 'type' => $type, 'timing' => 'before', 'configuration' => $configuration]);
		return $entity;
	}//end rule()

	/**
	 * The guard, with a runner that is or is not there.
	 *
	 * @param bool   $available Whether the runner answers.
	 * @param string $schema    The schema slug the saved object resolves to.
	 * @param bool   $unresolvable Whether the register lookup fails.
	 *
	 * @return ScriptRuleGuardListener The guard.
	 */
	private function guard(bool $available, string $schema='rule', bool $unresolvable=false): ScriptRuleGuardListener {
		$runner = new class($available) implements ScriptRunnerInterface {
			/**
			 * @param bool $available Whether the runner answers.
			 */
			public function __construct(private bool $available) {
			}

			/**
			 * @return bool Whether the runner answers.
			 */
			public function isAvailable(): bool {
				return $this->available;
			}

			/**
			 * @param array $request The run.
			 *
			 * @return array The answer.
			 */
			public function run(array $request): array {
				return [];
			}
		};
		$slug = static fn (string $value): object => new class($value) {
			/**
			 * @param string $value The slug.
			 */
			public function __construct(private string $value) {
			}

			/**
			 * @return string The slug.
			 */
			public function getSlug(): string {
				return $this->value;
			}
		};
		$registerMapper = $this->createMock(RegisterMapper::class);
		if ($unresolvable === true) {
			$registerMapper->method('find')->willThrowException(new \RuntimeException('gone'));
		} else {
			$registerMapper->method('find')->willReturn($slug('integriq'));
		}
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn($slug($schema));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));

		return new ScriptRuleGuardListener(new ScriptRule($runner), $registerMapper, $schemaMapper, $l10n, new NullLogger());
	}//end guard()
}//end class

<?php

/**
 * The shared rule-item node: scope, config validation and failure wrapping.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowRuleLookup;
use OCA\Integriq\Flow\RuleItemNode;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\WorkflowEngine\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Covers RuleItemNode through a minimal concrete node.
 */
#[CoversClass(RuleItemNode::class)]
final class RuleItemNodeTest extends TestCase {

	/**
	 * A node whose runOne throws the given failure.
	 *
	 * @param FlowRuleLookup   $rules   The rule lookup.
	 * @param \Throwable|null  $failure The failure runOne throws.
	 *
	 * @return RuleItemNode
	 */
	private function node(FlowRuleLookup $rules, ?\Throwable $failure = null): RuleItemNode {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new class ($failure, $rules, $l10n, $this->createMock(IURLGenerator::class), $this->createMock(LoggerInterface::class)) extends RuleItemNode {
			/**
			 * @param \Throwable|null $failure The failure runOne throws.
			 * @param mixed           ...$parent The parent constructor arguments.
			 */
			public function __construct(private ?\Throwable $failure, mixed ...$parent) {
				parent::__construct(...$parent);
			}

			public function getId(): string {
				return 'integriq.probe';
			}

			public function getDisplayName(): string {
				return 'Probe';
			}

			public function getDescription(): string {
				return 'Probe node';
			}

			public function getIcon(): string {
				return '';
			}

			public function configKeys(): array {
				return ['rule'];
			}

			public function configForm(): array {
				return [];
			}

			protected function ruleType(): string {
				return 'probe';
			}

			protected function runOne(array $json, array $ruleConfig, array $config): array {
				if ($this->failure !== null) {
					throw $this->failure;
				}

				return $json + ['ran' => $ruleConfig];
			}
		};
	}//end node()

	/**
	 * A rule lookup answering a rule with the given probe configuration.
	 *
	 * @return FlowRuleLookup
	 */
	private function rules(): FlowRuleLookup {
		$rule = new ObjectEntity();
		$rule->setObject(['configuration' => ['probe' => ['x' => 1]]]);
		$rules = $this->createMock(FlowRuleLookup::class);
		$rules->method('find')->with('rule-1', 'probe', 'probe')->willReturn($rule);

		return $rules;
	}//end rules()

	/**
	 * The node is offered to admins and users only.
	 *
	 * @return void
	 */
	public function testAvailableForAdminAndUserScopes(): void {
		$node = $this->node($this->createMock(FlowRuleLookup::class));

		$this->assertTrue($node->isAvailableForScope(IManager::SCOPE_ADMIN));
		$this->assertTrue($node->isAvailableForScope(IManager::SCOPE_USER));
		$this->assertFalse($node->isAvailableForScope(99));
	}//end testAvailableForAdminAndUserScopes()

	/**
	 * A step without a rule is refused, naming the rule type.
	 *
	 * @return void
	 */
	public function testAStepWithoutARuleIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('This step needs a rule to run: set "rule" to a configured probe rule.');

		$this->node($this->createMock(FlowRuleLookup::class))->validateConfig(['rule' => '  ']);
	}//end testAStepWithoutARuleIsRefused()

	/**
	 * A node failure under the stop policy is rethrown unwrapped.
	 *
	 * @return void
	 */
	public function testANodeFailureIsRethrownAsIs(): void {
		$failure = new FlowNodeException('already a node failure', ['kind' => 'probe']);

		try {
			$this->node($this->rules(), $failure)->execute(
				new FlowNodeCall(items: [['json' => ['id' => 'a']]], config: ['rule' => 'rule-1', 'onError' => 'stop'])
			);
			$this->fail('expected the failure');
		} catch (FlowNodeException $thrown) {
			$this->assertSame($failure, $thrown);
		}
	}//end testANodeFailureIsRethrownAsIs()
}//end class

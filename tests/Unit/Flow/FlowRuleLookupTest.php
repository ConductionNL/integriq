<?php

/**
 * Unit tests for FlowRuleLookup: a rule is found and of the step's type, or refused.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowRuleLookup;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Resolve returns the rule's data; a lookup that throws is a missing rule.
 */
#[CoversClass(FlowRuleLookup::class)]
#[UsesClass(FlowNodeException::class)]
final class FlowRuleLookupTest extends TestCase {

	/**
	 * The lookup over a store answering $find.
	 *
	 * @param callable $find The find callback.
	 *
	 * @return FlowRuleLookup
	 */
	private function lookup(callable $find): FlowRuleLookup {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturnCallback($find);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new FlowRuleLookup(objects: $objects, l10n: $l10n);
	}//end lookup()

	/**
	 * A rule of the step's type resolves to its data.
	 *
	 * @return void
	 */
	public function testResolveAnswersTheRulesData(): void {
		$rule = new ObjectEntity();
		$rule->setObject(['type' => ' fetch_file ', 'configuration' => ['path' => 'a']]);

		$data = $this->lookup(static fn (): ObjectEntity => $rule)->resolve(ruleRef: 'r-1', type: 'fetch_file', kind: 'fetch-file');

		$this->assertSame(['type' => ' fetch_file ', 'configuration' => ['path' => 'a']], $data);
	}//end testResolveAnswersTheRulesData()

	/**
	 * A lookup that throws reads as a missing rule, with the kind and reference in the details.
	 *
	 * @return void
	 */
	public function testAThrowingLookupIsAMissingRule(): void {
		$lookup = $this->lookup(static function (): never {
			throw new RuntimeException('db down');
		});

		try {
			$lookup->resolve(ruleRef: 'r-1', type: 'fetch_file', kind: 'fetch-file');
			$this->fail('A missing rule must be refused');
		} catch (FlowNodeException $exception) {
			$this->assertSame('Rule "r-1" was not found.', $exception->getMessage());
			$this->assertSame(['kind' => 'fetch-file', 'rule' => 'r-1'], $exception->getDetails());
		}
	}//end testAThrowingLookupIsAMissingRule()
}//end class

<?php

/**
 * Tests for the extend-external-input flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://Integriq.app
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\ExtendExternalInputNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Service\RuleService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/**
 * Tests for the extend-external-input step.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class ExtendExternalInputNodeTest extends TestCase {

	/**
	 * The rule engine double.
	 *
	 * @var RuleService&MockObject
	 */
	private $ruleService;

	/**
	 * The object store double that resolves the rule.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $objects;

	/**
	 * The node under test.
	 *
	 * @var ExtendExternalInputNode
	 */
	private ExtendExternalInputNode $node;

	/**
	 * Build the node over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->ruleService = $this->createMock(RuleService::class);
		$this->objects = $this->createMock(ORObjectService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$this->node = new ExtendExternalInputNode(
			ruleService: $this->ruleService,
			objects: $this->objects,
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * A rule entity of the given type.
	 *
	 * @param string $type The rule type.
	 *
	 * @return ObjectEntity The rule.
	 */
	private function rule(string $type = 'extend_external_input'): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity(
			$this,
			['type' => $type, 'configuration' => ['extend_external_input' => ['validate' => false, 'properties' => []]]],
			'rule-1'
		);

	}//end rule()

	/**
	 * A call over the given records.
	 *
	 * @param array $records The item payloads.
	 * @param array $config The step config.
	 *
	 * @return FlowNodeCall The call.
	 */
	private function call(array $records, array $config = ['rule' => 'zaak-lookup']): FlowNodeCall {
		return new FlowNodeCall(
			items: array_map(static fn (array $json): array => ['json' => $json, 'binary' => []], $records),
			config: $config,
			context: ['stepId' => 'step-extend']
		);

	}//end call()

	/**
	 * The config vocabulary is pinned and every form field is a key the node reads.
	 *
	 * @return void
	 */
	public function testTheConfigVocabularyIsPinned(): void {
		$this->assertSame('openconnector.extend-external-input', $this->node->getId());
		$this->assertSame(['rule', 'onError'], $this->node->configKeys());
		foreach ($this->node->configForm() as $field) {
			$this->assertContains($field['key'], $this->node->configKeys());
		}

	}//end testTheConfigVocabularyIsPinned()

	/**
	 * A step with no rule is refused.
	 *
	 * @return void
	 */
	public function testAStepWithNoRuleIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);

		$this->node->validateConfig(config: []);

	}//end testAStepWithNoRuleIsRefused()

	/**
	 * The rule runs once per record and its extended record is passed on.
	 *
	 * @return void
	 */
	public function testTheRuleExtendsEveryRecord(): void {
		$rule = $this->rule();
		$this->objects->expects($this->once())->method('find')->willReturn($rule);

		$seen = [];
		$this->ruleService->method('extendExternalUrl')->willReturnCallback(
			static function (ObjectEntity $passed, array $data) use (&$seen, $rule): array {
				self::assertSame($rule, $passed);
				$seen[] = $data['zaak'];
				$data['extendedParameters'] = ['zaak' => ['id' => $data['zaak']]];
				return $data;
			}
		);

		$items = $this->node->execute($this->call([['zaak' => 'z-1'], ['zaak' => 'z-2']]));

		$this->assertSame(['z-1', 'z-2'], $seen);
		$this->assertCount(2, $items);
		$this->assertSame(['zaak' => ['id' => 'z-2']], $items[1]['json']['extendedParameters']);

	}//end testTheRuleExtendsEveryRecord()

	/**
	 * A rule that cannot be found fails the step, naming it, and nothing is passed on.
	 *
	 * @return void
	 */
	public function testAnUnknownRuleFailsTheStep(): void {
		$this->objects->method('find')->willReturn(null);
		$this->ruleService->expects($this->never())->method('extendExternalUrl');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Extend-external-input rule "zaak-lookup" was not found.');

		$this->node->execute($this->call([['zaak' => 'z-1']], ['rule' => 'zaak-lookup', 'onError' => 'continue']));

	}//end testAnUnknownRuleFailsTheStep()

	/**
	 * A rule of another type is refused, not run as if it extended.
	 *
	 * @return void
	 */
	public function testARuleOfAnotherTypeIsRefused(): void {
		$this->objects->method('find')->willReturn($this->rule('fetch_file'));
		$this->ruleService->expects($this->never())->method('extendExternalUrl');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('is of type "fetch_file"');

		$this->node->execute($this->call([['zaak' => 'z-1']]));

	}//end testARuleOfAnotherTypeIsRefused()

	/**
	 * The rule's 400 answer fails the step under stop, naming the rule and the reason.
	 *
	 * The negative control: if the response were passed on, the record would
	 * leave the step looking extended while it was not.
	 *
	 * @return void
	 */
	public function testAnInvalidReferenceFailsTheStepUnderStop(): void {
		$this->objects->method('find')->willReturn($this->rule());
		$this->ruleService->method('extendExternalUrl')->willReturn(
			new JSONResponse(
				data: [
					'message' => 'Invalid Input',
					'error' => 'The object on https://api.example.test/zaken/9 could not be fetched',
					'errors' => [['name' => 'zaak', 'code' => 'invalid-resource']],
				],
				statusCode: 400
			)
		);

		try {
			$this->node->execute($this->call([['zaak' => 'https://api.example.test/zaken/9']], ['rule' => 'zaak-lookup', 'onError' => 'stop']));
			$this->fail('The step passed an unextended record on.');
		} catch (FlowNodeException $exception) {
			$this->assertStringContainsString('"zaak-lookup" failed', $exception->getMessage());
			$this->assertStringContainsString('could not be fetched', $exception->getMessage());
		}

	}//end testAnInvalidReferenceFailsTheStepUnderStop()

	/**
	 * Under continue, a failed record carries error state and the page goes on.
	 *
	 * @return void
	 */
	public function testUnderContinueAFailedRecordCarriesErrorState(): void {
		$this->objects->method('find')->willReturn($this->rule());
		$this->ruleService->method('extendExternalUrl')->willReturnCallback(
			static function (ObjectEntity $rule, array $data): array {
				if ($data['zaak'] === 'z-1') {
					throw new RuntimeException('the source refused');
				}

				return $data;
			}
		);

		$items = $this->node->execute($this->call([['zaak' => 'z-1'], ['zaak' => 'z-2']], ['rule' => 'zaak-lookup', 'onError' => 'continue']));

		$this->assertCount(2, $items);
		$error = $items[0]['json'][FlowNodeSupport::ERROR_KEY];
		$this->assertSame('extend-external-input', $error['kind']);
		$this->assertSame('zaak-lookup', $error['rule']);
		$this->assertStringContainsString('the source refused', $error['message']);
		$this->assertArrayNotHasKey(FlowNodeSupport::ERROR_KEY, $items[1]['json']);

	}//end testUnderContinueAFailedRecordCarriesErrorState()

	/**
	 * An empty page resolves nothing and produces nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyPageDoesNothing(): void {
		$this->objects->expects($this->never())->method('find');

		$this->assertSame([], $this->node->execute($this->call([])));

	}//end testAnEmptyPageDoesNothing()

	/**
	 * A rule lookup that throws fails the step as an unknown rule, never with the lookup error.
	 *
	 * @return void
	 */
	public function testARuleLookupThatThrowsFailsTheStepAsNotFound(): void {
		$this->objects->method('find')->willThrowException(new \RuntimeException('database down'));
		$this->ruleService->expects($this->never())->method('extendExternalUrl');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Extend-external-input rule "zaak-lookup" was not found.');

		$this->node->execute($this->call([['zaak' => 'z-1']]));

	}//end testARuleLookupThatThrowsFailsTheStepAsNotFound()
}//end class

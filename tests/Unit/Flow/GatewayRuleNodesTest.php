<?php

/**
 * Tests for the composite, reference-number and BSN policy flow nodes.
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

use Exception;
use OCA\Integriq\Flow\AvgBsnPolicyNode;
use OCA\Integriq\Flow\CompositeFanoutNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowRuleLookup;
use OCA\Integriq\Flow\ReferenceNumberNode;
use OCA\Integriq\Rule\AvgBsnPolicyRule;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCA\Integriq\Rule\ReferenceNumberRule;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Tests for the gateway-rule steps, over the real reference-number and BSN rules.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class GatewayRuleNodesTest extends TestCase {

	/**
	 * A test BSN that passes the 11-proef. Fictitious.
	 *
	 * @var string
	 */
	private const BSN = '111222333';

	/**
	 * The object store double that resolves rules.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $objects;

	/**
	 * The composite rule double.
	 *
	 * @var CompositeFanoutRule&MockObject
	 */
	private $composite;

	/**
	 * The shared node arguments.
	 *
	 * @var array<string, mixed>
	 */
	private array $args;

	/**
	 * Build the shared doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objects = $this->createMock(ORObjectService::class);
		$this->composite = $this->createMock(CompositeFanoutRule::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$this->args = [
			'rules' => new FlowRuleLookup(objects: $this->objects, l10n: $l10n),
			'l10n' => $l10n,
			'urlGenerator' => $this->createMock(IURLGenerator::class),
			'logger' => $this->createMock(LoggerInterface::class),
		];

	}//end setUp()

	/**
	 * The store answers this rule.
	 *
	 * @param string $type The rule type.
	 * @param array $configuration The rule configuration.
	 *
	 * @return ObjectEntity The rule.
	 */
	private function givenRule(string $type, array $configuration = []): ObjectEntity {
		$rule = ObjectServiceMockBuilder::objectEntity($this, ['type' => $type, 'configuration' => $configuration], 'rule-1');
		$this->objects->method('find')->willReturn($rule);
		return $rule;

	}//end givenRule()

	/**
	 * A call over the given records.
	 *
	 * @param array $records The item payloads.
	 * @param array $config The step config.
	 *
	 * @return FlowNodeCall The call.
	 */
	private function call(array $records, array $config): FlowNodeCall {
		return new FlowNodeCall(
			items: array_map(static fn (array $json): array => ['json' => $json, 'binary' => []], $records),
			config: $config,
			context: ['stepId' => 'step-gateway']
		);

	}//end call()

	/**
	 * A record carrying a BSN-shaped identifier.
	 *
	 * @param string $bsn The number.
	 *
	 * @return array The record.
	 */
	private function partij(string $bsn): array {
		return ['partijIdentificator' => ['codeSoortObjectId' => 'bsn', 'objectId' => $bsn]];

	}//end partij()

	/**
	 * The ids and vocabularies are pinned and every form field is a key the node reads.
	 *
	 * @return void
	 */
	public function testTheVocabulariesArePinned(): void {
		$nodes = [
			'openconnector.composite-fanout' => [new CompositeFanoutNode(...['compositeFanout' => $this->composite], ...$this->args), ['rule', 'onError']],
			'openconnector.reference-number' => [new ReferenceNumberNode(...['referenceNumber' => new ReferenceNumberRule()], ...$this->args), ['rule', 'onError']],
			'openconnector.avg-bsn-policy' => [new AvgBsnPolicyNode(...['avgBsnPolicy' => new AvgBsnPolicyRule()], ...$this->args), ['rule', 'timing', 'onError']],
		];
		foreach ($nodes as $id => [$node, $keys]) {
			$this->assertSame($id, $node->getId());
			$this->assertSame($keys, $node->configKeys());
			foreach ($node->configForm() as $field) {
				$this->assertContains($field['key'], $node->configKeys(), $id);
			}
		}

	}//end testTheVocabulariesArePinned()

	/**
	 * A reference is stamped on every record, without any configuration on the rule.
	 *
	 * @return void
	 */
	public function testAReferenceIsStampedOnEveryRecord(): void {
		$this->givenRule('referentienummer');
		$node = new ReferenceNumberNode(...['referenceNumber' => new ReferenceNumberRule()], ...$this->args);

		$items = $node->execute($this->call([['title' => 'a'], ['title' => 'b']], ['rule' => 'ref']));

		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $items[0]['json']['referentienummer']);
		$this->assertNotSame($items[0]['json']['referentienummer'], $items[1]['json']['referentienummer']);
		$this->assertSame('b', $items[1]['json']['title']);

	}//end testAReferenceIsStampedOnEveryRecord()

	/**
	 * The rule's own target field and scheme are honoured.
	 *
	 * @return void
	 */
	public function testTheRulesSchemeIsHonoured(): void {
		$this->givenRule('referentienummer', ['referentienummer' => ['targetField' => 'kenmerk', 'scheme' => 'KC-{year}-{uuid}']]);
		$node = new ReferenceNumberNode(...['referenceNumber' => new ReferenceNumberRule()], ...$this->args);

		$items = $node->execute($this->call([['title' => 'a']], ['rule' => 'ref']));

		$this->assertStringStartsWith('KC-' . date('Y') . '-', $items[0]['json']['kenmerk']);

	}//end testTheRulesSchemeIsHonoured()

	/**
	 * Before storage a BSN is hashed; after, a raw one is removed.
	 *
	 * @return void
	 */
	public function testABsnIsHashedBeforeAndRemovedAfter(): void {
		$this->givenRule('avg_bsn_policy');
		$node = new AvgBsnPolicyNode(...['avgBsnPolicy' => new AvgBsnPolicyRule()], ...$this->args);

		$before = $node->execute($this->call([$this->partij(self::BSN)], ['rule' => 'bsn']));
		$after = $node->execute($this->call([$this->partij(self::BSN)], ['rule' => 'bsn', 'timing' => 'after']));

		$this->assertSame(hash('sha256', self::BSN), $before[0]['json']['partijIdentificator']['objectId']);
		$this->assertArrayNotHasKey('objectId', $after[0]['json']['partijIdentificator']);

	}//end testABsnIsHashedBeforeAndRemovedAfter()

	/**
	 * An invalid BSN fails the record instead of being stored raw.
	 *
	 * @return void
	 */
	public function testAnInvalidBsnIsMarkedNotStored(): void {
		$this->givenRule('avg_bsn_policy');
		$node = new AvgBsnPolicyNode(...['avgBsnPolicy' => new AvgBsnPolicyRule()], ...$this->args);

		$items = $node->execute($this->call([$this->partij('123456789'), $this->partij(self::BSN)], ['rule' => 'bsn', 'onError' => 'continue']));

		$this->assertStringContainsString('11-proef', $items[0]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertSame('avg-bsn-policy', $items[0]['json'][FlowNodeSupport::ERROR_KEY]['kind']);
		$this->assertArrayNotHasKey(FlowNodeSupport::ERROR_KEY, $items[1]['json']);

	}//end testAnInvalidBsnIsMarkedNotStored()

	/**
	 * An unknown timing is refused at configuration.
	 *
	 * @return void
	 */
	public function testAnUnknownTimingIsRefused(): void {
		$node = new AvgBsnPolicyNode(...['avgBsnPolicy' => new AvgBsnPolicyRule()], ...$this->args);
		$this->expectException(UnexpectedValueException::class);
		$node->validateConfig(config: ['rule' => 'bsn', 'timing' => 'during']);

	}//end testAnUnknownTimingIsRefused()

	/**
	 * The composite rule gets the record as its body and the record becomes the created parent.
	 *
	 * @return void
	 */
	public function testTheCompositeRecordBecomesTheParent(): void {
		$rule = $this->givenRule('composite_fanout', ['compositeFanout' => ['parent' => ['schema' => 'klantcontact']]]);
		$this->composite->expects($this->once())->method('apply')
			->with($rule, ['body' => ['onderwerp' => 'Vraag', 'betrokkenen' => [['rol' => 'klant']]]])
			->willReturn(['body' => ['id' => 'kc-1', 'onderwerp' => 'Vraag']]);
		$node = new CompositeFanoutNode(...['compositeFanout' => $this->composite], ...$this->args);

		$items = $node->execute($this->call([['onderwerp' => 'Vraag', 'betrokkenen' => [['rol' => 'klant']]]], ['rule' => 'composite']));

		$this->assertSame(['id' => 'kc-1', 'onderwerp' => 'Vraag'], $items[0]['json']);

	}//end testTheCompositeRecordBecomesTheParent()

	/**
	 * A composite rule without configuration, and a refused child, fail the step under stop.
	 *
	 * @return void
	 */
	public function testACompositeFailureEndsTheRunUnderStop(): void {
		$this->givenRule('composite_fanout');
		$node = new CompositeFanoutNode(...['compositeFanout' => $this->composite], ...$this->args);
		try {
			$node->execute($this->call([['onderwerp' => 'Vraag']], ['rule' => 'composite', 'onError' => 'continue']));
			$this->fail('A composite rule without configuration ran.');
		} catch (FlowNodeException $exception) {
			$this->assertStringContainsString('has no compositeFanout configuration', $exception->getMessage());
		}

		$this->setUp();
		$this->givenRule('composite_fanout', ['compositeFanout' => ['parent' => ['schema' => 'klantcontact']]]);
		$this->composite->method('apply')->willThrowException(new Exception('child betrokkene refused; all writes rolled back'));
		$node = new CompositeFanoutNode(...['compositeFanout' => $this->composite], ...$this->args);

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('rolled back');
		$node->execute($this->call([['onderwerp' => 'Vraag']], ['rule' => 'composite', 'onError' => 'stop']));

	}//end testACompositeFailureEndsTheRunUnderStop()
}//end class

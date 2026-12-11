<?php

/**
 * Tests for the self-URL / HAL links flow node.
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

use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\SelfUrlHalNode;
use OCA\Integriq\Service\EndpointServiceInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Tests for the links step.
 *
 * @spec openspec/specs/endpoint-runtime/spec.md
 */
class SelfUrlHalNodeTest extends TestCase {

	/**
	 * The renderer double.
	 *
	 * @var EndpointServiceInterface&MockObject
	 */
	private $endpoints;

	/**
	 * The object store double that resolves the endpoint.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $objects;

	/**
	 * The node under test.
	 *
	 * @var SelfUrlHalNode
	 */
	private SelfUrlHalNode $node;

	/**
	 * Build the node over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->endpoints = $this->createMock(EndpointServiceInterface::class);
		$this->objects = $this->createMock(ORObjectService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => ($parameters === [] ? $text : vsprintf($text, $parameters))
		);

		$this->node = new SelfUrlHalNode(
			endpoints: $this->endpoints,
			objects: $this->objects,
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class)
		);

	}//end setUp()

	/**
	 * A call over the given records.
	 *
	 * @param array $records The item payloads.
	 * @param array $config The step config.
	 *
	 * @return FlowNodeCall The call.
	 */
	private function call(array $records, array $config = ['endpoint' => 'klantcontacten']): FlowNodeCall {
		return new FlowNodeCall(
			items: array_map(static fn (array $json): array => ['json' => $json, 'binary' => []], $records),
			config: $config,
			context: []
		);

	}//end call()

	/**
	 * The vocabulary is pinned and a step without an endpoint is refused.
	 *
	 * @return void
	 */
	public function testTheVocabularyIsPinnedAndTheEndpointRequired(): void {
		$this->assertSame('openconnector.selfurl-hal', $this->node->getId());
		$this->assertSame(['endpoint'], $this->node->configKeys());
		$this->expectException(UnexpectedValueException::class);
		$this->node->validateConfig(config: []);

	}//end testTheVocabularyIsPinnedAndTheEndpointRequired()

	/**
	 * Every record is rendered against the named endpoint, as the endpoint rule renders it.
	 *
	 * @return void
	 */
	public function testEveryRecordIsRenderedAgainstTheNamedEndpoint(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity($this, ['endpoint' => 'klantcontacten'], 'ep-1');
		$this->objects->expects($this->once())->method('find')->willReturn($endpoint);
		$this->endpoints->expects($this->exactly(2))->method('renderSelfUrlAndHal')->willReturnCallback(
			static function (array $resource, ObjectEntity $passed) use ($endpoint): array {
				self::assertSame($endpoint, $passed);
				$resource['url'] = 'https://cloud.example.test/apps/integriq/api/endpoint/klantcontacten/' . $resource['id'];
				return $resource;
			}
		);

		$items = $this->node->execute($this->call([['id' => 'kc-1'], ['id' => 'kc-2']]));

		$this->assertSame('https://cloud.example.test/apps/integriq/api/endpoint/klantcontacten/kc-2', $items[1]['json']['url']);

	}//end testEveryRecordIsRenderedAgainstTheNamedEndpoint()

	/**
	 * An unknown endpoint fails the step and renders nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownEndpointFailsTheStep(): void {
		$this->objects->method('find')->willReturn(null);
		$this->endpoints->expects($this->never())->method('renderSelfUrlAndHal');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Endpoint "klantcontacten" was not found.');
		$this->node->execute($this->call([['id' => 'kc-1']]));

	}//end testAnUnknownEndpointFailsTheStep()

	/**
	 * A failing endpoint read fails the step like an unknown endpoint.
	 *
	 * @return void
	 */
	public function testAFailingEndpointReadFailsTheStep(): void {
		$this->objects->method('find')->willThrowException(new \RuntimeException('database down'));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Endpoint "klantcontacten" was not found.');
		$this->node->execute($this->call([['id' => 'kc-1']]));

	}//end testAFailingEndpointReadFailsTheStep()

	/**
	 * No items means no endpoint read and no output.
	 *
	 * @return void
	 */
	public function testNoItemsReadsNothing(): void {
		$this->objects->expects($this->never())->method('find');
		$this->assertSame([], $this->node->execute($this->call([])));

	}//end testNoItemsReadsNothing()
}//end class

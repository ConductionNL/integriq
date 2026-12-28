<?php

/**
 * Tail coverage tests for DownloadNode.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\DownloadNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Service\DownloadRuleFile;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService as ORFileService;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\Files\File;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers a rule lookup that throws, an object id that resolves to nothing and
 * a FlowNodeException passed through unwrapped.
 */
#[CoversClass(\OCA\Integriq\Flow\DownloadNode::class)]
class DownloadNodeTail2Test extends TestCase {

	private $objects;

	private $files;

	private DownloadNode $node;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objects = $this->createMock(ORObjectService::class);
		$this->files = $this->createMock(ORFileService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => (is_array($parameters) === true && $parameters !== []) ? vsprintf($text, $parameters) : $text
		);

		$this->node = new DownloadNode(
			downloadFile: new DownloadRuleFile(files: $this->files),
			objects: $this->objects,
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * Answer the download rule for a rule lookup and the given objects otherwise.
	 *
	 * @param array<string,ObjectEntity> $objects The objects by id.
	 *
	 * @return void
	 */
	private function givenRuleAnd(array $objects): void {
		$rule = ObjectServiceMockBuilder::objectEntity($this, ['type' => 'download', 'configuration' => []], 'rule-1');
		$this->objects->method('find')->willReturnCallback(
			static fn ($id, $options = null): ?ObjectEntity => ($options !== null) ? $rule : ($objects[$id] ?? null)
		);
	}//end givenRuleAnd()

	/**
	 * A one-record call.
	 *
	 * @param array $json The record.
	 * @param string $onError The error policy.
	 *
	 * @return FlowNodeCall
	 */
	private function call(array $json, string $onError): FlowNodeCall {
		return new FlowNodeCall(
			items: [['json' => $json, 'binary' => []]],
			config: ['rule' => 'besluit-pdf', 'onError' => $onError],
			context: ['stepId' => 'step-download']
		);
	}//end call()

	/**
	 * A rule lookup that throws is reported as a rule that was not found.
	 *
	 * @return void
	 */
	public function testARuleLookupThatThrowsIsNotFound(): void {
		$this->objects->method('find')->willThrowException(new RuntimeException('no such object'));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Download rule "besluit-pdf" was not found.');

		$this->node->execute($this->call(['id' => 'obj-1'], 'stop'));
	}//end testARuleLookupThatThrowsIsNotFound()

	/**
	 * An object id that resolves to no object marks the record under continue.
	 *
	 * @return void
	 */
	public function testAnUnknownObjectCarriesErrorStateUnderContinue(): void {
		$this->givenRuleAnd([]);

		$items = $this->node->execute($this->call(['id' => 'obj-missing'], 'continue'));

		$this->assertCount(1, $items);
		$this->assertSame(
			'Download rule "besluit-pdf" failed: Object "obj-missing" was not found.',
			$items[0]['json'][FlowNodeSupport::ERROR_KEY]['message']
		);
	}//end testAnUnknownObjectCarriesErrorStateUnderContinue()

	/**
	 * A FlowNodeException from the download is rethrown as-is, not wrapped again.
	 *
	 * @return void
	 */
	public function testAFlowNodeExceptionIsNotWrappedAgain(): void {
		$this->givenRuleAnd(['obj-1' => ObjectServiceMockBuilder::objectEntity($this, [], 'obj-1')]);
		$original = new FlowNodeException('storage quarantined', ['kind' => 'download']);
		$file = $this->createMock(File::class);
		$file->method('getContent')->willThrowException($original);
		$this->files->method('getFile')->willReturn($file);

		try {
			$this->node->execute($this->call(['id' => 'obj-1', 'parameters' => ['filename' => 'x.pdf']], 'stop'));
			$this->fail('Expected a FlowNodeException.');
		} catch (FlowNodeException $e) {
			$this->assertSame($original, $e);
		}
	}//end testAFlowNodeExceptionIsNotWrappedAgain()
}//end class

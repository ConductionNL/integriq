<?php

/**
 * Tests for the file-parts flow nodes and their rule-per-item base.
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

use OCA\Integriq\Flow\FilePartsCreateNode;
use OCA\Integriq\Flow\FilePartUploadNode;
use OCA\Integriq\Flow\FlowNodeException;
use OCA\Integriq\Flow\FlowNodeSupport;
use OCA\Integriq\Flow\FlowRuleLookup;
use OCA\Integriq\Service\FilePartRules;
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
 * Tests for the fileparts-create and filepart-upload steps.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class FilePartNodesTest extends TestCase {

	/**
	 * The object store double that resolves rules.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $objects;

	/**
	 * The file-part work double.
	 *
	 * @var FilePartRules&MockObject
	 */
	private $fileParts;

	/**
	 * The create node.
	 *
	 * @var FilePartsCreateNode
	 */
	private FilePartsCreateNode $create;

	/**
	 * The upload node.
	 *
	 * @var FilePartUploadNode
	 */
	private FilePartUploadNode $upload;

	/**
	 * Build both nodes over doubles and a real rule lookup.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objects = $this->createMock(ORObjectService::class);
		$this->fileParts = $this->createMock(FilePartRules::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
		);

		$rules = new FlowRuleLookup(objects: $this->objects, l10n: $l10n);
		$args = [
			'fileParts' => $this->fileParts,
			'rules' => $rules,
			'l10n' => $l10n,
			'urlGenerator' => $this->createMock(IURLGenerator::class),
			'logger' => $this->createMock(LoggerInterface::class),
		];
		$this->create = new FilePartsCreateNode(...$args);
		$this->upload = new FilePartUploadNode(...$args);

	}//end setUp()

	/**
	 * The store answers this rule.
	 *
	 * @param string|null $type The rule type, or null for a missing rule.
	 * @param array $configuration The rule configuration.
	 *
	 * @return void
	 */
	private function givenRule(?string $type, array $configuration = []): void {
		$rule = null;
		if ($type !== null) {
			$rule = ObjectServiceMockBuilder::objectEntity($this, ['type' => $type, 'configuration' => $configuration], 'rule-1');
		}

		$this->objects->method('find')->willReturn($rule);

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
			context: ['stepId' => 'step-parts']
		);

	}//end call()

	/**
	 * Both vocabularies are pinned and every form field is a key the node reads.
	 *
	 * @return void
	 */
	public function testTheConfigVocabulariesArePinned(): void {
		$this->assertSame('openconnector.fileparts-create', $this->create->getId());
		$this->assertSame('openconnector.filepart-upload', $this->upload->getId());
		$this->assertSame(['rule', 'register', 'schema', 'objectIdPath', 'onError'], $this->create->configKeys());
		$this->assertSame(['rule', 'objectIdPath', 'onError'], $this->upload->configKeys());
		foreach ([$this->create, $this->upload] as $node) {
			foreach ($node->configForm() as $field) {
				$this->assertContains($field['key'], $node->configKeys());
			}
		}

	}//end testTheConfigVocabulariesArePinned()

	/**
	 * A create step without the object's register and schema is refused.
	 *
	 * @return void
	 */
	public function testACreateStepWithoutRegisterAndSchemaIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->create->validateConfig(config: ['rule' => 'parts']);

	}//end testACreateStepWithoutRegisterAndSchemaIsRefused()

	/**
	 * The create rule runs per record against the step's register and schema.
	 *
	 * @return void
	 */
	public function testTheCreateRuleRunsWithTheStepsTarget(): void {
		$this->givenRule('fileparts_create', ['fileparts_create' => ['sizeLocation' => 'size', 'schemaId' => '9']]);

		$seen = [];
		$this->fileParts->method('createParts')->willReturnCallback(
			static function (array $config, array $data, string $objectId, string $registerId, string $superSchemaId, callable $present) use (&$seen): array {
				$seen[] = [$config['schemaId'], $objectId, $registerId, $superSchemaId];
				$part = new ObjectEntity();
				$part->setUuid('part-1');
				$part->setObject(['order' => 1]);
				$data['fileParts'] = [$present(null, $part)];
				return $data;
			}
		);

		$items = $this->create->execute($this->call([['id' => 'obj-1', 'size' => 10]], ['rule' => 'parts', 'register' => '3', 'schema' => '7']));

		$this->assertSame([['9', 'obj-1', '3', '7']], $seen);
		// The stored part comes back as stored, without endpoint URL rewriting.
		$this->assertSame([['uuid' => 'part-1', 'order' => 1]], $items[0]['json']['fileParts']);

	}//end testTheCreateRuleRunsWithTheStepsTarget()

	/**
	 * A part the schema refuses fails the record under stop.
	 *
	 * @return void
	 */
	public function testARefusedPartFailsUnderStop(): void {
		$this->givenRule('fileparts_create', ['fileparts_create' => ['sizeLocation' => 'size']]);
		$this->fileParts->method('createParts')->willReturn(new JSONResponse(['message' => 'Validation failed'], 400));

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Rule "parts" failed: Validation failed');
		$this->create->execute($this->call([['id' => 'obj-1']], ['rule' => 'parts', 'register' => '3', 'schema' => '7', 'onError' => 'stop']));

	}//end testARefusedPartFailsUnderStop()

	/**
	 * A missing rule, a rule of another type and a rule without its configuration fail the step.
	 *
	 * @return void
	 */
	public function testABadRuleFailsTheStepWhateverOnErrorSays(): void {
		$cases = [
			'missing' => [null, [], 'Rule "parts" was not found.'],
			'other type' => ['download', [], 'is of type "download", not fileparts_create'],
			'no configuration' => ['fileparts_create', [], 'has no fileparts_create configuration'],
		];
		foreach ($cases as $name => [$type, $configuration, $message]) {
			$this->setUp();
			$this->givenRule($type, $configuration);
			$this->fileParts->expects($this->never())->method('createParts');
			try {
				$this->create->execute($this->call([['id' => 'obj-1']], ['rule' => 'parts', 'register' => '3', 'schema' => '7', 'onError' => 'continue']));
				$this->fail($name . ': the step ran');
			} catch (FlowNodeException $exception) {
				$this->assertStringContainsString($message, $exception->getMessage(), $name);
			}
		}

	}//end testABadRuleFailsTheStepWhateverOnErrorSays()

	/**
	 * A written part passes on with its outcome.
	 *
	 * @return void
	 */
	public function testAWrittenPartPassesOn(): void {
		$this->givenRule('filepart_upload', ['filepart_upload' => ['mappingId' => 'm-in']]);
		$this->fileParts->expects($this->once())->method('uploadPart')
			->with(['mappingId' => 'm-in'], ['id' => 'p-1', 'order' => 1, 'data' => 'abc'], 'p-1')
			->willReturn(['id' => 'p-1', 'order' => 1, 'body' => ['successful' => true]]);

		$items = $this->upload->execute($this->call([['id' => 'p-1', 'order' => 1, 'data' => 'abc']], ['rule' => 'upload']));

		$this->assertTrue($items[0]['json']['body']['successful']);

	}//end testAWrittenPartPassesOn()

	/**
	 * A part that could not be written is marked under continue, not completed.
	 *
	 * The negative control: the endpoint answers it with successful false; a
	 * flow that passed it on would report the upload as done.
	 *
	 * @return void
	 */
	public function testAnUnwrittenPartIsMarkedUnderContinue(): void {
		$this->givenRule('filepart_upload', ['filepart_upload' => ['mappingId' => 'm-in']]);
		$this->fileParts->method('uploadPart')->willReturnCallback(
			static function (array $config, array $data, ?string $objectId): array {
				if ($objectId === 'p-2') {
					throw new RuntimeException('the cache lost the upload');
				}

				return ['id' => $objectId, 'body' => ['successful' => $objectId === 'p-1']];
			}
		);

		$items = $this->upload->execute(
			$this->call([['id' => 'p-1'], ['id' => 'p-2'], ['id' => 'p-3'], ['order' => 4]], ['rule' => 'upload', 'onError' => 'continue'])
		);

		$this->assertCount(4, $items);
		$this->assertArrayNotHasKey(FlowNodeSupport::ERROR_KEY, $items[0]['json']);
		$this->assertStringContainsString('the cache lost the upload', $items[1]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertStringContainsString('File part "p-3" could not be written.', $items[2]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertStringContainsString('no object id at "id"', $items[3]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertSame('filepart-upload', $items[2]['json'][FlowNodeSupport::ERROR_KEY]['kind']);

	}//end testAnUnwrittenPartIsMarkedUnderContinue()

	/**
	 * An empty page resolves nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyPageDoesNothing(): void {
		$this->objects->expects($this->never())->method('find');
		$this->assertSame([], $this->upload->execute($this->call([], ['rule' => 'upload'])));

	}//end testAnEmptyPageDoesNothing()
}//end class

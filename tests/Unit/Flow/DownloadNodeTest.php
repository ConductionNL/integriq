<?php

/**
 * Tests for the download flow node and the file it picks.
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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Tests for the download step, over the real DownloadRuleFile.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class DownloadNodeTest extends TestCase {

	/**
	 * The object store double: resolves the rule and the objects.
	 *
	 * @var ORObjectService&MockObject
	 */
	private $objects;

	/**
	 * OpenRegister's file service double.
	 *
	 * @var ORFileService&MockObject
	 */
	private $files;

	/**
	 * The node under test.
	 *
	 * @var DownloadNode
	 */
	private DownloadNode $node;

	/**
	 * Build the node over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objects = $this->createMock(ORObjectService::class);
		$this->files = $this->createMock(ORFileService::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, $parameters = []): string {
				if (is_array($parameters) === false || $parameters === []) {
					return $text;
				}

				return vsprintf($text, $parameters);
			}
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
	 * A rule entity.
	 *
	 * @param string $type The rule type.
	 * @param array $configuration The rule configuration.
	 *
	 * @return ObjectEntity The rule.
	 */
	private function rule(string $type = 'download', array $configuration = []): ObjectEntity {
		return ObjectServiceMockBuilder::objectEntity($this, ['type' => $type, 'configuration' => $configuration], 'rule-1');
	}//end rule()

	/**
	 * A file double.
	 *
	 * @param string $name The file name.
	 * @param string $content The content.
	 *
	 * @return File The file.
	 */
	private function file(string $name, string $content): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getContent')->willReturn($content);
		$file->method('getMimeType')->willReturn('application/pdf');
		return $file;
	}//end file()

	/**
	 * The object store answers the rule by its reference and objects by id.
	 *
	 * @param ObjectEntity|null $rule The rule, or null when missing.
	 * @param array<string, ObjectEntity> $objects The objects by id.
	 *
	 * @return void
	 */
	private function given(?ObjectEntity $rule, array $objects = []): void {
		$this->objects->method('find')->willReturnCallback(
			static function ($id, $options = null) use ($rule, $objects): ?ObjectEntity {
				if ($options !== null) {
					return $rule;
				}

				return $objects[$id] ?? null;
			}
		);
	}//end given()

	/**
	 * A call over the given records.
	 *
	 * @param array $records The item payloads.
	 * @param array $config The step config.
	 *
	 * @return FlowNodeCall The call.
	 */
	private function call(array $records, array $config = ['rule' => 'besluit-pdf']): FlowNodeCall {
		return new FlowNodeCall(
			items: array_map(static fn (array $json): array => ['json' => $json, 'binary' => []], $records),
			config: $config,
			context: ['stepId' => 'step-download']
		);
	}//end call()

	/**
	 * The config vocabulary is pinned and every form field is a key the node reads.
	 *
	 * @return void
	 */
	public function testTheConfigVocabularyIsPinned(): void {
		$this->assertSame('openconnector.download', $this->node->getId());
		$this->assertSame(['rule', 'objectIdPath', 'binaryProperty', 'onError'], $this->node->configKeys());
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
	 * The object's only file is attached to the record, base64, with its name and type.
	 *
	 * @return void
	 */
	public function testTheObjectsFileIsAttached(): void {
		$object = ObjectServiceMockBuilder::objectEntity($this, ['title' => 'Besluit 12'], 'obj-1');
		$object->setFiles([['title' => 'besluit-12.pdf']]);
		$this->given($this->rule(), ['obj-1' => $object]);
		$this->files->expects($this->once())->method('getFile')->with($object, 'besluit-12.pdf')
			->willReturn($this->file('besluit-12.pdf', '%PDF-1.7 body'));

		$items = $this->node->execute($this->call([['id' => 'obj-1']]));

		$this->assertSame(
			['data' => base64_encode('%PDF-1.7 body'), 'mimeType' => 'application/pdf', 'fileName' => 'besluit-12.pdf', 'fileSize' => 13],
			$items[0]['binary']['data']
		);
		$this->assertSame(['id' => 'obj-1'], $items[0]['json']);
	}//end testTheObjectsFileIsAttached()

	/**
	 * The rule's filenamePosition, the id path and the binary name are honoured.
	 *
	 * @return void
	 */
	public function testTheRulePicksTheFileByPosition(): void {
		$object = ObjectServiceMockBuilder::objectEntity($this, ['document' => ['name' => 'brief.pdf']], 'obj-2');
		$this->given($this->rule('download', ['filenamePosition' => 'document.name']), ['obj-2' => $object]);
		$this->files->method('getFiles')->willReturn([$this->file('a.pdf', 'a'), $this->file('brief.pdf', 'b')]);
		$this->files->expects($this->once())->method('getFile')->with($object, 'brief.pdf')
			->willReturn($this->file('brief.pdf', 'brief'));

		$items = $this->node->execute(
			$this->call([['zaak' => ['uuid' => 'obj-2']]], ['rule' => 'besluit-pdf', 'objectIdPath' => 'zaak.uuid', 'binaryProperty' => 'brief'])
		);

		$this->assertSame('brief.pdf', $items[0]['binary']['brief']['fileName']);
	}//end testTheRulePicksTheFileByPosition()

	/**
	 * An unknown rule fails the step, whatever onError says.
	 *
	 * @return void
	 */
	public function testAnUnknownRuleFailsTheStep(): void {
		$this->given(null);
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('Download rule "besluit-pdf" was not found.');
		$this->node->execute($this->call([['id' => 'obj-1']], ['rule' => 'besluit-pdf', 'onError' => 'continue']));
	}//end testAnUnknownRuleFailsTheStep()

	/**
	 * A rule of another type is refused.
	 *
	 * @return void
	 */
	public function testARuleOfAnotherTypeIsRefused(): void {
		$this->given($this->rule('fetch_file'));
		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('is of type "fetch_file"');
		$this->node->execute($this->call([['id' => 'obj-1']]));
	}//end testARuleOfAnotherTypeIsRefused()

	/**
	 * Several files and no way to choose fails the item under stop; nothing is attached.
	 *
	 * @return void
	 */
	public function testAFileThatCannotBeDeterminedFailsUnderStop(): void {
		$object = ObjectServiceMockBuilder::objectEntity($this, [], 'obj-3');
		$this->given($this->rule(), ['obj-3' => $object]);
		$this->files->method('getFiles')->willReturn([$this->file('a.pdf', 'a'), $this->file('b.pdf', 'b')]);
		$this->files->expects($this->never())->method('getFile');

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('File could not be determined');
		$this->node->execute($this->call([['id' => 'obj-3']], ['rule' => 'besluit-pdf', 'onError' => 'stop']));
	}//end testAFileThatCannotBeDeterminedFailsUnderStop()

	/**
	 * A named file that is not there fails instead of attaching nothing.
	 *
	 * @return void
	 */
	public function testAMissingFileFails(): void {
		$object = ObjectServiceMockBuilder::objectEntity($this, [], 'obj-4');
		$this->given($this->rule(), ['obj-4' => $object]);
		$this->files->method('getFile')->willReturn(null);

		$this->expectException(FlowNodeException::class);
		$this->expectExceptionMessage('File "gone.pdf" was not found on the object');
		$this->node->execute($this->call([['id' => 'obj-4', 'parameters' => ['filename' => 'gone.pdf']]]));
	}//end testAMissingFileFails()

	/**
	 * Under continue, a record without an object carries error state and the page goes on.
	 *
	 * @return void
	 */
	public function testUnderContinueARecordWithoutObjectCarriesErrorState(): void {
		$object = ObjectServiceMockBuilder::objectEntity($this, [], 'obj-5');
		$this->given($this->rule(), ['obj-5' => $object]);
		$this->files->method('getFile')->willReturn($this->file('x.pdf', 'x'));

		$items = $this->node->execute(
			$this->call([['title' => 'no id'], ['id' => 'obj-5', 'parameters' => ['filename' => 'x.pdf']]], ['rule' => 'besluit-pdf', 'onError' => 'continue'])
		);

		$this->assertCount(2, $items);
		$this->assertSame('download', $items[0]['json'][FlowNodeSupport::ERROR_KEY]['kind']);
		$this->assertSame('besluit-pdf', $items[0]['json'][FlowNodeSupport::ERROR_KEY]['rule']);
		$this->assertStringContainsString('no object id at "id"', $items[0]['json'][FlowNodeSupport::ERROR_KEY]['message']);
		$this->assertArrayNotHasKey('data', $items[0]['binary']);
		$this->assertSame('x.pdf', $items[1]['binary']['data']['fileName']);
	}//end testUnderContinueARecordWithoutObjectCarriesErrorState()

	/**
	 * An empty page loads nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyPageDoesNothing(): void {
		$this->objects->expects($this->never())->method('find');
		$this->assertSame([], $this->node->execute($this->call([])));
	}//end testAnEmptyPageDoesNothing()
}//end class

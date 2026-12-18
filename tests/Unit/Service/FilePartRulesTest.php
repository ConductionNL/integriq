<?php

/**
 * Unit tests for FilePartRules: splitting an upload into stored parts, and writing one part.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\FilePartRules;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\StorageService;
use OCA\OpenRegister\Db\Mapping;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Exception\ValidationException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * The fileparts_create and filepart_upload work.
 */
#[CoversClass(FilePartRules::class)]
#[UsesClass(RegisterSave::class)]
class FilePartRulesTest extends TestCase {

	private ObjectService&MockObject $objects;

	private OrObjectService&MockObject $openRegister;

	private MappingService&MockObject $mappings;

	private StorageService&MockObject $storage;

	private ContainerInterface&MockObject $container;

	/**
	 * The objects saved, as [object, options].
	 *
	 * @var array<int,array{0:mixed,1:ObjectSaveOptions}>
	 */
	private array $saved = [];

	protected function setUp(): void {
		$this->openRegister = $this->createMock(OrObjectService::class);
		$this->objects = $this->createMock(ObjectService::class);
		$this->objects->method('getOpenRegisters')->willReturn($this->openRegister);
		$this->mappings = $this->createMock(MappingService::class);
		$this->storage = $this->createMock(StorageService::class);
		$this->container = $this->createMock(ContainerInterface::class);
	}//end setUp()

	/**
	 * The rules over the doubles.
	 *
	 * @return FilePartRules
	 */
	private function rules(): FilePartRules {
		return new FilePartRules($this->objects, $this->mappings, $this->storage, $this->container);
	}//end rules()

	/**
	 * Wire the object, its folder and the save recorder for createParts().
	 *
	 * @return void
	 */
	private function objectInFolder(): void {
		$object = new ObjectEntity();
		$this->openRegister->expects(self::once())->method('setRegister')->with('reg-1')->willReturnSelf();
		$this->openRegister->expects(self::once())->method('setSchema')->with('super-1')->willReturnSelf();
		$this->openRegister->expects(self::once())->method('find')->with('obj-1')->willReturn($object);

		$folder = new class {
			public function getPath(): string {
				return '/admin/files/Open Registers/obj-1';
			}
		};
		$fileService = new class ($object, $folder) {
			public function __construct(private ObjectEntity $expected, private object $folder) {
			}

			public function getObjectFolder(ObjectEntity $object): object {
				if ($object !== $this->expected) {
					throw new \LogicException('Folder asked for another object.');
				}

				return $this->folder;
			}
		};
		$this->container->expects(self::once())->method('get')->with('OCA\OpenRegister\Service\FileService')->willReturn($fileService);

		$this->openRegister->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options, ...$rest): ObjectEntity {
				$this->saved[] = [$object, $options];
				$entity = new ObjectEntity();
				if (is_array($object) === true && isset($object['id']) === true) {
					$entity->setUuid((string)$object['id']);
				}

				return $entity;
			}
		);
	}//end objectInFolder()

	public function testPartsAreCreatedStoredAndReturnedWithTheRecord(): void {
		$this->objectInFolder();
		$this->storage->expects(self::once())->method('createUpload')
			->with('/admin/files/Open Registers/obj-1', 'report.pdf', 2048, 'obj-1')
			->willReturn([['id' => 'p-1', 'order' => 1], ['id' => 'p-2', 'order' => 2]]);
		$this->mappings->expects(self::never())->method('getMapping');

		$present = fn ($mapper, ObjectEntity $part): array => ['id' => $part->getUuid(), 'presented' => true, 'mapper' => $mapper === $this->openRegister];

		$result = $this->rules()->createParts(
			config: ['sizeLocation' => 'meta.size', 'schemaId' => 'part-schema'],
			data: ['meta' => ['size' => 2048], 'filename' => 'report.pdf'],
			objectId: 'obj-1',
			registerId: 'reg-1',
			superSchemaId: 'super-1',
			present: $present
		);

		$parts = [['id' => 'p-1', 'presented' => true, 'mapper' => true], ['id' => 'p-2', 'presented' => true, 'mapper' => true]];
		self::assertSame(['meta' => ['size' => 2048], 'filename' => 'report.pdf', 'fileParts' => $parts], $result);

		self::assertCount(3, $this->saved);
		self::assertSame(['id' => 'p-1', 'order' => 1], $this->saved[0][0]);
		self::assertSame(['reg-1', 'part-schema', 'p-1'], [$this->saved[0][1]->target->register, $this->saved[0][1]->target->schema, $this->saved[0][1]->uuid]);
		self::assertSame('p-2', $this->saved[1][1]->uuid);
		// The record itself is saved with the part ids, not the presented parts.
		self::assertSame(['meta' => ['size' => 2048], 'filename' => 'report.pdf', 'fileParts' => ['p-1', 'p-2']], $this->saved[2][0]);
		// ... and updates the record in its own (super) schema, not a new part-schema object.
		self::assertSame(['reg-1', 'super-1', 'obj-1'], [$this->saved[2][1]->target->register, $this->saved[2][1]->target->schema, $this->saved[2][1]->uuid]);
	}//end testPartsAreCreatedStoredAndReturnedWithTheRecord()

	public function testAnUnavailableFileServiceAnswers503AndStoresNothing(): void {
		$this->openRegister->method('setRegister')->willReturnSelf();
		$this->openRegister->method('setSchema')->willReturnSelf();
		$this->openRegister->method('find')->willReturn(new ObjectEntity());
		$this->container->method('get')->willThrowException(new class ('no file service') extends \RuntimeException implements ContainerExceptionInterface {
		});
		$this->storage->expects(self::never())->method('createUpload');

		$result = $this->rules()->createParts(
			config: ['sizeLocation' => 'size', 'schemaId' => 'part-schema'],
			data: ['size' => 1, 'filename' => 'a.bin'],
			objectId: 'obj-1',
			registerId: 'reg-1',
			superSchemaId: 'super-1',
			present: fn ($mapper, ObjectEntity $part): array => []
		);

		self::assertInstanceOf(JSONResponse::class, $result);
		self::assertSame(503, $result->getStatus());
	}//end testAnUnavailableFileServiceAnswers503AndStoresNothing()

	public function testAMappingShapesEachPartAndCustomLocationsAreUsed(): void {
		$this->objectInFolder();
		$mapping = new Mapping();
		$this->mappings->expects(self::once())->method('getMapping')->with('map-1')->willReturn($mapping);
		$this->mappings->expects(self::once())->method('executeMapping')
			->with($mapping, ['id' => 'raw-1'])
			->willReturn(['id' => 'mapped-1', 'kind' => 'part']);
		$this->storage->method('createUpload')->with(self::anything(), 'a.bin', 10, 'obj-1')->willReturn([['id' => 'raw-1']]);

		$result = $this->rules()->createParts(
			config: ['sizeLocation' => 'size', 'schemaId' => 'part-schema', 'filenameLocation' => 'name', 'filePartLocation' => 'parts', 'mappingId' => 'map-1'],
			data: ['size' => 10, 'name' => 'a.bin'],
			objectId: 'obj-1',
			registerId: 'reg-1',
			superSchemaId: 'super-1',
			present: fn ($mapper, ObjectEntity $part): array => ['id' => $part->getUuid()]
		);

		self::assertSame(['size' => 10, 'name' => 'a.bin', 'parts' => [['id' => 'mapped-1']]], $result);
		self::assertSame(['id' => 'mapped-1', 'kind' => 'part'], $this->saved[0][0]);
		self::assertSame('mapped-1', $this->saved[0][1]->uuid);
		self::assertSame(['size' => 10, 'name' => 'a.bin', 'parts' => ['mapped-1']], $this->saved[1][0]);
		self::assertSame(['super-1', 'obj-1'], [$this->saved[1][1]->target->schema, $this->saved[1][1]->uuid]);
	}//end testAMappingShapesEachPartAndCustomLocationsAreUsed()

	public function testTheFirstRefusedPartIsAnsweredAndTheRecordIsNotSaved(): void {
		$object = new ObjectEntity();
		$this->openRegister->method('setRegister')->willReturnSelf();
		$this->openRegister->method('setSchema')->willReturnSelf();
		$this->openRegister->method('find')->willReturn($object);
		$this->container->method('get')->willReturn(
			new class {
				public function getObjectFolder(ObjectEntity $object): object {
					return new class {
						public function getPath(): string {
							return '/f';
						}
					};
				}
			}
		);
		$this->storage->method('createUpload')->willReturn([['id' => 'p-1'], ['id' => 'p-2'], ['id' => 'p-3']]);

		$refusal = new ValidationException('bad part');
		$calls = 0;
		$this->openRegister->expects(self::exactly(3))->method('saveObject')->willReturnCallback(
			function ($object) use (&$calls, $refusal): ObjectEntity {
				$calls++;
				if ($object['id'] !== 'p-1') {
					throw $refusal;
				}

				return new ObjectEntity();
			}
		);
		$first = new JSONResponse(['error' => 'first'], 400);
		$second = new JSONResponse(['error' => 'second'], 400);
		$this->openRegister->expects(self::exactly(2))->method('handleValidationException')
			->with($refusal)
			->willReturnOnConsecutiveCalls($first, $second);

		$result = $this->rules()->createParts(
			config: ['sizeLocation' => 'size', 'schemaId' => 'part-schema'],
			data: ['size' => 3, 'filename' => 'x'],
			objectId: 'obj-1',
			registerId: 'reg-1',
			superSchemaId: 'super-1',
			present: fn ($mapper, ObjectEntity $part): array => ['id' => 'p-1']
		);

		self::assertSame($first, $result);
		self::assertSame(3, $calls);
	}//end testTheFirstRefusedPartIsAnsweredAndTheRecordIsNotSaved()

	/**
	 * A mapper double for the part object.
	 *
	 * @param ObjectEntity $part The stored part.
	 *
	 * @return object The mapper, recording what it updated.
	 */
	private function partMapper(ObjectEntity $part): object {
		return new class ($part) {
			public array $updated = [];

			public array $found = [];

			public function __construct(private ObjectEntity $part) {
			}

			public function find(?string $id): ObjectEntity {
				$this->found[] = $id;
				return $this->part;
			}

			public function update(ObjectEntity $entity): ObjectEntity {
				$this->updated[] = $entity;
				return $entity;
			}
		};
	}//end partMapper()

	public function testAPartIsWrittenAndItsOutcomeStored(): void {
		$part = new ObjectEntity();
		$mapper = $this->partMapper($part);
		$this->openRegister->method('getMapper')->with('objectEntity')->willReturn($mapper);
		$this->storage->expects(self::once())->method('writePart')->with(3, 'p-3', 'Y29udGVudA==')->willReturn(true);
		$this->mappings->expects(self::never())->method('executeMapping');

		$result = $this->rules()->uploadPart([], ['order' => 3, 'id' => 'p-3', 'data' => 'Y29udGVudA=='], 'p-3');

		// The raw chunk is written to storage, not kept on the part object or in the answer.
		$stored = ['order' => 3, 'id' => 'p-3', 'successful' => true];
		self::assertSame(['order' => 3, 'id' => 'p-3', 'body' => $stored], $result);
		self::assertSame(['p-3'], $mapper->found);
		self::assertSame([$part], $mapper->updated);
		self::assertSame($stored, $part->getObject());
	}//end testAPartIsWrittenAndItsOutcomeStored()

	public function testMappingsInAndOutShapeTheWrittenPart(): void {
		$part = new ObjectEntity();
		$mapper = $this->partMapper($part);
		$this->openRegister->method('getMapper')->willReturn($mapper);
		$in = new Mapping();
		$out = new Mapping();
		$this->mappings->method('getMapping')->willReturnMap([['map-in', $in], ['map-out', $out]]);
		$this->mappings->expects(self::exactly(2))->method('executeMapping')->willReturnCallback(
			function (Mapping $mapping, array $input) use ($in, $out): array {
				if ($mapping === $in) {
					self::assertSame(['n' => 2, 'uuid' => 'p-2', 'payload' => 'abc'], $input);
					return ['order' => 2, 'id' => 'p-2', 'data' => 'abc'];
				}

				self::assertSame($out, $mapping);
				self::assertSame(['order' => 2, 'id' => 'p-2', 'data' => 'abc', 'successful' => false], $input);
				return ['written' => false];
			}
		);
		$this->storage->expects(self::once())->method('writePart')->with(2, 'p-2', 'abc')->willReturn(false);

		$result = $this->rules()->uploadPart(
			['mappingId' => 'map-in', 'mappingOutId' => 'map-out'],
			['n' => 2, 'uuid' => 'p-2', 'payload' => 'abc'],
			'p-2'
		);

		self::assertSame(['n' => 2, 'uuid' => 'p-2', 'payload' => 'abc', 'body' => ['written' => false]], $result);
		self::assertSame(['written' => false], $part->getObject());
	}//end testMappingsInAndOutShapeTheWrittenPart()
}//end class

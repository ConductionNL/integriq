<?php

/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\SavedObjectSchema;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The object a save is about, refusing that save, and whether it is in a given register and schema.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
 */
#[CoversClass(SavedObjectSchema::class)]
final class SavedObjectSchemaTest extends TestCase {

	/**
	 * Something that answers a slug, as a register or schema does.
	 *
	 * @param string $slug The slug.
	 *
	 * @return object
	 */
	private static function slugged(string $slug): object {
		return new class($slug) {
			/**
			 * @param string $slug The slug.
			 */
			public function __construct(private readonly string $slug) {
			}

			/**
			 * @return string
			 */
			public function getSlug(): string {
				return $this->slug;
			}
		};
	}//end slugged()

	/**
	 * The helper over mappers that resolve register 1 and schema 2, or throw when `$fail` is set.
	 *
	 * @param bool $fail Whether the register lookup throws.
	 *
	 * @return SavedObjectSchema
	 */
	private function helper(bool $fail = false): SavedObjectSchema {
		$registers = $this->createStub(type: RegisterMapper::class);
		if ($fail === true) {
			$registers->method('find')->willThrowException(new RuntimeException('gone'));
		} else {
			$registers->method('find')->willReturn(self::slugged(slug: 'publication'));
		}

		$schemas = $this->createStub(type: SchemaMapper::class);
		$schemas->method('find')->willReturn(self::slugged(slug: 'governance-body'));
		return new SavedObjectSchema(registerMapper: $registers, schemaMapper: $schemas, logger: new NullLogger());
	}//end helper()

	/**
	 * An object in register 1 and schema 2.
	 *
	 * @return ObjectEntity
	 */
	private static function object(): ObjectEntity {
		$object = new ObjectEntity();
		$object->setRegister('1');
		$object->setSchema('2');
		return $object;
	}//end object()

	/**
	 * A create event gives its object, an update its new object, anything else none.
	 *
	 * @return void
	 */
	public function testSavedByReadsTheObjectBeingSaved(): void {
		$created = self::object();
		$updated = self::object();
		$helper  = $this->helper();

		self::assertSame(expected: $created, actual: $helper->savedBy(event: new ObjectCreatingEvent($created)));
		self::assertSame(expected: $updated, actual: $helper->savedBy(event: new ObjectUpdatingEvent($updated, self::object())));
		self::assertNull(actual: $helper->savedBy(event: new Event()));
	}//end testSavedByReadsTheObjectBeingSaved()

	/**
	 * Refusing a save sets the errors and stops the event, for a create and an update alike.
	 *
	 * @return void
	 */
	public function testRefuseStopsTheSaveWithItsErrors(): void {
		$errors = ['organisation' => 'No national identifier is bound to this body.'];
		$create = new ObjectCreatingEvent(self::object());
		$update = new ObjectUpdatingEvent(self::object());

		$this->helper()->refuse(event: $create, errors: $errors);
		$this->helper()->refuse(event: $update, errors: $errors);

		self::assertSame(expected: $errors, actual: $create->getErrors());
		self::assertTrue(condition: $create->isPropagationStopped());
		self::assertSame(expected: $errors, actual: $update->getErrors());
		self::assertTrue(condition: $update->isPropagationStopped());
	}//end testRefuseStopsTheSaveWithItsErrors()

	/**
	 * An event that is not a save is left alone.
	 *
	 * @return void
	 */
	public function testRefuseLeavesAnotherEventAlone(): void {
		$event = new Event();
		$this->helper()->refuse(event: $event, errors: ['x' => 'y']);
		self::assertFalse(condition: $event->isPropagationStopped());
	}//end testRefuseLeavesAnotherEventAlone()

	/**
	 * The object is in a register and schema only when both slugs match.
	 *
	 * @return void
	 */
	public function testIsInMatchesBothSlugs(): void {
		$helper = $this->helper();

		self::assertTrue(condition: $helper->isIn(object: self::object(), register: 'publication', schema: 'governance-body'));
		self::assertFalse(condition: $helper->isIn(object: self::object(), register: 'publication', schema: 'document'));
		self::assertFalse(condition: $helper->isIn(object: self::object(), register: 'archive', schema: 'governance-body'));
	}//end testIsInMatchesBothSlugs()

	/**
	 * A register or schema that cannot be resolved means the object is not in it.
	 *
	 * @return void
	 */
	public function testIsInIsFalseWhenTheLookupFails(): void {
		self::assertFalse(condition: $this->helper(fail: true)->isIn(object: self::object(), register: 'publication', schema: 'governance-body'));
	}//end testIsInIsFalseWhenTheLookupFails()
}//end class

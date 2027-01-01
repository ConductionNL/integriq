<?php

/**
 * Tests for the entity-fields reader the configuration handlers share.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\ConfigurationHandlers;

use JsonSerializable;
use OCA\Integriq\Service\ConfigurationHandlers\ReadsEntityFields;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\TestCase;

/**
 * An OpenRegister object reads from getObject(), any other entity from jsonSerialize().
 */
final class ReadsEntityFieldsTest extends TestCase {

	/**
	 * Read the fields of an entity through the trait.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return array The fields.
	 */
	private function read(Entity $entity): array {
		$reader = new class () {
			use ReadsEntityFields;

			/**
			 * Expose the trait's method.
			 *
			 * @param Entity $entity The entity.
			 *
			 * @return array The fields.
			 */
			public function run(Entity $entity): array {
				return $this->entityFields(entity: $entity);
			}
		};

		return $reader->run($entity);
	}//end read()

	/**
	 * An OpenRegister object gives its object data, not its serialised form.
	 *
	 * @return void
	 */
	public function testObjectEntityReadsItsObjectData(): void {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->expects($this->once())->method('getObject')->willReturn(['name' => 'from object']);
		$entity->expects($this->never())->method('jsonSerialize');

		$this->assertSame(['name' => 'from object'], $this->read($entity));
	}//end testObjectEntityReadsItsObjectData()

	/**
	 * Any other entity gives its serialised form.
	 *
	 * @return void
	 */
	public function testPlainEntityReadsItsSerialisedForm(): void {
		$entity = new class () extends Entity implements JsonSerializable {

			/**
			 * The serialised form.
			 *
			 * @return array<string, string>
			 */
			public function jsonSerialize(): array {
				return ['name' => 'serialised'];
			}
		};

		$this->assertSame(['name' => 'serialised'], $this->read($entity));
	}//end testPlainEntityReadsItsSerialisedForm()
}//end class

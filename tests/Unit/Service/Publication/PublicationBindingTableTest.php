<?php

/**
 * Tests for PublicationBindingTable.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\PublicationBindingTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Which row a request matches, and how the rows are read.
 */
#[CoversClass(\OCA\Integriq\Service\Publication\PublicationBindingTable::class)]
#[CoversClass(\OCA\Integriq\Service\Publication\EngineObjectReader::class)]
class PublicationBindingTableTest extends TestCase {
	use PublicationBindingWorld;

	/**
	 * A row naming the schema answers that schema; another schema gets nothing.
	 *
	 * @return void
	 */
	public function testASchemaBindingAnswersItsSchemaOnly(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'b-1',
			data: ['objectSchema' => 'decision', 'category' => 'besluiten', 'label' => 'Besluiten']
		);

		$this->assertSame(expected: 'b-1', actual: $this->table()->categoryFor(schema: 'decision', object: [])['id']);
		$this->assertNull(actual: $this->table()->categoryFor(schema: 'motion', object: []));
	}//end testASchemaBindingAnswersItsSchemaOnly()

	/**
	 * A discriminator row wins over the schema row, and only on its value.
	 *
	 * @return void
	 */
	public function testADiscriminatorBindingWinsOnItsValue(): void {
		$this->store(schema: PublicationBindingTable::SCHEMA_CATEGORY, uuid: 'plain', data: ['objectSchema' => 'document', 'category' => 'overig']);
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'agenda',
			data: ['objectSchema' => 'document', 'discriminatorField' => 'documentType', 'discriminatorValue' => 'agenda', 'category' => 'vergaderstukken']
		);
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'anywhere',
			data: ['discriminatorField' => 'kind', 'discriminatorValue' => 'advice', 'category' => 'adviezen']
		);

		$table = $this->table();
		$this->assertSame(expected: 'agenda', actual: $table->categoryFor(schema: 'document', object: ['documentType' => 'agenda'])['id']);
		$this->assertSame(expected: 'plain', actual: $table->categoryFor(schema: 'document', object: ['documentType' => 'minutes'])['id']);
		$this->assertSame(expected: 'anywhere', actual: $table->categoryFor(schema: 'note', object: ['kind' => 'advice'])['id']);
		$this->assertNull(actual: $table->categoryFor(schema: 'note', object: ['kind' => 'memo']));
	}//end testADiscriminatorBindingWinsOnItsValue()

	/**
	 * Inactive rows are never answered.
	 *
	 * @return void
	 */
	public function testAnInactiveRowIsIgnored(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_CATEGORY,
			uuid: 'off',
			data: ['objectSchema' => 'decision', 'category' => 'besluiten', 'isActive' => false]
		);
		$this->store(
			schema: PublicationBindingTable::SCHEMA_IDENTIFIER,
			uuid: 'off-body',
			data: ['body' => 'council', 'identifier' => 'gm0000', 'isActive' => false]
		);

		$this->assertNull(actual: $this->table()->categoryFor(schema: 'decision', object: []));
		$this->assertNull(actual: $this->table()->identifierFor(body: 'council'));
	}//end testAnInactiveRowIsIgnored()

	/**
	 * A body answers its own active row; an empty body asks nothing.
	 *
	 * @return void
	 */
	public function testABodyAnswersItsIdentifier(): void {
		$this->store(
			schema: PublicationBindingTable::SCHEMA_IDENTIFIER,
			uuid: 'id-1',
			data: ['body' => 'council', 'identifier' => 'gm0000', 'label' => 'Gemeenteraad']
		);

		$table = $this->table();
		$this->assertSame(expected: 'gm0000', actual: $table->identifierFor(body: ' council ')['identifier']);
		$this->assertNull(actual: $table->identifierFor(body: 'executive'));
		$this->assertNull(actual: $table->identifierFor(body: ''));
	}//end testABodyAnswersItsIdentifier()

	/**
	 * The rows are read unscoped from the integriq register, per schema.
	 *
	 * @return void
	 */
	public function testTheRowsAreAnEngineRead(): void {
		$this->table()->activeRows(schema: PublicationBindingTable::SCHEMA_IDENTIFIER);

		$this->assertCount(expectedCount: 1, haystack: $this->reads);
		$this->assertSame(
			expected: ['register' => 'integriq', 'schema' => 'organisation_identifier_binding'],
			actual: $this->reads[0]['config']['filters']
		);
		$this->assertFalse(condition: $this->reads[0]['_rbac']);
		$this->assertFalse(condition: $this->reads[0]['_multitenancy']);
	}//end testTheRowsAreAnEngineRead()
}//end class

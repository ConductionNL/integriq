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
use PHPUnit\Framework\TestCase;

/**
 * Which row a request matches, and how the rows are read.
 *
 * @covers \OCA\Integriq\Service\Publication\PublicationBindingTable
 */
class PublicationBindingTableTest extends TestCase {
	use PublicationBindingWorld;

	/**
	 * A row naming the schema answers that schema; another schema gets nothing.
	 *
	 * @return void
	 */
	public function testASchemaBindingAnswersItsSchemaOnly(): void {
		$this->store(PublicationBindingTable::SCHEMA_CATEGORY, 'b-1', ['objectSchema' => 'decision', 'category' => 'besluiten', 'label' => 'Besluiten']);

		$this->assertSame('b-1', $this->table()->categoryFor(schema: 'decision', object: [])['id']);
		$this->assertNull($this->table()->categoryFor(schema: 'motion', object: []));
	}//end testASchemaBindingAnswersItsSchemaOnly()

	/**
	 * A discriminator row wins over the schema row, and only on its value.
	 *
	 * @return void
	 */
	public function testADiscriminatorBindingWinsOnItsValue(): void {
		$this->store(PublicationBindingTable::SCHEMA_CATEGORY, 'plain', ['objectSchema' => 'document', 'category' => 'overig']);
		$this->store(
			PublicationBindingTable::SCHEMA_CATEGORY,
			'agenda',
			['objectSchema' => 'document', 'discriminatorField' => 'documentType', 'discriminatorValue' => 'agenda', 'category' => 'vergaderstukken']
		);
		$this->store(
			PublicationBindingTable::SCHEMA_CATEGORY,
			'anywhere',
			['discriminatorField' => 'kind', 'discriminatorValue' => 'advice', 'category' => 'adviezen']
		);

		$table = $this->table();
		$this->assertSame('agenda', $table->categoryFor(schema: 'document', object: ['documentType' => 'agenda'])['id']);
		$this->assertSame('plain', $table->categoryFor(schema: 'document', object: ['documentType' => 'minutes'])['id']);
		$this->assertSame('anywhere', $table->categoryFor(schema: 'note', object: ['kind' => 'advice'])['id']);
		$this->assertNull($table->categoryFor(schema: 'note', object: ['kind' => 'memo']));
	}//end testADiscriminatorBindingWinsOnItsValue()

	/**
	 * Inactive rows are never answered.
	 *
	 * @return void
	 */
	public function testAnInactiveRowIsIgnored(): void {
		$this->store(PublicationBindingTable::SCHEMA_CATEGORY, 'off', ['objectSchema' => 'decision', 'category' => 'besluiten', 'isActive' => false]);
		$this->store(PublicationBindingTable::SCHEMA_IDENTIFIER, 'off-body', ['body' => 'council', 'identifier' => 'gm0000', 'isActive' => false]);

		$this->assertNull($this->table()->categoryFor(schema: 'decision', object: []));
		$this->assertNull($this->table()->identifierFor(body: 'council'));
	}//end testAnInactiveRowIsIgnored()

	/**
	 * A body answers its own active row; an empty body asks nothing.
	 *
	 * @return void
	 */
	public function testABodyAnswersItsIdentifier(): void {
		$this->store(PublicationBindingTable::SCHEMA_IDENTIFIER, 'id-1', ['body' => 'council', 'identifier' => 'gm0000', 'label' => 'Gemeenteraad']);

		$table = $this->table();
		$this->assertSame('gm0000', $table->identifierFor(body: ' council ')['identifier']);
		$this->assertNull($table->identifierFor(body: 'executive'));
		$this->assertNull($table->identifierFor(body: ''));
	}//end testABodyAnswersItsIdentifier()

	/**
	 * The rows are read unscoped from the integriq register, per schema.
	 *
	 * @return void
	 */
	public function testTheRowsAreAnEngineRead(): void {
		$this->table()->activeRows(schema: PublicationBindingTable::SCHEMA_IDENTIFIER);

		$this->assertCount(1, $this->reads);
		$this->assertSame(['register' => 'integriq', 'schema' => 'organisation_identifier_binding'], $this->reads[0]['config']['filters']);
		$this->assertFalse($this->reads[0]['_rbac']);
		$this->assertFalse($this->reads[0]['_multitenancy']);
	}//end testTheRowsAreAnEngineRead()
}//end class

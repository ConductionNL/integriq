<?php

/**
 * Tests for MigrationSubject, which names the entity a migration generator was handed.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\MigrationSubject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The fallback order uuid, slug, reference, id decides what a generated flow records.
 */
#[CoversClass(MigrationSubject::class)]
class MigrationSubjectTest extends TestCase {

	/**
	 * The subject under test.
	 *
	 * @var MigrationSubject
	 */
	private MigrationSubject $subject;

	/**
	 * Build a fresh subject.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->subject = new MigrationSubject();
	}//end setUp()

	/**
	 * Every identifier comes back in the order uuid, slug, reference, id.
	 *
	 * @return void
	 */
	public function testIdentifiersFollowTheFallbackOrder(): void {
		$entity = ['id' => 7, 'reference' => 'ref', 'slug' => 'slug', 'uuid' => 'abc'];

		$this->assertSame(['abc', 'slug', 'ref', '7'], $this->subject->identifiersOf(entity: $entity));
	}//end testIdentifiersFollowTheFallbackOrder()

	/**
	 * Empty, whitespace, null and non-scalar values are skipped, not returned.
	 *
	 * @return void
	 */
	public function testIdentifiersSkipEmptyAndNonScalarValues(): void {
		$entity = ['uuid' => null, 'slug' => '   ', 'reference' => ['x'], 'id' => ' 12 '];

		$this->assertSame(['12'], $this->subject->identifiersOf(entity: $entity));
		$this->assertSame([], $this->subject->identifiersOf(entity: []));
	}//end testIdentifiersSkipEmptyAndNonScalarValues()

	/**
	 * The reference is the first identifier, or empty when there is none.
	 *
	 * @return void
	 */
	public function testReferenceIsTheMostDurableIdentifier(): void {
		$this->assertSame('slug', $this->subject->referenceOf(entity: ['uuid' => '', 'slug' => 'slug', 'id' => 3]));
		$this->assertSame('', $this->subject->referenceOf(entity: ['name' => 'Only a name']));
	}//end testReferenceIsTheMostDurableIdentifier()

	/**
	 * The label is the trimmed name, else the reference, else empty.
	 *
	 * @return void
	 */
	public function testLabelPrefersTheNameAndFallsBackToTheReference(): void {
		$this->assertSame('Nightly sync', $this->subject->labelOf(entity: ['name' => ' Nightly sync ', 'uuid' => 'abc']));
		$this->assertSame('abc', $this->subject->labelOf(entity: ['name' => '  ', 'uuid' => 'abc']));
		$this->assertSame('', $this->subject->labelOf(entity: []));
	}//end testLabelPrefersTheNameAndFallsBackToTheReference()
}//end class

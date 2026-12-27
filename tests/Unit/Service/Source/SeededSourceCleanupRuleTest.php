<?php

/**
 * Unit tests for SeededSourceCleanupRule.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Source
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Source;

use OCA\Integriq\Service\Source\SeededSourceCleanupRule;
use PHPUnit\Framework\TestCase;

/**
 * Only an untouched seeded source is removable; every condition of design D3 keeps it otherwise.
 */
class SeededSourceCleanupRuleTest extends TestCase {

	/**
	 * A seeded Udemy source nobody enabled, called, edited or referenced.
	 *
	 * @return array<string,mixed>
	 */
	private function udemy(): array {
		return [
			'id'        => 'u-1',
			'uuid'      => '0b7e-udemy',
			'slug'      => 'udemy',
			'isEnabled' => false,
			'created'   => '2026-11-01T10:00:00+00:00',
			'updated'   => '2026-11-01T10:00:00+00:00',
		];
	}//end udemy()

	/**
	 * The rule with udemy and xential seeded and the given references.
	 *
	 * @param list<string> $references The referenced ids, uuids and slugs.
	 *
	 * @return SeededSourceCleanupRule
	 */
	private function rule(array $references = []): SeededSourceCleanupRule {
		return new SeededSourceCleanupRule(seededSlugs: ['udemy', 'xential'], references: $references);
	}//end rule()

	/**
	 * An untouched seeded source may be removed.
	 *
	 * @return void
	 */
	public function testAnUntouchedSeededSourceIsRemovable(): void {
		$this->assertNull(actual: $this->rule()->keepReason(source: $this->udemy(), wasCalled: false));
	}//end testAnUntouchedSeededSourceIsRemovable()

	/**
	 * A source no fragment seeded stays, also when it is otherwise untouched.
	 *
	 * @return void
	 */
	public function testASourceNobodySeededStays(): void {
		$source = array_merge($this->udemy(), ['slug' => 'my-own-api']);

		$this->assertSame(expected: 'not seeded', actual: $this->rule()->keepReason(source: $source, wasCalled: false));
	}//end testASourceNobodySeededStays()

	/**
	 * An enabled source stays, and so does one without an enabled flag.
	 *
	 * @return void
	 */
	public function testAnEnabledOrUnknownSourceStays(): void {
		$enabled = array_merge($this->udemy(), ['isEnabled' => true]);
		$unknown = $this->udemy();
		unset($unknown['isEnabled']);

		$this->assertSame(expected: 'enabled', actual: $this->rule()->keepReason(source: $enabled, wasCalled: false));
		$this->assertSame(expected: 'enabled', actual: $this->rule()->keepReason(source: $unknown, wasCalled: false));
	}//end testAnEnabledOrUnknownSourceStays()

	/**
	 * A source with a call log entry stays.
	 *
	 * @return void
	 */
	public function testACalledSourceStays(): void {
		$this->assertSame(expected: 'called', actual: $this->rule()->keepReason(source: $this->udemy(), wasCalled: true));
	}//end testACalledSourceStays()

	/**
	 * A source saved after seeding stays, and so does one without timestamps.
	 *
	 * @return void
	 */
	public function testAnEditedOrUndatedSourceStays(): void {
		$edited  = array_merge($this->udemy(), ['updated' => '2026-12-01T09:00:00+00:00']);
		$undated = $this->udemy();
		unset($undated['created'], $undated['updated']);

		$this->assertSame(expected: 'edited', actual: $this->rule()->keepReason(source: $edited, wasCalled: false));
		$this->assertSame(expected: 'edited', actual: $this->rule()->keepReason(source: $undated, wasCalled: false));
	}//end testAnEditedOrUndatedSourceStays()

	/**
	 * Timestamps in the object's @self block count as well.
	 *
	 * @return void
	 */
	public function testSelfTimestampsAreRead(): void {
		$source = $this->udemy();
		unset($source['created'], $source['updated']);
		$source['@self'] = ['created' => '2026-11-01', 'updated' => '2026-11-01'];

		$this->assertNull(actual: $this->rule()->keepReason(source: $source, wasCalled: false));
	}//end testSelfTimestampsAreRead()

	/**
	 * A source a synchronization names by id, uuid or slug stays.
	 *
	 * @return void
	 */
	public function testAReferencedSourceStays(): void {
		foreach (['u-1', '0b7e-udemy', 'udemy'] as $reference) {
			$this->assertSame(expected: 'referenced', actual: $this->rule(references: [$reference])->keepReason(source: $this->udemy(), wasCalled: false));
		}

		$this->assertNull(actual: $this->rule(references: ['xential'])->keepReason(source: $this->udemy(), wasCalled: false));
	}//end testAReferencedSourceStays()
}//end class

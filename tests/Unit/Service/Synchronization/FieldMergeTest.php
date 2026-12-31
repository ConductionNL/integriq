<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use InvalidArgumentException;
use OCA\Integriq\Service\Synchronization\FieldMerge;
use PHPUnit\Framework\TestCase;

/**
 * The three-way field merge.
 */
final class FieldMergeTest extends TestCase {

	/**
	 * The values of one title on both sides.
	 *
	 * @param mixed $source The source title.
	 * @param mixed $target The target title.
	 *
	 * @return array{source: array, target: array}
	 */
	private static function titles(mixed $source, mixed $target): array {
		return ['source' => ['title' => $source], 'target' => ['title' => $target]];
	}//end titles()

	/**
	 * One side changed: that side wins, both ways.
	 *
	 * @return void
	 */
	public function testTheSideThatChangedWins(): void {
		$synced = ['title' => FieldMerge::hash(value: 'Old')];
		$merge  = new FieldMerge();

		$this->assertSame(
			['action' => FieldMerge::TO_TARGET, 'value' => 'New', 'conflict' => null],
			$merge->merge(synced: $synced, values: self::titles(source: 'New', target: 'Old'), times: [])['title']
		);
		$this->assertSame(
			['action' => FieldMerge::TO_SOURCE, 'value' => 'Edited', 'conflict' => null],
			$merge->merge(synced: $synced, values: self::titles(source: 'Old', target: 'Edited'), times: [])['title']
		);
		$this->assertSame(
			['action' => FieldMerge::UNCHANGED, 'value' => 'Old', 'conflict' => null],
			$merge->merge(synced: $synced, values: self::titles(source: 'Old', target: 'Old'), times: [])['title']
		);
	}//end testTheSideThatChangedWins()

	/**
	 * The spec scenario: the case title changed at 10:00 and the issue title at 10:05; the issue wins, audited.
	 *
	 * @return void
	 */
	public function testBothChangedTheLaterWins(): void {
		$decision = (new FieldMerge())->merge(
			synced: ['title' => FieldMerge::hash(value: 'Old')],
			values: self::titles(source: 'Issue title', target: 'Case title'),
			times: ['source' => '2026-12-21T10:05:00+01:00', 'target' => '2026-12-21T10:00:00+01:00']
		)['title'];

		$this->assertSame(FieldMerge::TO_TARGET, $decision['action']);
		$this->assertSame('Issue title', $decision['value']);
		$this->assertSame('sync.conflict', $decision['conflict']['type']);
		$this->assertSame(['value' => 'Case title', 'at' => '2026-12-21T10:00:00+01:00'], $decision['conflict']['target']);
		$this->assertSame(['value' => 'Issue title', 'at' => '2026-12-21T10:05:00+01:00'], $decision['conflict']['source']);
		$this->assertSame('target', $decision['conflict']['lost']);

		$later = (new FieldMerge())->merge(
			synced: ['title' => FieldMerge::hash(value: 'Old')],
			values: self::titles(source: 'Issue title', target: 'Case title'),
			times: ['source' => 100, 'target' => 200]
		)['title'];
		$this->assertSame([FieldMerge::TO_SOURCE, 'Case title', 'source'], [$later['action'], $later['value'], $later['conflict']['lost']]);
	}//end testBothChangedTheLaterWins()

	/**
	 * Both changed to the same value is an echo: nothing to write, no conflict.
	 *
	 * @return void
	 */
	public function testAnEchoIsSkipped(): void {
		$decision = (new FieldMerge())->merge(synced: ['title' => FieldMerge::hash(value: 'Old')], values: self::titles(source: 'Same', target: 'Same'), times: [])['title'];

		$this->assertSame(['action' => FieldMerge::UNCHANGED, 'value' => 'Same', 'conflict' => null], $decision);
	}//end testAnEchoIsSkipped()

	/**
	 * A field never synced counts as changed where it has a value.
	 *
	 * @return void
	 */
	public function testAFieldNeverSynced(): void {
		$this->assertSame(FieldMerge::TO_SOURCE, (new FieldMerge())->merge(synced: [], values: self::titles(source: null, target: 'v1'), times: [])['title']['action']);
		$this->assertSame(FieldMerge::UNCHANGED, (new FieldMerge())->merge(synced: [], values: self::titles(source: null, target: null), times: [])['title']['action']);
	}//end testAFieldNeverSynced()

	/**
	 * A one-way direction keeps a write to the other side as unchanged, conflict included.
	 *
	 * @return void
	 */
	public function testADirectionLimitsTheWrites(): void {
		$synced = ['title' => FieldMerge::hash(value: 'Old')];
		$merge  = new FieldMerge();

		$this->assertSame(
			['action' => FieldMerge::UNCHANGED, 'value' => 'Edited', 'conflict' => null],
			$merge->merge(synced: $synced, values: self::titles(source: 'Old', target: 'Edited'), times: [], direction: FieldMerge::TO_TARGET)['title']
		);
		$this->assertSame(
			['action' => FieldMerge::UNCHANGED, 'value' => 'New', 'conflict' => null],
			$merge->merge(synced: $synced, values: self::titles(source: 'New', target: 'Old'), times: [], direction: FieldMerge::TO_SOURCE)['title']
		);

		$conflict = $merge->merge(synced: $synced, values: self::titles(source: 'S', target: 'T'), times: ['source' => 1, 'target' => 2], direction: FieldMerge::TO_TARGET)['title'];
		$this->assertSame(FieldMerge::UNCHANGED, $conflict['action']);
		$this->assertSame('source', $conflict['conflict']['lost']);
	}//end testADirectionLimitsTheWrites()

	/**
	 * An unknown direction is refused.
	 *
	 * @return void
	 */
	public function testAnUnknownDirectionIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		(new FieldMerge())->merge(synced: [], values: self::titles(source: 1, target: 1), times: [], direction: 'sideways');
	}//end testAnUnknownDirectionIsRefused()
}//end class

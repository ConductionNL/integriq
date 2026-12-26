<?php

/**
 * Unit tests for SloTreePosition
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Adapters\Slo
 *
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\Slo;

use OCA\Integriq\Adapters\Slo\SloTreePosition;
use PHPUnit\Framework\TestCase;

/**
 * Walking one level down a tree of the SLO adapter.
 */
class SloTreePositionTest extends TestCase {

	public function testChildrenAreOneLevelDeeperUnderTheGivenParent(): void {
		$root = new SloTreePosition(parentUuid: null, depth: 0);

		$child = $root->childrenOf('uuid-1');

		$this->assertSame('uuid-1', $child->parentUuid);
		$this->assertSame(1, $child->depth);
		$this->assertSame(2, $child->childrenOf('uuid-2')->depth);
	}

	public function testWalkingDownLeavesTheOriginalPositionUnchanged(): void {
		$root = new SloTreePosition(parentUuid: null, depth: 0);
		$root->childrenOf('uuid-1');

		$this->assertNull($root->parentUuid);
		$this->assertSame(0, $root->depth);
	}
}

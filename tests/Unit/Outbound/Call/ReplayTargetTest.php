<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Call;

use OCA\Integriq\Outbound\Call\ReplayTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * ReplayTarget names the logged call to replay, who replays it, and under which mapping version.
 */
#[CoversClass(\OCA\Integriq\Outbound\Call\ReplayTarget::class)]
final class ReplayTargetTest extends TestCase {

	/**
	 * Every part of the target comes back as it was given.
	 *
	 * @return void
	 */
	public function testItKeepsEveryPartOfTheTargetAsGiven(): void {
		$target = new ReplayTarget(uuid: 'call-1', actorUid: 'anna', mappingVersion: 3, target: 'crm');

		$this->assertSame('call-1', $target->uuid);
		$this->assertSame('anna', $target->actorUid);
		$this->assertSame(3, $target->mappingVersion);
		$this->assertSame('crm', $target->target);
	}//end testItKeepsEveryPartOfTheTargetAsGiven()

	/**
	 * The mapping version is kept in whatever form the call was logged with, including none.
	 *
	 * @return void
	 */
	public function testTheMappingVersionKeepsItsOwnTypeIncludingNone(): void {
		$text = new ReplayTarget(uuid: 'call-1', actorUid: 'anna', mappingVersion: '1.2.0', target: 'crm');
		$none = new ReplayTarget(uuid: 'call-2', actorUid: 'anna', mappingVersion: null, target: 'crm');

		$this->assertSame('1.2.0', $text->mappingVersion);
		$this->assertNull($none->mappingVersion);
	}//end testTheMappingVersionKeepsItsOwnTypeIncludingNone()

	/**
	 * The target cannot be changed once a replay has started.
	 *
	 * @return void
	 */
	public function testEveryPartIsReadOnly(): void {
		foreach (['uuid', 'actorUid', 'mappingVersion', 'target'] as $name) {
			$this->assertTrue((new ReflectionProperty(ReplayTarget::class, $name))->isReadOnly(), $name);
		}
	}//end testEveryPartIsReadOnly()
}//end class

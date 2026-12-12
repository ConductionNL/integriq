<?php

/**
 * Unit tests for InlineSecretSourceRun: the per-object state of one migration run.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V. <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\InlineSecretSourceRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Tests for the per-object run state.
 */
#[CoversClass(InlineSecretSourceRun::class)]
class InlineSecretSourceRunTest extends TestCase {

	/**
	 * The broker and uuid are kept as given; the mutable state starts empty.
	 *
	 * @return void
	 */
	public function testARunKeepsItsBrokerAndUuidAndStartsEmpty(): void {
		$broker = new stdClass();

		$run = new InlineSecretSourceRun(broker: $broker, uuid: 'src-1');

		$this->assertSame($broker, $run->broker);
		$this->assertSame('src-1', $run->uuid);
		$this->assertSame([], $run->working);
		$this->assertSame('', $run->name);
		$this->assertSame('', $run->organisation);
		$this->assertSame('', $run->owner);
	}//end testARunKeepsItsBrokerAndUuidAndStartsEmpty()

	/**
	 * The working copy is writable while the identity stays read-only.
	 *
	 * @return void
	 */
	public function testTheIdentityIsReadOnly(): void {
		$run = new InlineSecretSourceRun(broker: new stdClass(), uuid: 'src-1');
		$run->working = ['apikey' => null];

		$this->assertSame(['apikey' => null], $run->working);
		$this->expectException(\Error::class);
		$run->uuid = 'other';
	}//end testTheIdentityIsReadOnly()
}//end class

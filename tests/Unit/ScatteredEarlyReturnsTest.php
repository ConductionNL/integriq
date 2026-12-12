<?php

/**
 * Unit tests for small early returns in classes whose other paths are tested elsewhere.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit;

use OCA\Integriq\Controller\CloudEventReceiverController;
use OCA\Integriq\EventListener\SourceRequestedListener;
use OCA\Integriq\Service\CardfeedSyncService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Early returns that need no collaborators.
 */
#[CoversClass(SourceRequestedListener::class)]
#[CoversClass(CardfeedSyncService::class)]
#[CoversClass(CloudEventReceiverController::class)]
class ScatteredEarlyReturnsTest extends TestCase {

	/**
	 * Call a non-public method on an instance built without its constructor.
	 *
	 * @param string $class  The class.
	 * @param string $method The method.
	 * @param array  $args   The arguments.
	 *
	 * @return mixed
	 */
	private static function invoke(string $class, string $method, array $args = []): mixed {
		$reflection = new ReflectionMethod($class, $method);
		$instance = null;
		if ($reflection->isStatic() === false) {
			$instance = (new ReflectionClass($class))->newInstanceWithoutConstructor();
		}

		return $reflection->invokeArgs($instance, $args);
	}//end invoke()

	/**
	 * No authorization hashes to empty; a value hashes to its sha256.
	 *
	 * @return void
	 */
	public function testAuthorizationHash(): void {
		$this->assertSame('', self::invoke(SourceRequestedListener::class, 'authorizationHash', ['']));
		$this->assertSame(hash('sha256', 'Bearer x'), self::invoke(SourceRequestedListener::class, 'authorizationHash', ['Bearer x']));
	}//end testAuthorizationHash()

	/**
	 * An empty source slug finds no account without a read.
	 *
	 * @return void
	 */
	public function testAnEmptySourceSlugFindsNoAccount(): void {
		// The instance has no object service: a read would fail, so null proves none happened.
		$this->assertNull(self::invoke(CardfeedSyncService::class, 'findAccountBySourceSlug', ['']));
	}//end testAnEmptySourceSlugFindsNoAccount()

	/**
	 * Outside a web request the raw body is empty.
	 *
	 * @return void
	 */
	public function testTheRawBodyOutsideARequestIsEmpty(): void {
		$this->assertSame('', self::invoke(CloudEventReceiverController::class, 'getRawContent'));
	}//end testTheRawBodyOutsideARequestIsEmpty()
}//end class

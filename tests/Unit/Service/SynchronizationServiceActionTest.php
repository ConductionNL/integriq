<?php

/**
 * SynchronizationService::actionFor and synchronizationOfContract: the dispatch inputs of updateTarget.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SynchronizationService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pins how updateTarget picks its action and its synchronization.
 */
class SynchronizationServiceActionTest extends TestCase
{
	/**
	 * Invoke a private method on a service built without its constructor.
	 *
	 * @param string $name The method.
	 * @param array  $args The arguments.
	 *
	 * @return mixed
	 */
	private function call(string $name, array $args): mixed {
		$service = (new ReflectionClass(SynchronizationService::class))->newInstanceWithoutConstructor();

		return (new ReflectionMethod(SynchronizationService::class, $name))->invokeArgs($service, $args);
	}//end call()

	/**
	 * A delete mutation always deletes; any other mutation keeps the requested action.
	 *
	 * @return void
	 */
	public function testADeleteMutationAlwaysDeletes(): void {
		$this->assertSame('delete', $this->call('actionFor', ['delete', 'save']));
		$this->assertSame('delete', $this->call('actionFor', ['delete', null]));
		$this->assertSame('save', $this->call('actionFor', [null, 'save']));
		$this->assertSame('save', $this->call('actionFor', ['update', 'save']));
		$this->assertNull($this->call('actionFor', [null, null]));
	}//end testADeleteMutationAlwaysDeletes()

	/**
	 * A synchronization the caller holds is used as it is, without a lookup.
	 *
	 * @return void
	 */
	public function testAHeldSynchronizationIsUsedAsItIs(): void {
		$held = ['id' => 's1', 'targetType' => 'api'];

		$this->assertSame($held, $this->call('synchronizationOfContract', [['synchronizationId' => 'other'], $held]));
	}//end testAHeldSynchronizationIsUsedAsItIs()
}//end class

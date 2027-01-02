<?php

/**
 * Unit tests for ContractIdentity.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-contract-is-upserted-on-its-own-identity-req-025
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ContractIdentity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which identity an object carries into an upsert.
 */
#[CoversClass(ContractIdentity::class)]
final class ContractIdentityTest extends TestCase {

	/**
	 * Objects whose identity the upsert may use, with that identity.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function identifiedObjects(): array {
		return [
			'uuid wins over id'            => [['uuid' => 'u-1', 'id' => 'i-1'], 'u-1'],
			'uuid alone'                   => [['uuid' => 'u-2'], 'u-2'],
			'non-numeric id without uuid'  => [['id' => 'contract-7'], 'contract-7'],
			'empty uuid falls back to id'  => [['uuid' => '', 'id' => 'i-3'], 'i-3'],
			'null uuid falls back to id'   => [['uuid' => null, 'id' => 'i-4'], 'i-4'],
			'numeric-looking uuid is kept' => [['uuid' => '123'], '123'],
		];
	}//end identifiedObjects()

	/**
	 * Objects the upsert must treat as new, because they name no usable identity.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function anonymousObjects(): array {
		return [
			'empty object'              => [[]],
			'numeric string id'         => [['id' => '42']],
			'integer id'                => [['id' => 42]],
			'float id'                  => [['id' => 1.5]],
			'empty id'                  => [['id' => '']],
			'null id'                   => [['id' => null]],
			'empty uuid and no id'      => [['uuid' => '']],
			'empty uuid, numeric id'    => [['uuid' => '', 'id' => 9]],
		];
	}//end anonymousObjects()

	/**
	 * An object with a usable uuid or id is upserted under that identity.
	 *
	 * @param array<string, mixed> $object   The object.
	 * @param string               $expected The identity expected.
	 *
	 * @return void
	 */
	#[DataProvider('identifiedObjects')]
	public function testForUpsertReturnsTheIdentityTheObjectCarries(array $object, string $expected): void {
		$this->assertSame(expected: $expected, actual: ContractIdentity::forUpsert($object));
	}//end testForUpsertReturnsTheIdentityTheObjectCarries()

	/**
	 * A database row id or an absent id is never an upsert identity.
	 *
	 * @param array<string, mixed> $object The object.
	 *
	 * @return void
	 */
	#[DataProvider('anonymousObjects')]
	public function testForUpsertReturnsNullWithoutUsableIdentity(array $object): void {
		$this->assertNull(actual: ContractIdentity::forUpsert($object));
	}//end testForUpsertReturnsNullWithoutUsableIdentity()
}//end class

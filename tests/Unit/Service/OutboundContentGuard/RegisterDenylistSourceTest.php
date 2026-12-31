<?php

/**
 * Tests for RegisterDenylistSource, the guard's denylist read from integriq's register.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use JsonSerializable;
use OCA\Integriq\Service\OutboundContentGuard\RegisterDenylistSource;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\TestCase;

/**
 * The source reads the register's denylist schema without RBAC, keeps active entries with a
 * name, defaults their type, and accepts entities as well as plain arrays. Synthetic names only.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
 */
final class RegisterDenylistSourceTest extends TestCase {
	/**
	 * A source whose object service answers the given result.
	 *
	 * @param array $found What findAll returns.
	 *
	 * @return RegisterDenylistSource
	 */
	private function source(array $found): RegisterDenylistSource {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->method('findAll')->willReturn($found);

		return new RegisterDenylistSource(objectService: $objectService);
	}//end source()

	/**
	 * The read asks the integriq register's denylist schema, capped, without RBAC or multitenancy.
	 *
	 * @return void
	 */
	public function testReadsTheDenylistSchemaWithoutRbac(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects(self::once())
			->method('findAll')
			->with(
				['filters' => ['register' => 'integriq', 'schema' => 'outbound_denylist_entry'], 'limit' => 5000],
				false,
				false
			)
			->willReturn(['results' => []]);

		$source = new RegisterDenylistSource(objectService: $objectService);

		self::assertSame([], $source->entries());
	}//end testReadsTheDenylistSchemaWithoutRbac()

	/**
	 * An entry without `active` counts as active; one with `active: false` is left out.
	 *
	 * @return void
	 */
	public function testKeepsActiveAndUnmarkedEntriesOnly(): void {
		$source = $this->source(
			found: [
				'results' => [
					['name' => 'Gemeente Voorbeeldstad', 'type' => 'client_name', 'active' => true],
					['name' => 'Jan Testpersoon', 'type' => 'person_name'],
					['name' => 'Oude Klant BV', 'type' => 'client_name', 'active' => false],
				],
			]
		);

		self::assertSame(
			[
				['name' => 'Gemeente Voorbeeldstad', 'type' => 'client_name'],
				['name' => 'Jan Testpersoon', 'type' => 'person_name'],
			],
			$source->entries()
		);
	}//end testKeepsActiveAndUnmarkedEntriesOnly()

	/**
	 * An entry without a type is a client name; an entry without a string name is skipped.
	 *
	 * @return void
	 */
	public function testDefaultsTheTypeAndSkipsEntriesWithoutAName(): void {
		$source = $this->source(
			found: [
				'results' => [
					['name' => 'Stichting Proef'],
					['type' => 'person_name'],
					['name' => 42, 'type' => 'client_name'],
				],
			]
		);

		self::assertSame([['name' => 'Stichting Proef', 'type' => 'client_name']], $source->entries());
	}//end testDefaultsTheTypeAndSkipsEntriesWithoutAName()

	/**
	 * A found entity is read through its jsonSerialize, and an "active" that is only falsy
	 * (not false) still counts as active.
	 *
	 * @return void
	 */
	public function testReadsEntitiesThroughJsonSerialize(): void {
		$entity = new class implements JsonSerializable {
			/**
			 * The entity's data.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['name' => 'Bureau Fictief', 'type' => 'client_name', 'active' => 0];
			}//end jsonSerialize()
		};

		$source = $this->source(found: ['results' => [$entity]]);

		self::assertSame([['name' => 'Bureau Fictief', 'type' => 'client_name']], $source->entries());
	}//end testReadsEntitiesThroughJsonSerialize()

	/**
	 * A result without a `results` key is read as the list itself.
	 *
	 * @return void
	 */
	public function testReadsABareListOfRows(): void {
		$source = $this->source(found: [['name' => 'Coöperatie Demo', 'type' => 'client_name']]);

		self::assertSame([['name' => 'Coöperatie Demo', 'type' => 'client_name']], $source->entries());
	}//end testReadsABareListOfRows()
}//end class

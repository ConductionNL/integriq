<?php

/**
 * Integriq — the property names of a schema named by register and schema id or slug.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Feed
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/gateway-declared-data-feeds/specs/declared-data-feeds/spec.md#requirement-an-app-declares-its-data-feeds-in-a-file-req-ddf-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Feed;

use OCA\Integriq\Service\EndpointTargetResolver;
use OCA\Integriq\Service\Feed\OpenRegisterFeedSchemaFields;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * OpenRegisterFeedSchemaFields::fieldsOf() with the resolver and mapper as doubles.
 */
#[CoversClass(OpenRegisterFeedSchemaFields::class)]
class OpenRegisterFeedSchemaFieldsTest extends TestCase {

	/**
	 * A schema entity answering the given properties.
	 *
	 * @param mixed $properties The properties.
	 *
	 * @return object The entity.
	 */
	private static function schema(mixed $properties): object {
		return new class($properties) {
			/**
			 * Constructor.
			 *
			 * @param mixed $properties The properties.
			 */
			public function __construct(private readonly mixed $properties) {
			}//end __construct()

			/**
			 * The properties.
			 *
			 * @return mixed
			 */
			public function getProperties(): mixed {
				return $this->properties;
			}//end getProperties()
		};
	}//end schema()

	/**
	 * Fields of a schema resolved through the register, read without RBAC or multitenancy.
	 *
	 * @param mixed $properties The schema's properties.
	 *
	 * @return array<int, string>|null The fields.
	 */
	private function fieldsWith(mixed $properties): ?array {
		$resolver = $this->createMock(EndpointTargetResolver::class);
		$resolver->expects($this->once())->method('resolve')->with('shillinq/ledger-line')->willReturn([4, 17]);
		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->expects($this->once())->method('find')->with(17, [], false, false)->willReturn(self::schema(properties: $properties));

		return (new OpenRegisterFeedSchemaFields($resolver, $mapper))->fieldsOf(register: 'shillinq', schema: 'ledger-line');
	}//end fieldsWith()

	/**
	 * The property names come back as strings.
	 *
	 * @return void
	 */
	public function testThePropertyNames(): void {
		$this->assertSame(['id', 'amount', '42'], $this->fieldsWith(properties: ['id' => [], 'amount' => [], 42 => []]));
	}//end testThePropertyNames()

	/**
	 * A schema without a property map declares no fields.
	 *
	 * @return void
	 */
	public function testNoPropertiesIsNoFields(): void {
		$this->assertSame([], $this->fieldsWith(properties: null));
	}//end testNoPropertiesIsNoFields()

	/**
	 * A register or schema that does not exist answers null.
	 *
	 * @return void
	 */
	public function testAMissingSchemaIsNull(): void {
		$resolver = $this->createMock(EndpointTargetResolver::class);
		$resolver->method('resolve')->willThrowException(new DoesNotExistException('no register'));
		$mapper = $this->createMock(SchemaMapper::class);
		$mapper->expects($this->never())->method('find');

		$this->assertNull((new OpenRegisterFeedSchemaFields($resolver, $mapper))->fieldsOf(register: 'nope', schema: 'x'));
	}//end testAMissingSchemaIsNull()
}//end class

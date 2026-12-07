<?php

/**
 * The consumer allow list on an endpoint that requires a client certificate.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Service\Consumer\ConsumerAllowList;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ConsumerAllowList.
 */
#[CoversClass(ConsumerAllowList::class)]
class ConsumerAllowListTest extends TestCase {

	/**
	 * A consumer entity.
	 *
	 * @param array  $data The object data.
	 * @param string $uuid The entity uuid.
	 *
	 * @return ObjectEntity
	 */
	private function consumer(array $data, string $uuid='uuid-1'): ObjectEntity {
		$consumer = $this->createMock(originalClassName: ObjectEntity::class);
		$consumer->method('getObject')->willReturn($data);
		$consumer->method('getUuid')->willReturn($uuid);
		return $consumer;
	}//end consumer()

	/**
	 * An empty list (or one of only blank/non-string entries) allows any consumer.
	 *
	 * @return void
	 */
	public function testEmptyListAllowsAnyConsumer(): void {
		$list = new ConsumerAllowList();
		$list->assertAllowed(consumer: $this->consumer(data: ['name' => 'x']), consumers: []);
		$list->assertAllowed(consumer: $this->consumer(data: ['name' => 'x']), consumers: ['', 5, null]);
		$this->addToAssertionCount(2);
	}//end testEmptyListAllowsAnyConsumer()

	/**
	 * A consumer listed by name, by data id, or by entity uuid is allowed.
	 *
	 * @return void
	 */
	public function testConsumerNamedByNameOrIdIsAllowed(): void {
		$list = new ConsumerAllowList();
		$list->assertAllowed(consumer: $this->consumer(data: ['name' => 'alpha']), consumers: ['other', 'alpha']);
		$list->assertAllowed(consumer: $this->consumer(data: ['name' => 'alpha', 'id' => 'id-9']), consumers: ['id-9']);
		$list->assertAllowed(consumer: $this->consumer(data: [], uuid: 'uuid-7'), consumers: ['uuid-7']);
		$this->addToAssertionCount(3);
	}//end testConsumerNamedByNameOrIdIsAllowed()

	/**
	 * The data id wins over the entity uuid, so the uuid alone does not match when an id is set.
	 *
	 * @return void
	 */
	public function testDataIdShadowsEntityUuid(): void {
		$this->expectException(AuthenticationException::class);
		(new ConsumerAllowList())->assertAllowed(
			consumer: $this->consumer(data: ['name' => 'alpha', 'id' => 'id-9'], uuid: 'uuid-7'),
			consumers: ['uuid-7']
		);
	}//end testDataIdShadowsEntityUuid()

	/**
	 * A consumer not on a non-empty list is refused, naming the consumer.
	 *
	 * @return void
	 */
	public function testUnlistedConsumerIsRefused(): void {
		try {
			(new ConsumerAllowList())->assertAllowed(consumer: $this->consumer(data: ['name' => 'beta']), consumers: ['alpha']);
			$this->fail('Expected an AuthenticationException');
		} catch (AuthenticationException $exception) {
			$this->assertSame(expected: 'The consumer of this client certificate may not call this endpoint', actual: $exception->getMessage());
			$this->assertSame(expected: ['consumer' => 'beta'], actual: $exception->getDetails());
		}
	}//end testUnlistedConsumerIsRefused()

	/**
	 * A nameless consumer is refused with an empty name in the details.
	 *
	 * @return void
	 */
	public function testNamelessConsumerIsRefusedWithEmptyName(): void {
		try {
			(new ConsumerAllowList())->assertAllowed(consumer: $this->consumer(data: []), consumers: ['alpha']);
			$this->fail('Expected an AuthenticationException');
		} catch (AuthenticationException $exception) {
			$this->assertSame(expected: ['consumer' => ''], actual: $exception->getDetails());
		}
	}//end testNamelessConsumerIsRefusedWithEmptyName()
}//end class

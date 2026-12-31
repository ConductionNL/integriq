<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\StoredConsumer;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Controller\StoredConsumer::class)]
final class StoredConsumerTest extends TestCase {

	public function testNoConsumerIsEmpty(): void {
		$stored = new StoredConsumer(null);
		$this->assertSame([], $stored->trust);
		$this->assertSame('', $stored->userId);
	}

	public function testATrustThatIsNoArrayReadsAsEmpty(): void {
		$consumer = $this->createMock(ObjectEntity::class);
		$consumer->method('getObject')->willReturn(['authorizationConfiguration' => 'garbage', 'userId' => 'alice']);

		$stored = new StoredConsumer($consumer);
		$this->assertSame([], $stored->trust);
		$this->assertSame('alice', $stored->userId);
	}

	public function testAnArrayTrustIsKept(): void {
		$consumer = $this->createMock(ObjectEntity::class);
		$consumer->method('getObject')->willReturn(['authorizationConfiguration' => ['key' => 'v']]);

		$this->assertSame(['key' => 'v'], (new StoredConsumer($consumer))->trust);
	}
}

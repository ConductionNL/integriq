<?php

/**
 * ActiveSubscriptionGate Unit Tests
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ActiveSubscriptionGate;
use OCA\Integriq\Service\EventServiceInterface;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The gate reads the subscriptions once, answers from the cache after that, and reads again once forgotten.
 */
#[CoversClass(ActiveSubscriptionGate::class)]
class ActiveSubscriptionGateTest extends TestCase {

	private EventServiceInterface&MockObject $events;

	/**
	 * The fake distributed cache's contents.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = [];

	protected function setUp(): void {
		$this->events = $this->createMock(EventServiceInterface::class);
		$this->store = [];
	}//end setUp()

	/**
	 * A gate over a cache backed by $this->store.
	 *
	 * @return ActiveSubscriptionGate
	 */
	private function gate(): ActiveSubscriptionGate {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->store[$key] ?? null));
		$cache->method('set')->willReturnCallback(function (string $key, mixed $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$cache->method('remove')->willReturnCallback(function (string $key): bool {
			unset($this->store[$key]);
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->with('integriq-event-subscriptions')->willReturn($cache);

		return new ActiveSubscriptionGate($this->events, $factory);
	}//end gate()

	public function testNoSubscriptionsIsReadOnceAndThenAnsweredFromTheCache(): void {
		$this->events->expects($this->once())->method('hasActiveSubscriptions')->willReturn(false);

		$this->assertFalse($this->gate()->anyActive());
		$this->assertFalse($this->gate()->anyActive());
		$this->assertFalse($this->gate()->anyActive());
	}//end testNoSubscriptionsIsReadOnceAndThenAnsweredFromTheCache()

	public function testAnActiveSubscriptionIsCachedToo(): void {
		$this->events->expects($this->once())->method('hasActiveSubscriptions')->willReturn(true);

		$this->assertTrue($this->gate()->anyActive());
		$this->assertTrue($this->gate()->anyActive());
	}//end testAnActiveSubscriptionIsCachedToo()

	public function testForgetMakesTheNextQuestionReadAgain(): void {
		$this->events->expects($this->exactly(2))->method('hasActiveSubscriptions')->willReturnOnConsecutiveCalls(false, true);

		$gate = $this->gate();
		$this->assertFalse($gate->anyActive());
		$gate->forget();
		$this->assertTrue($gate->anyActive());
	}//end testForgetMakesTheNextQuestionReadAgain()

	public function testASubscriptionIsRecognisedByItsSinkAndProtocol(): void {
		$gate = $this->gate();
		$this->assertTrue($gate->isSubscription(data: ['sink' => 'https://hooks.example.org', 'protocol' => 'HTTP', 'status' => 'active']));
		$this->assertFalse($gate->isSubscription(data: ['sink' => 'https://hooks.example.org']));
		$this->assertFalse($gate->isSubscription(data: ['title' => 'An embed token']));
	}//end testASubscriptionIsRecognisedByItsSinkAndProtocol()
}//end class

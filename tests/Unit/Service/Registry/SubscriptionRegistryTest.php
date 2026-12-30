<?php

/**
 * The subscription registry maps a registry id to exactly one binding.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Registry
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-provider-per-registry-req-rsc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registry;

use OCA\Integriq\Service\Registry\SubscriptionProviderInterface;
use OCA\Integriq\Service\Registry\SubscriptionRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Lookup of subscription bindings by registry id.
 */
#[CoversClass(SubscriptionRegistry::class)]
final class SubscriptionRegistryTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	private function provider(string $registryId): SubscriptionProviderInterface {
		$provider = $this->createStub(originalClassName: SubscriptionProviderInterface::class);
		$provider->method('registryId')->willReturn($registryId);

		return $provider;
	}//end provider()

	public function testABindingIsFoundByItsRegistryId(): void {
		$kvk = $this->provider(registryId: 'kvk');
		$brp = $this->provider(registryId: 'brp');
		$registry = new SubscriptionRegistry(providers: [$kvk, $brp]);

		$this->assertSame(expected: $kvk, actual: $registry->get(registryId: 'kvk'));
		$this->assertSame(expected: $brp, actual: $registry->get(registryId: 'brp'));
	}//end testABindingIsFoundByItsRegistryId()

	public function testAnUnknownRegistryIdIsAnAbsence(): void {
		$registry = new SubscriptionRegistry(providers: [$this->provider(registryId: 'kvk')]);

		$this->assertNull(actual: $registry->get(registryId: 'nope'));
	}//end testAnUnknownRegistryIdIsAnAbsence()

	public function testTheFirstBindingForAnIdWins(): void {
		$first = $this->provider(registryId: 'kvk');
		$second = $this->provider(registryId: 'kvk');
		$registry = new SubscriptionRegistry(providers: [$first, $second]);

		$this->assertSame(expected: $first, actual: $registry->get(registryId: 'kvk'));
		$this->assertCount(expectedCount: 1, haystack: $registry->all());
	}//end testTheFirstBindingForAnIdWins()

	public function testAllReturnsEveryBindingKeyedByRegistryId(): void {
		$kvk = $this->provider(registryId: 'kvk');
		$brp = $this->provider(registryId: 'brp');
		$registry = new SubscriptionRegistry(providers: new \ArrayIterator([$kvk, $brp]));

		$this->assertSame(expected: ['kvk' => $kvk, 'brp' => $brp], actual: $registry->all());
	}//end testAllReturnsEveryBindingKeyedByRegistryId()

	public function testAnEmptyRegistryHoldsNothing(): void {
		$registry = new SubscriptionRegistry();

		$this->assertSame(expected: [], actual: $registry->all());
		$this->assertNull(actual: $registry->get(registryId: 'kvk'));
	}//end testAnEmptyRegistryHoldsNothing()
}//end class

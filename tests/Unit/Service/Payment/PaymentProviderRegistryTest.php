<?php

/**
 * Unit tests for PaymentProviderRegistry.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Service\Payment\PaymentProviderInterface;
use OCA\Integriq\Service\Payment\PaymentProviderRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Lookup and naming on the payment provider registry.
 */
#[CoversClass(PaymentProviderRegistry::class)]
final class PaymentProviderRegistryTest extends TestCase {

	/**
	 * has() answers only for a registered id; the first binding of an id wins.
	 *
	 * @return void
	 */
	public function testHasAnswersForRegisteredIdsOnly(): void {
		$first = $this->createMock(PaymentProviderInterface::class);
		$first->method('getProviderId')->willReturn('mollie');
		$second = $this->createMock(PaymentProviderInterface::class);
		$second->method('getProviderId')->willReturn('mollie');

		$registry = new PaymentProviderRegistry([$first, $second]);

		$this->assertTrue($registry->has('mollie'));
		$this->assertFalse($registry->has('stripe'));
		$this->assertSame($first, $registry->find('mollie'));
		$this->assertSame('integriq', $registry->appIdOf('mollie'));
	}//end testHasAnswersForRegisteredIdsOnly()

	/**
	 * nameOf() renders scalars as text and anything else as a fixed marker.
	 *
	 * @return void
	 */
	public function testNameOfRendersNonScalarsAsAMarker(): void {
		$registry = new PaymentProviderRegistry();

		$this->assertSame('mollie', $registry->nameOf('mollie'));
		$this->assertSame('7', $registry->nameOf(7));
		$this->assertSame('(not text)', $registry->nameOf(['mollie']));
		$this->assertSame('(not text)', $registry->nameOf(null));
	}//end testNameOfRendersNonScalarsAsAMarker()
}//end class

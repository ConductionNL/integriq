<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\Sms;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\Sms\CmComSmsProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(\OCA\Integriq\Service\Sms\CmComSmsProvider::class)]
final class CmComSmsProviderTest extends TestCase {

	public function testTheProviderNameIsCmCom(): void {
		$provider = new CmComSmsProvider(brokeredCallService: $this->createMock(BrokeredCallService::class), logger: new NullLogger());
		$this->assertSame('CM.com', $provider->getProviderName());
	}
}

<?php

/**
 * Unit tests for WebhookGate's consumer-type lookup.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Intake;

use LogicException;
use OCA\Integriq\Service\Dso\DsoConnectionAlerts;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookGate;
use OCA\Integriq\Service\Intake\WebhookProfile;
use OCA\Integriq\Service\Intake\WebhookProfiles;
use OCP\IL10N;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A gate called with a consumer type resolves its profile, or refuses an unknown one.
 */
#[CoversClass(WebhookGate::class)]
class WebhookGateTest extends TestCase {

	/**
	 * A known consumer type is resolved to its profile before the account is asked.
	 *
	 * @return void
	 */
	public function testAConsumerTypeIsResolvedToItsProfile(): void {
		$identity = new DsoIdentity(account: $this->createMock(IUser::class), consumerUuid: 'c-1');
		$webhooks = $this->createMock(WebhookConnection::class);
		$webhooks->expects($this->once())->method('authorize')
			->with($this->callback(static fn (WebhookProfile $p): bool => $p->channel === 'peppol'))
			->willReturn($identity);

		$this->assertSame($identity, $this->gate($webhooks)->identifyAccount('peppol-webhook'));

	}//end testAConsumerTypeIsResolvedToItsProfile()

	/**
	 * A profile passed as such is used as it is.
	 *
	 * @return void
	 */
	public function testAProfileIsUsedAsGiven(): void {
		$profile  = WebhookProfiles::peppol();
		$identity = new DsoIdentity(account: $this->createMock(IUser::class), consumerUuid: 'c-2');
		$webhooks = $this->createMock(WebhookConnection::class);
		$webhooks->expects($this->once())->method('authorize')->with($this->identicalTo($profile))->willReturn($identity);

		$this->assertSame($identity, $this->gate($webhooks)->identifyAccount($profile));

	}//end testAProfileIsUsedAsGiven()

	/**
	 * An unknown consumer type is a programming error and throws.
	 *
	 * @return void
	 */
	public function testAnUnknownConsumerTypeThrows(): void {
		$webhooks = $this->createMock(WebhookConnection::class);
		$webhooks->expects($this->never())->method('authorize');

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('No webhook profile for consumer type no-such-webhook');

		$this->gate($webhooks)->identifyAccount('no-such-webhook');

	}//end testAnUnknownConsumerTypeThrows()

	/**
	 * The gate over the given connection.
	 *
	 * @param WebhookConnection $webhooks The connection double.
	 *
	 * @return WebhookGate
	 */
	private function gate(WebhookConnection $webhooks): WebhookGate {
		return new WebhookGate(
			webhooks: $webhooks,
			alerts: $this->createMock(DsoConnectionAlerts::class),
			l: $this->createMock(IL10N::class),
			logger: $this->createMock(LoggerInterface::class)
		);

	}//end gate()

}//end class

<?php

/**
 * Unit tests for SignedWebhookReceipt.
 *
 * Pins the delivery order: a refused signature is returned untouched, a stored delivery answers received, a refused write answers the gate's 503.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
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

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SignedWebhookReceipt;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for SignedWebhookReceipt.
 */
#[CoversClass(SignedWebhookReceipt::class)]
final class SignedWebhookReceiptTest extends TestCase {

	private WebhookGateInterface&MockObject $gate;

	private SignedWebhookReceipt $receipt;

	/**
	 * Build the receipt over a mocked gate.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->gate    = $this->createMock(WebhookGateInterface::class);
		$this->receipt = new SignedWebhookReceipt($this->gate, $this->createMock(IRequest::class), 'rod');
	}//end setUp()

	/**
	 * A refused signature is returned as is and the handler never runs.
	 *
	 * @return void
	 */
	public function testRefusedSignatureIsReturnedAndHandlerNeverRuns(): void {
		$refusal = new JSONResponse(['error' => 'bad signature'], Http::STATUS_UNAUTHORIZED);
		$this->gate->method('identify')->willReturn($refusal);
		$this->gate->expects($this->never())->method('deliver');
		$ran = false;

		$result = $this->receipt->receive('<xml/>', function () use (&$ran): void {
			$ran = true;
		});

		$this->assertSame($refusal, $result);
		$this->assertFalse($ran);
	}//end testRefusedSignatureIsReturnedAndHandlerNeverRuns()

	/**
	 * A stored delivery runs the handler on the raw bytes and answers received.
	 *
	 * @return void
	 */
	public function testStoredDeliveryRunsHandlerWithRawBytesAndAnswersReceived(): void {
		$identity = new DsoIdentity($this->createMock(IUser::class), 'uuid-1');
		$this->gate->method('identify')->with('rod', '<xml/>')->willReturn($identity);
		$this->gate->expects($this->once())->method('deliver')->with(
			$this->identicalTo($identity),
			$this->callback(static fn ($c): bool => is_callable($c))
		)->willReturnCallback(function (DsoIdentity $i, callable $operation) {
			return $operation();
		});
		$this->gate->expects($this->never())->method('notStored');
		$seen = null;

		$result = $this->receipt->receive('<xml/>', function (string $raw) use (&$seen): void {
			$seen = $raw;
		});

		$this->assertSame('<xml/>', $seen);
		$this->assertSame(['received' => true], $result->getData());
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}//end testStoredDeliveryRunsHandlerWithRawBytesAndAnswersReceived()

	/**
	 * A refused write answers the gate's not-stored response with the reason.
	 *
	 * @return void
	 */
	public function testRefusedWriteAnswersTheGatesNotStoredResponse(): void {
		$identity = new DsoIdentity($this->createMock(IUser::class), 'uuid-1');
		$busy     = new JSONResponse(['error' => 'not stored'], Http::STATUS_SERVICE_UNAVAILABLE);
		$this->gate->method('identify')->willReturn($identity);
		$this->gate->method('deliver')->willThrowException(new RuntimeException('write refused'));
		$this->gate->expects($this->once())->method('notStored')->with('rod', 'write refused')->willReturn($busy);

		$result = $this->receipt->receive('<xml/>', static function (): void {
		});

		$this->assertSame($busy, $result);
	}//end testRefusedWriteAnswersTheGatesNotStoredResponse()
}//end class

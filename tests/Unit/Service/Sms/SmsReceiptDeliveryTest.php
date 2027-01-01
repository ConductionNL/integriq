<?php

/**
 * Unit tests for running a vendor delivery receipt as the SMS status connection's account.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Sms
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Sms;

use OCA\Integriq\Exception\SmsProviderException;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\Sms\SmsReceiptDelivery;
use OCA\Integriq\Service\Sms\SmsStatusCallback;
use OCA\Integriq\Service\SmsStatusCallbackServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The account gate, the token check, the vendor refusal and the 503 for a refused write.
 *
 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
 */
#[CoversClass(SmsReceiptDelivery::class)]
#[AllowMockObjectsWithoutExpectations]
final class SmsReceiptDeliveryTest extends TestCase {

	/**
	 * The webhook gate.
	 *
	 * @var WebhookGateInterface&MockObject
	 */
	private WebhookGateInterface&MockObject $gate;

	/**
	 * The status callback service.
	 *
	 * @var SmsStatusCallbackServiceInterface&MockObject
	 */
	private SmsStatusCallbackServiceInterface&MockObject $callbacks;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The service under test.
	 *
	 * @var SmsReceiptDelivery
	 */
	private SmsReceiptDelivery $delivery;

	/**
	 * Build the service with a gate that runs the operation it is given.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->gate      = $this->createMock(type: WebhookGateInterface::class);
		$this->callbacks = $this->createMock(type: SmsStatusCallbackServiceInterface::class);
		$this->logger    = $this->createMock(type: LoggerInterface::class);
		$this->delivery  = new SmsReceiptDelivery(gate: $this->gate, callbacks: $this->callbacks, logger: $this->logger);

	}//end setUp()

	/**
	 * Let the gate resolve the account and run the operation as it.
	 *
	 * @return void
	 */
	private function gateRunsOperation(): void {
		$identity = new DsoIdentity(account: $this->createMock(type: IUser::class), consumerUuid: 'consumer-1');
		$this->gate->expects($this->once())
			->method('identifyAccount')
			->with(WebhookProfilesInterface::SMS_STATUS)
			->willReturn($identity);
		$this->gate->expects($this->once())
			->method('deliver')
			->willReturnCallback(
				static function (DsoIdentity $given, callable $operation) use ($identity): mixed {
					self::assertSame(expected: $identity, actual: $given);
					return $operation();
				}
			);

	}//end gateRunsOperation()

	/**
	 * A callback read from the request.
	 *
	 * @return SmsStatusCallback
	 */
	private static function statusCallback(): SmsStatusCallback {
		return new SmsStatusCallback(url: 'https://example.test/cb', rawBody: '{"status":"delivered"}', params: []);

	}//end statusCallback()

	/**
	 * A connection that is not usable answers the gate's own response and reads nothing.
	 *
	 * @return void
	 */
	public function testUnusableConnectionAnswersTheGateResponse(): void {
		$unusable = new JSONResponse(['error' => 'unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		$this->gate->method('identifyAccount')->willReturn($unusable);
		$this->gate->expects($this->never())->method('deliver');
		$this->callbacks->expects($this->never())->method('sourceFor');

		$read     = false;
		$response = $this->delivery->deliver(
			provider: 'cm',
			token: 'tok',
			callbackOf: static function () use (&$read): SmsStatusCallback {
				$read = true;
				return self::statusCallback();
			}
		);

		self::assertSame(expected: $unusable, actual: $response);
		self::assertFalse(condition: $read);

	}//end testUnusableConnectionAnswersTheGateResponse()

	/**
	 * A token that names no source is refused with 401 before the body is read.
	 *
	 * @return void
	 */
	public function testUnknownTokenIsRefusedBeforeTheBodyIsRead(): void {
		$this->gateRunsOperation();
		$this->callbacks->expects($this->once())->method('sourceFor')->with('cm', 'wrong')->willReturn(null);
		$this->callbacks->expects($this->never())->method('receive');

		$read     = false;
		$response = $this->delivery->deliver(
			provider: 'cm',
			token: 'wrong',
			callbackOf: static function () use (&$read): SmsStatusCallback {
				$read = true;
				return self::statusCallback();
			}
		);

		self::assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $response->getStatus());
		self::assertSame(expected: ['error' => 'refused'], actual: $response->getData());
		self::assertFalse(condition: $read);

	}//end testUnknownTokenIsRefusedBeforeTheBodyIsRead()

	/**
	 * A matching token applies the callback to its source and answers received.
	 *
	 * @return void
	 */
	public function testMatchingTokenAppliesTheCallback(): void {
		$this->gateRunsOperation();
		$source   = new ObjectEntity();
		$callback = self::statusCallback();
		$this->callbacks->expects($this->once())->method('sourceFor')->with('twilio', 'tok')->willReturn($source);
		$this->callbacks->expects($this->once())
			->method('receive')
			->with($source, $callback)
			->willReturn(new ObjectEntity());

		$response = $this->delivery->deliver(provider: 'twilio', token: 'tok', callbackOf: static fn (): SmsStatusCallback => $callback);

		self::assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		self::assertSame(expected: ['received' => true], actual: $response->getData());

	}//end testMatchingTokenAppliesTheCallback()

	/**
	 * A bad signature is refused with the same 401 and logged with its code, never the token.
	 *
	 * @return void
	 */
	public function testVendorRefusalIsTheSameRefusalAndIsLogged(): void {
		$this->gateRunsOperation();
		$this->callbacks->method('sourceFor')->willReturn(new ObjectEntity());
		$this->callbacks->method('receive')
			->willThrowException(new SmsProviderException(message: 'bad signature', errorCode: 'signature_mismatch'));
		$this->logger->expects($this->once())
			->method('warning')
			->with(
				'[SmsReceiptDelivery] status callback refused',
				['provider' => 'messagebird', 'reason' => 'signature_mismatch']
			);
		$this->gate->expects($this->never())->method('notStored');

		$response = $this->delivery->deliver(
			provider: 'messagebird',
			token: 'secret-token',
			callbackOf: static fn (): SmsStatusCallback => self::statusCallback()
		);

		self::assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $response->getStatus());
		self::assertSame(expected: ['error' => 'refused'], actual: $response->getData());

	}//end testVendorRefusalIsTheSameRefusalAndIsLogged()

	/**
	 * A refused write of the account answers the gate's not-stored 503, so the vendor delivers again.
	 *
	 * @return void
	 */
	public function testRefusedWriteAnswersNotStored(): void {
		$this->gateRunsOperation();
		$this->callbacks->method('sourceFor')->willReturn(new ObjectEntity());
		$this->callbacks->method('receive')->willThrowException(new RuntimeException('write refused'));
		$notStored = new JSONResponse(['error' => 'not stored'], Http::STATUS_SERVICE_UNAVAILABLE);
		$this->gate->expects($this->once())
			->method('notStored')
			->with(WebhookProfilesInterface::SMS_STATUS, 'write refused')
			->willReturn($notStored);

		$response = $this->delivery->deliver(provider: 'cm', token: 'tok', callbackOf: static fn (): SmsStatusCallback => self::statusCallback());

		self::assertSame(expected: $notStored, actual: $response);

	}//end testRefusedWriteAnswersNotStored()
}//end class

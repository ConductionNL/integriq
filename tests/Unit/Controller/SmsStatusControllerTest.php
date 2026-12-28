<?php

/**
 * Unit tests for SmsStatusController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SmsStatusController;
use OCA\Integriq\Exception\SmsProviderException;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Sms\SmsReceiptDelivery;
use OCA\Integriq\Service\Sms\SmsStatusCallback;
use OCA\Integriq\Service\SmsStatusCallbackService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The public vendor callback route.
 *
 *
 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#requirement-vendor-delivery-status-reaches-the-stored-message-req-smsp-004
 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
 */
#[CoversClass(\OCA\Integriq\Controller\SmsStatusController::class)]
#[CoversClass(\OCA\Integriq\Service\Sms\SmsReceiptDelivery::class)]
#[UsesClass(\OCA\Integriq\Service\Dso\DsoIdentity::class)]
#[UsesClass(\OCA\Integriq\Service\Sms\SmsStatusCallback::class)]
#[UsesClass(\OCA\Integriq\Exception\SmsProviderException::class)]
class SmsStatusControllerTest extends TestCase {

	/**
	 * How often the controller read the body.
	 *
	 * @var int
	 */
	private int $bodyReads = 0;

	/**
	 * What the gate and the service were asked, in order.
	 *
	 * @var list<string>
	 */
	private array $calls = [];

	/**
	 * A gate whose connection resolves to an account, or answers the given refusal.
	 *
	 * @param JSONResponse|null $refusal The 503 identifyAccount answers, or null for an account.
	 *
	 * @return WebhookGateInterface
	 */
	private function gate(?JSONResponse $refusal = null): WebhookGateInterface {
		$gate = $this->createMock(originalClassName: WebhookGateInterface::class);
		$gate->method('identifyAccount')->willReturnCallback(
			function (string $profile) use ($refusal): DsoIdentity|JSONResponse {
				$this->calls[] = 'identify ' . $profile;
				return ($refusal ?? new DsoIdentity(account: $this->createMock(originalClassName: IUser::class), consumerUuid: 'consumer-sms'));
			}
		);
		$gate->method('deliver')->willReturnCallback(
			function (DsoIdentity $identity, callable $operation): mixed {
				$this->calls[] = 'deliver as ' . $identity->consumerUuid;
				return $operation();
			}
		);
		$gate->method('notStored')->willReturnCallback(
			function (string $profile, string $reason): JSONResponse {
				$this->calls[] = 'notStored ' . $profile . ': ' . $reason;
				return new JSONResponse(data: ['error' => 'smsstatus_delivery_not_stored'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);
			}
		);

		return $gate;

	}//end gate()

	/**
	 * A controller over the given service and gate, reading a fixed body.
	 *
	 * @param SmsStatusCallbackService  $service The service.
	 * @param WebhookGateInterface|null $gate    The gate, or one that resolves to an account.
	 *
	 * @return SmsStatusController
	 */
	private function controller(SmsStatusCallbackService $service, ?WebhookGateInterface $gate = null): SmsStatusController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['provider' => 'twilio', 'token' => 't', '_route' => 'r', 'MessageSid' => 'SM1']);
		$request->method('getHeader')->willReturnMap([['X-Twilio-Signature', 'sig'], ['MessageBird-Signature-JWT', '']]);
		$request->method('getServerProtocol')->willReturn('https');
		$request->method('getServerHost')->willReturn('cloud.example.nl');
		$request->method('getRequestUri')->willReturn('/apps/integriq/api/sms/twilio/status/t');
		$reads = &$this->bodyReads;

		$receipts = new SmsReceiptDelivery(gate: ($gate ?? $this->gate()), callbacks: $service, logger: new NullLogger());

		return new class('integriq', $request, $receipts, $reads) extends SmsStatusController {
			/**
			 * @param string             $appName  The app id.
			 * @param IRequest           $request  The request.
			 * @param SmsReceiptDelivery $receipts The receipt delivery.
			 * @param int                $reads    The body-read counter.
			 */
			public function __construct(string $appName, IRequest $request, SmsReceiptDelivery $receipts, private int &$reads) {
				parent::__construct(appName: $appName, request: $request, receipts: $receipts);
			}

			/**
			 * @return string
			 */
			protected function getRawContent(): string {
				$this->reads++;
				return 'MessageSid=SM1';
			}
		};

	}//end controller()

	/**
	 * A wrong token is refused before the body is read, and nothing is applied.
	 *
	 * @return void
	 */
	public function testAWrongTokenIsRefusedBeforeTheBodyIsRead(): void {
		$service = $this->createMock(SmsStatusCallbackService::class);
		$service->expects($this->once())->method('sourceFor')->with('twilio', 'wrong')->willReturn(null);
		$service->expects($this->never())->method('receive');

		$response = $this->controller(service: $service)->status(provider: 'twilio', token: 'wrong');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(['error' => 'refused'], $response->getData());
		$this->assertSame(0, $this->bodyReads);

	}//end testAWrongTokenIsRefusedBeforeTheBodyIsRead()

	/**
	 * A matched token hands the callback, as it arrived, to the service.
	 *
	 * @return void
	 */
	public function testAMatchedCallbackIsReceived(): void {
		$source = new ObjectEntity();
		$service = $this->createMock(SmsStatusCallbackService::class);
		$service->method('sourceFor')->willReturn($source);
		$seen = null;
		$service->expects($this->once())->method('receive')->willReturnCallback(
			function (ObjectEntity $given, SmsStatusCallback $callback) use (&$seen, $source): ?ObjectEntity {
				$this->assertSame($source, $given);
				$seen = $callback;
				return null;
			}
		);

		$response = $this->controller(service: $service)->status(provider: 'twilio', token: 't');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['received' => true], $response->getData());
		$this->assertSame('https://cloud.example.nl/apps/integriq/api/sms/twilio/status/t', $seen->url);
		$this->assertSame('MessageSid=SM1', $seen->rawBody);
		$this->assertSame(['MessageSid' => 'SM1'], $seen->params);
		$this->assertSame('sig', $seen->header(name: 'X-Twilio-Signature'));
		$this->assertNull($seen->signingKey);

	}//end testAMatchedCallbackIsReceived()

	/**
	 * A bad signature answers the same 401 as a wrong token.
	 *
	 * @return void
	 */
	public function testABadSignatureIsRefused(): void {
		$service = $this->createMock(SmsStatusCallbackService::class);
		$service->method('sourceFor')->willReturn(new ObjectEntity());
		$service->method('receive')->willThrowException(new SmsProviderException(message: 'no', errorCode: 'bad_signature'));

		$response = $this->controller(service: $service)->status(provider: 'twilio', token: 't');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(['error' => 'refused'], $response->getData());

	}//end testABadSignatureIsRefused()

	/**
	 * The source lookup and the write run inside the connection's account.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#scenario-a-signed-receipt-without-a-session-is-stored-as-the-connections-account
	 */
	public function testTheCallbackRunsAsTheConnectionsAccount(): void {
		$service = $this->createMock(originalClassName: SmsStatusCallbackService::class);
		$service->method('sourceFor')->willReturnCallback(
			function (): ObjectEntity {
				$this->calls[] = 'sourceFor';
				return new ObjectEntity();
			}
		);
		$service->method('receive')->willReturnCallback(
			function (): ?ObjectEntity {
				$this->calls[] = 'receive';
				return null;
			}
		);

		$response = $this->controller(service: $service)->status(provider: 'twilio', token: 't');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(
			expected: ['identify sms-status-webhook', 'deliver as consumer-sms', 'sourceFor', 'receive'],
			actual: $this->calls
		);

	}//end testTheCallbackRunsAsTheConnectionsAccount()

	/**
	 * A connection that is not usable answers the gate's 503 before the token or the body is looked at.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#scenario-a-missing-connection-answers-503
	 */
	public function testAnUnusableConnectionAnswers503AndLooksAtNothing(): void {
		$service = $this->createMock(originalClassName: SmsStatusCallbackService::class);
		$service->expects($this->never())->method('sourceFor');
		$service->expects($this->never())->method('receive');
		$refusal = new JSONResponse(data: ['error' => 'smsstatus_connection_not_configured'], statusCode: Http::STATUS_SERVICE_UNAVAILABLE);

		$response = $this->controller(service: $service, gate: $this->gate(refusal: $refusal))->status(provider: 'twilio', token: 't');

		$this->assertSame(expected: $refusal, actual: $response);
		$this->assertSame(expected: 0, actual: $this->bodyReads);

	}//end testAnUnusableConnectionAnswers503AndLooksAtNothing()

	/**
	 * A write OpenRegister refuses answers 503, never 200 or 401.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#scenario-a-refused-write-answers-503
	 */
	public function testARefusedWriteAnswers503(): void {
		$service = $this->createMock(originalClassName: SmsStatusCallbackService::class);
		$service->method('sourceFor')->willReturn(new ObjectEntity());
		$service->method('receive')->willThrowException(new RuntimeException(message: 'update refused'));

		$response = $this->controller(service: $service)->status(provider: 'twilio', token: 't');

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertContains(needle: 'notStored sms-status-webhook: update refused', haystack: $this->calls);

	}//end testARefusedWriteAnswers503()
}//end class

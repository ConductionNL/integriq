<?php

/**
 * SMS delivery receipts on the consumer model.
 *
 * Drives the real SmsStatusController through the real WebhookGate and
 * WebhookConnection over the connection world. A receipt arrives WITHOUT a
 * session, as a vendor sends it. Before this change the source lookup ran
 * as the anonymous vendor with RBAC on, found nothing, and every receipt
 * answered 401 (live on 2026-11-29).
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
 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\SmsStatusController;
use OCA\Integriq\Service\Intake\WebhookProfiles;
use OCA\Integriq\Service\Sms\SmsReceiptDelivery;
use OCA\Integriq\Service\SmsStatusCallbackService;
use OCA\Integriq\Tests\Helpers\PhpInputStream;
use OCA\Integriq\Tests\Helpers\WebhookWorld;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A receipt is looked up and stored as the sms-status-webhook connection's account.
 */
class SmsStatusWebhookConsumerTest extends TestCase {
	use WebhookWorld;

	/**
	 * Who was the active user when the source was looked up, and when the receipt was applied.
	 *
	 * @var list<string|null>
	 */
	private array $seenAs = [];

	/**
	 * An SMS receipt connection whose account may read and update sms messages.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->resetWorld();
		$this->addAccount(uid: 'sms-receipts', grants: ['read', 'update']);
		$this->addWebhookConsumer(profile: WebhookProfiles::smsStatus(), userId: 'sms-receipts');

	}//end setUp()

	/**
	 * Put php://input back.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		PhpInputStream::restore();
		parent::tearDown();

	}//end tearDown()

	/**
	 * The real controller and gate, over a callback service that records the active user.
	 *
	 * @param ObjectEntity|null $source The source the token picks, or null for a wrong token.
	 *
	 * @return SmsStatusController
	 */
	private function controller(?ObjectEntity $source): SmsStatusController {
		$this->seenAs = [];
		$objectService = $this->buildWorldObjectService();
		$service = $this->createMock(originalClassName: SmsStatusCallbackService::class);
		$service->method('sourceFor')->willReturnCallback(
			function () use ($source): ?ObjectEntity {
				$this->seenAs[] = $this->worldSession->getUser()?->getUID();
				return $source;
			}
		);
		$service->method('receive')->willReturnCallback(
			function (): ?ObjectEntity {
				$this->seenAs[] = $this->worldSession->getUser()?->getUID();
				return null;
			}
		);

		$request = $this->webhookRequest(body: 'MessageSid=SM1', signature: '', params: ['MessageSid' => 'SM1']);
		$request->method('getServerProtocol')->willReturn('https');
		$request->method('getServerHost')->willReturn('cloud.example.nl');
		$request->method('getRequestUri')->willReturn('/apps/integriq/api/sms/twilio/status/t');

		return new SmsStatusController(
			appName: 'integriq',
			request: $request,
			receipts: new SmsReceiptDelivery(
				gate: $this->buildWorldGate(objectService: $objectService),
				callbacks: $service,
				logger: new NullLogger()
			)
		);

	}//end controller()

	/**
	 * Without a session, the lookup and the receipt run as the connection's account, which is restored after.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#scenario-a-signed-receipt-without-a-session-is-stored-as-the-connections-account
	 */
	public function testAReceiptRunsAsTheConnectionsAccount(): void {
		$response = $this->controller(source: new ObjectEntity())->status(provider: 'twilio', token: 't');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: ['sms-receipts', 'sms-receipts'], actual: $this->seenAs);
		$this->assertNull(actual: $this->worldSession->getUser(), message: 'the account is restored after the receipt');

	}//end testAReceiptRunsAsTheConnectionsAccount()

	/**
	 * A wrong token is still the undifferentiated 401, looked up as the account.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-messaging-sms-providers-and-notifynl-mail/specs/notifynl-sms-channel/spec.md#scenario-a-forged-callback-changes-nothing
	 */
	public function testAWrongTokenAnswers401(): void {
		$response = $this->controller(source: null)->status(provider: 'twilio', token: 'wrong');

		$this->assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $response->getStatus());
		$this->assertSame(expected: ['sms-receipts'], actual: $this->seenAs);

	}//end testAWrongTokenAnswers401()

	/**
	 * No connection: 503 and an alert, and the token is never looked up.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#scenario-a-missing-connection-answers-503
	 */
	public function testNoConnectionAnswers503(): void {
		$this->worldConsumers = [];

		$response = $this->controller(source: new ObjectEntity())->status(provider: 'twilio', token: 't');

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(expected: 'smsstatus_connection_not_configured', actual: $response->getData()['error']);
		$this->assertSame(expected: ['smsstatus/no_connection'], actual: $this->webhookAlerts);
		$this->assertSame(expected: [], actual: $this->seenAs);

	}//end testNoConnectionAnswers503()

	/**
	 * An account without the update right is refused before the token is looked up.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#scenario-a-missing-connection-answers-503
	 */
	public function testAnAccountWithoutUpdateAnswers503(): void {
		$this->addAccount(uid: 'sms-receipts', grants: ['read']);

		$response = $this->controller(source: new ObjectEntity())->status(provider: 'twilio', token: 't');

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(expected: 'smsstatus_account_lacks_rights', actual: $response->getData()['error']);
		$this->assertSame(expected: [], actual: $this->seenAs);

	}//end testAnAccountWithoutUpdateAnswers503()
}//end class

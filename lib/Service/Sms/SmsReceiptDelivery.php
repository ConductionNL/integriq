<?php

/**
 * Integriq SMS Receipt Delivery.
 *
 * Stores a CM.com, MessageBird or Twilio delivery receipt on the consumer
 * model: it resolves the `sms-status-webhook` connection's consumer, account
 * and rights first, then finds the source the route token names, checks the
 * vendor's signature with that source's own key and applies the status, all
 * as that account, with RBAC on and no system context. The token and the
 * vendor signature take the place of the connection's body signature and are
 * checked before the first write.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Sms
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Sms;

use OCA\Integriq\Exception\SmsProviderException;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\SmsStatusCallbackServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs a vendor delivery receipt as the SMS delivery receipts connection's account.
 *
 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
 */
class SmsReceiptDelivery implements SmsReceiptDeliveryInterface {

	/**
	 * Constructor.
	 *
	 * @param WebhookGateInterface              $gate      Resolves the connection's account and runs the work as it.
	 * @param SmsStatusCallbackServiceInterface $callbacks Finds the source and applies the callback.
	 * @param LoggerInterface                   $logger    Logs a refused callback, never its token or key.
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function __construct(
		private readonly WebhookGateInterface $gate,
		private readonly SmsStatusCallbackServiceInterface $callbacks,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Store one vendor delivery receipt as the SMS delivery receipts connection's account.
	 *
	 * @param string                       $provider   The provider id from the callback URL.
	 * @param string                       $token      The source's callback token from the callback URL.
	 * @param callable(): SmsStatusCallback $callbackOf Reads the callback from the request; called only after the token matched.
	 *
	 * @return JSONResponse 200 `{received: true}`, 401 for a wrong token or a bad signature,
	 *                      503 when the connection is not usable or the account's write was refused.
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function deliver(string $provider, string $token, callable $callbackOf): JSONResponse {
		$identity = $this->gate->identifyAccount(profile: WebhookProfilesInterface::SMS_STATUS);
		if ($identity instanceof JSONResponse) {
			return $identity;
		}

		try {
			return $this->gate->deliver(
				identity: $identity,
				operation: fn (): JSONResponse => $this->receive(provider: $provider, token: $token, callbackOf: $callbackOf)
			);
		} catch (Throwable $exception) {
			// The account's read or write was refused: answer 503 so the vendor delivers again.
			return $this->gate->notStored(profile: WebhookProfilesInterface::SMS_STATUS, reason: $exception->getMessage());
		}

	}//end deliver()

	/**
	 * Find the source the token names, check the callback and apply it.
	 *
	 * @param string                       $provider   The provider id.
	 * @param string                       $token      The callback token.
	 * @param callable(): SmsStatusCallback $callbackOf Reads the callback from the request.
	 *
	 * @return JSONResponse `{received: true}`, or the undifferentiated 401.
	 */
	private function receive(string $provider, string $token, callable $callbackOf): JSONResponse {
		$source = $this->callbacks->sourceFor(provider: $provider, token: $token);
		if ($source === null) {
			// Refused before the body is read; the answer never says which part failed.
			return self::refused();
		}

		try {
			$this->callbacks->receive(source: $source, callback: $callbackOf());
		} catch (SmsProviderException $exception) {
			$this->logger->warning(
				'[SmsReceiptDelivery] status callback refused',
				['provider' => $provider, 'reason' => $exception->getErrorCode()]
			);
			return self::refused();
		}

		return new JSONResponse(['received' => true]);

	}//end receive()

	/**
	 * The undifferentiated refusal.
	 *
	 * @return JSONResponse 401.
	 */
	private static function refused(): JSONResponse {
		return new JSONResponse(['error' => 'refused'], Http::STATUS_UNAUTHORIZED);

	}//end refused()
}//end class

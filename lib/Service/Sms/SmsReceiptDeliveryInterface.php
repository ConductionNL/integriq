<?php

/**
 * Contract of the SmsReceiptDelivery.
 *
 * @category Contract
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

use OCP\AppFramework\Http\JSONResponse;

/**
 * Public operations of {@see SmsReceiptDelivery} that other components call.
 */
interface SmsReceiptDeliveryInterface {
	/**
	 * Store one vendor delivery receipt as the SMS delivery receipts connection's account.
	 *
	 * @param string                       $provider   The provider id from the callback URL.
	 * @param string                       $token      The source's callback token from the callback URL.
	 * @param callable(): SmsStatusCallback $callbackOf Reads the callback from the request; called only after the token matched.
	 *
	 * @return JSONResponse 200 `{received: true}`, 401 for a wrong token or a bad signature, 503 when not stored.
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function deliver(string $provider, string $token, callable $callbackOf): JSONResponse;
}

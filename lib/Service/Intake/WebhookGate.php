<?php

/**
 * Integriq Webhook Gate.
 *
 * The controller half of the consumer model, shared by every signed public
 * webhook. `identify()` authenticates a delivery through
 * {@see WebhookConnection} and turns a refusal into the answer the partner
 * gets: 401 for a bad signature, 503 (and an admin alert) when the
 * connection, its account or the account's rights are missing. `deliver()`
 * runs the webhook's work as the consumer's account. `notStored()` answers
 * 503 when that work threw, so the partner delivers again instead of
 * believing a lost delivery arrived.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Intake;

use LogicException;
use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Service\Dso\DsoConnectionAlerts;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Authenticates a webhook delivery and answers its refusals.
 *
 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the connection, the alerts, the profiles and the HTTP
 * types of one 401/503 answer; splitting them would spread one refusal over several classes.
 */
class WebhookGate implements WebhookGateInterface {

	/**
	 * Constructor.
	 *
	 * @param WebhookConnection   $webhooks The shared consumer-model mechanism.
	 * @param DsoConnectionAlerts $alerts   Admin alerts when a delivery is refused.
	 * @param IL10N               $l        The refusal message.
	 * @param LoggerInterface     $logger   Secret-free diagnostics.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/design.md
	 */
	public function __construct(
		private readonly WebhookConnection $webhooks,
		private readonly DsoConnectionAlerts $alerts,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Authenticate a delivery against its connection.
	 *
	 * @param WebhookProfile|string $profile The webhook, or its consumer type.
	 * @param string                $rawBody The exact raw request body.
	 * @param IRequest              $request The request, for the signature header.
	 *
	 * @return DsoIdentity|JSONResponse The identity, or the 401/503 answer.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 */
	public function identify(WebhookProfile|string $profile, string $rawBody, IRequest $request): DsoIdentity|JSONResponse {
		$profile = $this->profileOf(profile: $profile);
		try {
			return $this->webhooks->authenticate(
				profile: $profile,
				rawBody: $rawBody,
				headerOf: static fn (string $name): string => (string)$request->getHeader($name)
			);
		} catch (DsoSignatureException) {
			return $this->invalidSignature(profile: $profile);
		} catch (DsoConnectionUnavailableException $exception) {
			return $this->refusedConnection(profile: $profile, exception: $exception);
		}//end try

	}//end identify()

	/**
	 * The undifferentiated 401 for a failed signature check: never leak which check failed.
	 *
	 * @param WebhookProfile $profile The profile whose signature failed.
	 *
	 * @return JSONResponse The 401 answer.
	 */
	private function invalidSignature(WebhookProfile $profile): JSONResponse {
		$this->logger->warning('[WebhookGate] ' . $profile->label . ' webhook signature validation failed');

		return new JSONResponse(['error' => 'invalid signature'], Http::STATUS_UNAUTHORIZED);
	}//end invalidSignature()

	/**
	 * Resolve the account of a webhook whose delivery the caller checks itself.
	 *
	 * The same consumer, account and rights checks as {@see identify()}, and
	 * the same 503 and admin alert when one is missing, but no body
	 * signature: the caller verifies the delivery before its first write.
	 *
	 * @param WebhookProfile|string $profile The webhook, or its consumer type.
	 *
	 * @return DsoIdentity|JSONResponse The identity, or the 503 answer.
	 *
	 * @spec openspec/changes/archive/2026-11-30-sms-status-callback-on-the-consumer-model/specs/notifynl-sms-channel/spec.md#requirement-a-vendor-delivery-receipt-acts-as-the-sms-status-connections-account-req-smsp-006
	 */
	public function identifyAccount(WebhookProfile|string $profile): DsoIdentity|JSONResponse {
		$profile = $this->profileOf(profile: $profile);
		try {
			return $this->webhooks->authorize(profile: $profile);
		} catch (DsoConnectionUnavailableException $exception) {
			return $this->refusedConnection(profile: $profile, exception: $exception);
		}

	}//end identifyAccount()

	/**
	 * Run the webhook's work as the connection's account.
	 *
	 * @param DsoIdentity $identity  The authenticated identity.
	 * @param callable    $operation The work.
	 *
	 * @return mixed Whatever the work returns.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#requirement-a-signed-webhook-acts-as-its-consumers-account-req-cm-020
	 */
	public function deliver(DsoIdentity $identity, callable $operation): mixed {
		return $this->webhooks->runAs(account: $identity->account, operation: $operation);

	}//end deliver()

	/**
	 * Answer 503 for a delivery whose work threw, log it and alert the admins.
	 *
	 * @param WebhookProfile|string $profile The webhook, or its consumer type.
	 * @param string                $reason  Why it was not stored (secret-free).
	 *
	 * @return JSONResponse The 503 answer.
	 *
	 * @spec openspec/changes/archive/2026-10-07-public-webhooks-on-the-consumer-model/specs/consumer-management/spec.md#scenario-a-refused-write-is-answered-503
	 */
	public function notStored(WebhookProfile|string $profile, string $reason): JSONResponse {
		$profile = $this->profileOf(profile: $profile);
		$this->logger->error(
			'[WebhookGate] ' . $profile->label . ' delivery not stored, answering 503 so the sender retries',
			['exception' => $reason]
		);
		$this->alerts->notify(reason: DsoConnectionAlerts::REASON_DELIVERY_NOT_STORED, channel: $profile->channel);

		return $this->unavailable(error: $profile->channel . '_' . DsoConnectionAlerts::REASON_DELIVERY_NOT_STORED);

	}//end notStored()

	/**
	 * The profile of a consumer type.
	 *
	 * @param WebhookProfile|string $profile The webhook, or its consumer type.
	 *
	 * @return WebhookProfile
	 *
	 * @throws LogicException When no webhook runs on the type: a programming error, never a delivery's fault.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) WebhookProfiles is a final catalogue of pure lookups; there is nothing to inject.
	 */
	private function profileOf(WebhookProfile|string $profile): WebhookProfile {
		if ($profile instanceof WebhookProfile) {
			return $profile;
		}

		$resolved = WebhookProfiles::byAuthorizationType(authorizationType: $profile);
		if ($resolved === null) {
			throw new LogicException('No webhook profile for consumer type ' . $profile);
		}

		return $resolved;

	}//end profileOf()

	/**
	 * Log and alert a connection that is not usable, and answer 503.
	 *
	 * @param WebhookProfile                    $profile   The webhook.
	 * @param DsoConnectionUnavailableException $exception Why the connection is not usable.
	 *
	 * @return JSONResponse The 503 answer.
	 */
	private function refusedConnection(WebhookProfile $profile, DsoConnectionUnavailableException $exception): JSONResponse {
		$this->logger->error(
			'[WebhookGate] ' . $profile->label . ' delivery refused, the connection is not usable; answering 503 so the sender retries',
			['reason' => $exception->getReason(), 'detail' => $exception->getMessage()]
		);
		$this->alerts->notify(reason: $exception->getReason(), channel: $profile->channel);

		return $this->unavailable(error: $exception->getErrorCode());

	}//end refusedConnection()

	/**
	 * The 503 answer.
	 *
	 * @param string $error The machine-readable error code.
	 *
	 * @return JSONResponse
	 */
	private function unavailable(string $error): JSONResponse {
		return new JSONResponse(
			['error' => $error, 'message' => $this->l->t('The delivery could not be stored. Try again later.')],
			Http::STATUS_SERVICE_UNAVAILABLE
		);

	}//end unavailable()
}//end class

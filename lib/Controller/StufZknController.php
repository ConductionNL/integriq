<?php

/**
 * Integriq StUF-ZKN Controller.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * REST/SOAP controller for the stuf-zkn-bridge: the inbound SOAP endpoint
 * accepts a `zakLk01`/`edcLk01` kennisgeving from a municipality's legacy
 * StUF-ZKN estate and replies with a `Bv03`/`Fo03` StUF reply body (mirrors
 * `PeppolController::inbound()`/`IwmoIjwController::inbound()`'s signed-
 * webhook shape, adapted to StUF's own ack/fault berichten instead of a
 * bare HTTP status); the outbound push endpoint lets sibling apps (e.g.
 * procest) register a zaak change for kennisgeving dispatch to the
 * subscribed StUF consumer (mirrors
 * `IwmoIjwController::createMessage()`/`KissController::createCustomerContact()`).
 *
 * INBOUND AUTHENTICATION: a real StUF-ZKN deployment typically establishes
 * trust at the transport layer (PKIoverheid mTLS / municipal network
 * trust), outside this app's control. This endpoint additionally requires
 * the SAME HMAC scheme `IwmoIjwController::inbound()` already uses
 * (`WebhookSignatureService`, `X-OpenConnector-Signature` over the raw XML
 * bytes) as a demonstrable, testable authentication layer in this
 * environment — see design.md "Inbound authentication".
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/stuf-zkn-bridge/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Exception\StufZknProviderException;
use OCA\Integriq\Exception\StufZknTranslationException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\StufZknSyncServiceInterface;
use OCA\Integriq\Service\StufZkn\StufZknRequestBody;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Inbound SOAP kennisgeving receiver + authenticated outbound push endpoint for stuf-zkn-bridge.
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 *
 * @spec openspec/specs/stuf-zkn-bridge/spec.md
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the gate and its webhook-type constant replace the
 * signature service; the HTTP, auth and provider types this controller answers with stay.
 */
class StufZknController extends Controller {

	/**
	 * `text/xml` response content type used for every StUF SOAP reply.
	 *
	 * @var string
	 */
	private const XML_CONTENT_TYPE = 'text/xml; charset=utf-8';

	/**
	 * Constructor.
	 *
	 * @param string $appName App identifier ("integriq").
	 * @param IRequest $request Current request.
	 * @param StufZknSyncServiceInterface $syncService Inbound/outbound orchestration logic.
	 * @param WebhookGateInterface $gate The consumer model: signature, account and refusals of the inbound webhook.
	 * @param IUserSession $userSession The user session (push endpoint).
	 * @param ActionAuthServiceInterface $actionAuth The action authorization service.
	 * @param IL10N $l The localization service.
	 * @param LoggerInterface $logger Logger for non-fatal diagnostics.
	 * @param StufZknRequestBody $requestBody Reads the request body up to the ceiling.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly StufZknSyncServiceInterface $syncService,
		private readonly WebhookGateInterface $gate,
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly StufZknRequestBody $requestBody = new StufZknRequestBody(),
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Receive an inbound StUF-ZKN SOAP kennisgeving (`zakLk01`/`edcLk01`).
	 *
	 * Gated by the same HMAC scheme as `IwmoIjwController::inbound()`
	 * (constant-time compare, timestamp tolerance): an unsigned or tampered
	 * request is rejected 401 BEFORE any XML is even parsed. The
	 * `#[PublicPage]`/`#[NoCSRFRequired]` attributes are present because
	 * this endpoint authenticates via webhook signature, not NC session —
	 * the signature check IS the auth body for this route.
	 *
	 * The kennisgeving authenticates the `stuf-zkn-webhook` consumer, and the
	 * upsert and the `stuf_message` run as that consumer's account. A missing
	 * connection, account or right answers 503 so the sender retries.
	 *
	 * A body over {@see StufZknRequestBody::MAX_BYTES} is answered 413 before the
	 * signature is checked, and only that much plus one byte is ever read.
	 *
	 * @return DataDisplayResponse|JSONResponse A `Bv03`/`Fo03` StUF reply body (200), a
	 *                                          401 JSON error on signature failure, 413, or 503.
	 *
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#requirement-inbound-soap-endpoint-with-bv03-fo03-shaping-req-005
	 * @spec openspec/changes/archive/2026-10-07-stuf-zkn-inbound-on-the-consumer-model/specs/stuf-zkn-bridge/spec.md#requirement-the-inbound-endpoint-acts-as-the-stuf-zkn-connections-account-req-020
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function inbound(): DataDisplayResponse|JSONResponse {
		$rawBody = $this->requestBody->read();
		if (strlen($rawBody) > StufZknRequestBody::MAX_BYTES) {
			return new JSONResponse(['error' => 'payload_too_large'], Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
		}

		$identity = $this->gate->identify(profile: WebhookProfilesInterface::STUF_ZKN, rawBody: $rawBody, request: $this->request);
		if ($identity instanceof JSONResponse) {
			return $identity;
		}

		return $this->deliverKennisgeving(identity: $identity, rawBody: $rawBody);
	}//end inbound()

	/**
	 * Hand a signed kennisgeving to the sync service as the connection's account.
	 *
	 * Signature verification runs over the exact raw bytes; the
	 * kennisgeving is XML (not JSON), so the body is passed to the sync
	 * service verbatim — never a second decode pass. receiveInbound()
	 * never throws: any internal failure is already shaped into a Fo03.
	 * It runs as the StUF-ZKN connection's account, so the upsert and the
	 * stuf_message are written under that account's rights.
	 *
	 * @param DsoIdentity $identity The consumer the kennisgeving authenticated as.
	 * @param string      $rawBody  The kennisgeving's raw bytes.
	 *
	 * @return DataDisplayResponse|JSONResponse The `Bv03`/`Fo03` reply (200), or 503 when not stored.
	 */
	private function deliverKennisgeving(DsoIdentity $identity, string $rawBody): DataDisplayResponse|JSONResponse {
		try {
			$replyXml = (string)$this->gate->deliver(
				identity: $identity,
				operation: fn (): string => $this->syncService->receiveInbound(soapXml: $rawBody)
			);
		} catch (Throwable $exception) {
			return $this->gate->notStored(profile: WebhookProfilesInterface::STUF_ZKN, reason: $exception->getMessage());
		}

		return new DataDisplayResponse($replyXml, Http::STATUS_OK, ['Content-Type' => self::XML_CONTENT_TYPE]);

	}//end deliverKennisgeving()

	/**
	 * Register one outbound `zakLk01` kennisgeving for a zaak create/update/status change.
	 *
	 * Expected JSON body: `{zaak: {...see design.md's outbound field table}, verwerkingssoort:
	 * "T"|"W"|"V"}`.
	 *
	 * @return JSONResponse `{referentienummer, ref}` on success, or a 400/503/502 error envelope.
	 *
	 * @spec openspec/specs/stuf-zkn-bridge/spec.md#requirement-outbound-kennisgeving-dispatch-with-per-message-audit-req-006
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function outbound(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'stuf-zkn.push');

		$params = $this->request->getParams();
		$case = (array)($params['zaak'] ?? []);
		$processingKind = (string)($params['verwerkingssoort'] ?? '');
		if ($case === [] || $processingKind === '') {
			return $this->missingFields();
		}

		return $this->sendNotification(case: $case, processingKind: $processingKind);

	}//end outbound()

	/**
	 * Answer an outbound request without a zaak or a verwerkingssoort.
	 *
	 * @return JSONResponse The 400 error envelope.
	 */
	private function missingFields(): JSONResponse {
		return new JSONResponse(
			[
				'error' => 'missing_fields',
				'message' => $this->l->t('The "zaak" and "verwerkingssoort" fields are required'),
			],
			Http::STATUS_BAD_REQUEST
		);

	}//end missingFields()

	/**
	 * Register a checked kennisgeving and answer its outcome.
	 *
	 * @param array<string,mixed> $case           The zaak.
	 * @param string              $processingKind The verwerkingssoort.
	 *
	 * @return JSONResponse `{referentienummer, ref}`, or the 400/502/503 error envelope.
	 */
	private function sendNotification(array $case, string $processingKind): JSONResponse {
		try {
			return new JSONResponse($this->syncService->sendNotification(case: $case, processingKind: $processingKind));
		} catch (StufZknTranslationException $exception) {
			return new JSONResponse(
				['error' => 'invalid_kennisgeving', 'message' => $exception->getMessage()],
				Http::STATUS_BAD_REQUEST
			);
		} catch (StufZknProviderException $exception) {
			return $this->sendFailure(exception: $exception);
		}

	}//end sendNotification()

	/**
	 * Log a failed send and answer it: 503 when no StUF-ZKN source is configured, else 502.
	 *
	 * @param StufZknProviderException $exception The provider failure.
	 *
	 * @return JSONResponse The error envelope.
	 */
	private function sendFailure(StufZknProviderException $exception): JSONResponse {
		$this->logger->warning('[StufZknController] send failed: ' . $exception->getMessage());

		$status = Http::STATUS_BAD_GATEWAY;
		$code = 'stuf_zkn_send_failed';
		if (str_contains($exception->getMessage(), 'No active StUF-ZKN source') === true) {
			$status = Http::STATUS_SERVICE_UNAVAILABLE;
			$code = 'not_configured';
		}

		return new JSONResponse(['error' => $code, 'message' => $exception->getMessage()], $status);

	}//end sendFailure()
}//end class

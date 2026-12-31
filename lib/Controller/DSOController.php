<?php

/**
 * Integriq DSO Controller
 *
 * Controller for the DSO / Omgevingsloket STAM koppelvlak: the signed
 * inbound endpoint (receives vergunningaanvragen, meldingen, and
 * informatieverzoeken from DSO-LV), plus the authenticated read/outbound
 * surface added by dso-connector-adapter: a status-read and list endpoint and
 * the outbound status/besluit-post endpoint. Integriq makes no case: the case
 * system reads the mapped `dso_verzoek` (retire-dso-case-handoff).
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-06-14-dso-omgevingsloket/tasks.md#task-1
 * @spec openspec/changes/archive/2026-07-15-dso-connector-adapter/specs/dso-connector-adapter/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Exception\DsoProviderException;
use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Exception\DsoTranslationException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\Portal\PortalRequestIntakeInterface;
use OCA\Integriq\Service\Portal\PortalRequestParserInterface;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\Integriq\Service\Portal\PortalConnectionAlertsInterface;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller for the DSO STAM koppelvlak inbound endpoint plus the
 * authenticated dso-connector-adapter read/outbound surface.
 *
 * @spec openspec/changes/archive/2026-06-14-dso-omgevingsloket/tasks.md#task-1
 * @spec openspec/changes/archive/2026-07-15-dso-connector-adapter/specs/dso-connector-adapter/spec.md
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) -- the error mapping switches on
 * DsoTranslationException/DsoProviderException/Throwable in addition to the controller's
 * normal HTTP/auth collaborators.
 * @SuppressWarnings(PHPMD.ExcessiveParameterList) -- this controller now spans the inbound
 * webhook (parser/signatureVerifier) and the authenticated read/outbound surface
 * (ingestService/actionAuth/userSession/l) added by dso-connector-adapter; splitting it would
 * fragment one cohesive DSO feature into two controllers for no behavioural benefit.
 */
class DSOController extends Controller {
	/**
	 * DSOController constructor.
	 *
	 * @param string $appName The name of the app.
	 * @param IRequest $request Request object.
	 * @param PortalRequestParserInterface $parser The DSO payload parser service.
	 * @param LoggerInterface $logger Logger for error handling.
	 * @param PortalConnectionInterface $connection The dso-stam consumer: signature, account, rights, runAs().
	 * @param PortalConnectionAlertsInterface $alerts Admin notifications when a push is refused with 503.
	 * @param PortalRequestIntakeInterface $ingestService dso_verzoek persistence, mapping, outbound.
	 * @param ActionAuthServiceInterface $actionAuth The action authorization service.
	 * @param IUserSession $userSession The user session (status/list/outbound
	 *                                  endpoints).
	 * @param IL10N $l The localization service.
	 *
	 * @spec openspec/changes/archive/2026-07-15-dso-stam-pkioverheid-signature-verification/tasks.md#task-3
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-2
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly PortalRequestParserInterface $parser,
		private readonly LoggerInterface $logger,
		private readonly PortalConnectionInterface $connection,
		private readonly PortalConnectionAlertsInterface $alerts,
		private readonly PortalRequestIntakeInterface $ingestService,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IUserSession $userSession,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Receive a DSO-verzoek via the STAM koppelvlak.
	 *
	 * Accepts POST requests with DSO-verzoek payloads (JSON or XML),
	 * validates the request signature and payload schema, and returns
	 * HTTP 202 Accepted with the verzoekId for asynchronous processing.
	 *
	 * The route is registered in `appinfo/routes.php` guarded by
	 * {@see DSOSignatureVerifierService}: every request MUST carry an
	 * `X-DSO-Signature` header that cryptographically verifies (HMAC
	 * shared-secret in pre-production, PKIoverheid certificate-chain RSA in
	 * production) before the payload is parsed. The `#[PublicPage]` /
	 * `#[NoCSRFRequired]` attributes are present because the endpoint
	 * authenticates via webhook signature, not NC session — the hydra
	 * semantic-auth gate (`public-page-annotation-with-auth-body`) is
	 * satisfied because the signature check IS the auth body for this route.
	 *
	 * RATE-LIMIT RATIONALE (ADR-082): standards receiver — the caller is the DSO,
	 * authenticating with its own credential and retrying on its own schedule.
	 * Generous ceiling: a tight one drops statutory submissions on the sender's
	 * side.
	 *
	 * @return JSONResponse HTTP 202 once stored, 400 on validation error, 401 on signature error,
	 *                      503 when the verzoek could not be stored.
	 *
	 * @spec openspec/changes/archive/2026-07-15-dso-stam-pkioverheid-signature-verification/tasks.md#task-4
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function receiveRequest(): JSONResponse {
		$rawBody = $this->getRawContent();
		$body = $this->request->getParams();

		// DSO-LV is an integriq consumer (authorizationType dso-stam). The
		// signature over the exact raw body authenticates it, and its account
		// is who every write runs as. A connection, account or right that is
		// missing answers 503 before anything is written, so DSO-LV retries.
		$identity = $this->identify(rawBody: $rawBody);
		if ($identity instanceof JSONResponse) {
			return $identity;
		}

		// Validate the payload schema.
		$validationErrors = $this->parser->validatePayload(payload: $body);
		if (empty($validationErrors) === false) {
			$this->logger->info('DSO STAM: Payload validation failed', ['errors' => $validationErrors]);
			return new JSONResponse(
				data: [
					'error' => 'validation_failed',
					'errors' => $validationErrors,
				],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		$request = $this->parseVerzoek(body: $body);
		$requestId = ($request['verzoekId'] ?? uniqid(prefix: 'dso-', more_entropy: true));

		$this->logger->info(
			'DSO STAM: Verzoek received',
			[
				'verzoekId' => $requestId,
				'type' => ($request['type'] ?? 'unknown'),
			]
		);

		// Persist as a dso_verzoek OR record (received -> mapped|failed) and
		// run the normalising translator, see dso-connector-adapter. A 202 is
		// only true once the verzoek is stored. When nothing was stored (an
		// OpenRegister refusal, any other failure, or an object without a
		// uuid) the endpoint answers 503 instead, so the sender delivers again:
		// the Digikoppeling Koppelvlakstandaard ebMS2 (5.11.2, HTTP response
		// codes) treats a 503 as recoverable and keeps its reliable-messaging
		// retries going, while a 4xx counts as a final error.
		try {
			$stored = $this->connection->runAs(
				$identity->account,
				fn (): mixed => $this->ingestService->ingest(parsedRequest: $request, identity: $identity)
			);
		} catch (Throwable $exception) {
			return $this->notStored(requestId: $requestId, reason: $exception->getMessage());
		}

		if ($this->isStored(stored: $stored) === false) {
			return $this->notStored(requestId: $requestId, reason: 'ingest returned an object without a uuid');
		}

		return new JSONResponse(
			data: [
				'verzoekId' => $requestId,
				'status' => 'ontvangen',
				'message' => 'Verzoek ontvangen en wordt verwerkt',
			],
			statusCode: Http::STATUS_ACCEPTED
		);

	}//end receiveRequest()

	/**
	 * Parse the verzoek and tag it with the DSO-LV environment, when given.
	 *
	 * @param array<string, mixed> $body The request parameters.
	 *
	 * @return array<string, mixed> The parsed verzoek.
	 *
	 * @spec openspec/changes/archive/2026-06-14-dso-omgevingsloket/tasks.md#task-1
	 */
	private function parseVerzoek(array $body): array {
		$request = $this->parser->parseRequest(payload: $body);

		$environment = $this->request->getHeader('X-DSO-Environment');
		if ($environment !== '' && $environment !== null) {
			$request['environment'] = $environment;
		}

		return $request;

	}//end parseVerzoek()

	/**
	 * Whether ingest returned a stored object: an entity with a uuid.
	 *
	 * @param mixed $stored What ingest returned.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#requirement-stam-koppelvlak-endpoint-registration-req-dso-001
	 */
	private function isStored(mixed $stored): bool {
		return $stored instanceof ObjectEntity && $stored->getUuid() !== null && $stored->getUuid() !== '';

	}//end isStored()

	/**
	 * Authenticate the push as the dso-stam consumer, or answer 401 or 503.
	 *
	 * @param string $rawBody The exact raw request body.
	 *
	 * @return DsoIdentity|JSONResponse The identity the writes run as, or the refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-2
	 */
	private function identify(string $rawBody): DsoIdentity|JSONResponse {
		$signatureHeader = $this->request->getHeader('X-DSO-Signature');
		try {
			return $this->connection->authenticate(rawBody: $rawBody, signatureHeader: $signatureHeader);
		} catch (DsoSignatureException) {
			$this->logger->warning(
				'DSO STAM: Webhook signature validation failed',
				['hasSignatureHeader' => ($signatureHeader !== '' && $signatureHeader !== null)]
			);
			return new JSONResponse(
				data: [
					'error' => 'invalid_signature',
					'message' => 'Webhook signature validation failed',
				],
				statusCode: Http::STATUS_UNAUTHORIZED
			);
		} catch (DsoConnectionUnavailableException $exception) {
			return $this->connectionUnavailable(exception: $exception);
		}

	}//end identify()

	/**
	 * Log a verzoek that was not stored and answer 503, so the sender retries.
	 *
	 * The body carries no `status: ontvangen`: nothing was received into the
	 * register, and the caller must not read this answer as an acknowledgement.
	 *
	 * @param string $requestId The verzoekId from the payload.
	 * @param string $reason Why nothing was stored.
	 *
	 * @return JSONResponse HTTP 503 with a `verzoek_not_stored` envelope.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#requirement-stam-koppelvlak-endpoint-registration-req-dso-001
	 */
	private function notStored(string $requestId, string $reason): JSONResponse {
		$this->logger->error(
			'DSO STAM: verzoek not stored, answering 503 so the sender retries',
			['verzoekId' => $requestId, 'exception' => $reason]
		);
		$this->alerts->notify(reason: PortalConnectionAlertsInterface::REASON_NOT_STORED);

		return $this->notStoredResponse(requestId: $requestId);

	}//end notStored()

	/**
	 * The 503 body that makes the sender retry.
	 *
	 * @param string $requestId The verzoek id.
	 *
	 * @return JSONResponse The 503 response.
	 */
	private function notStoredResponse(string $requestId): JSONResponse {
		return new JSONResponse(
			data: [
				'verzoekId' => $requestId,
				'error' => 'verzoek_not_stored',
				'message' => 'Verzoek kon niet worden opgeslagen, probeer het later opnieuw',
			],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);

	}//end notStoredResponse()

	/**
	 * Log a push the DSO connection cannot store and answer 503.
	 *
	 * Nothing was written. The administrators get one notification per
	 * reason per hour, and DSO-LV delivers the verzoek again.
	 *
	 * @param DsoConnectionUnavailableException $exception Why the connection is not usable.
	 *
	 * @return JSONResponse HTTP 503 with the error code of the reason.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/specs/dso-omgevingsloket/spec.md#requirement-the-stam-intake-acts-as-the-dso-connections-account-req-dso-070
	 */
	private function connectionUnavailable(DsoConnectionUnavailableException $exception): JSONResponse {
		$this->logger->error(
			'DSO STAM: push refused, the DSO connection is not usable; answering 503 so the sender retries',
			['reason' => $exception->getReason(), 'detail' => $exception->getMessage()]
		);
		$this->alerts->notify(reason: $exception->getReason());

		return new JSONResponse(
			data: ['error' => $exception->getErrorCode(), 'message' => 'Verzoek kon niet worden opgeslagen, probeer het later opnieuw'],
			statusCode: Http::STATUS_SERVICE_UNAVAILABLE
		);

	}//end connectionUnavailable()

	/**
	 * List `dso_verzoek` records, optionally filtered by `?status=`.
	 *
	 * @return JSONResponse `{results: [...]}`, or a 401 error envelope.
	 *
	 * @spec openspec/changes/archive/2026-07-15-dso-connector-adapter/specs/dso-connector-adapter/spec.md#requirement-rest-surface-to-list-and-complete-mapped-verzoeken-req-004
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function listVerzoeken(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'dso.list');

		$status = $this->request->getParam('status');
		if (is_string($status) === false || $status === '') {
			$status = null;
		}

		$results = $this->ingestService->listVerzoeken(status: $status);

		return new JSONResponse(['results' => $results]);
	}//end listVerzoeken()

	/**
	 * Read one `dso_verzoek`'s current status.
	 *
	 * @param string $id The `dso_verzoek` uuid.
	 *
	 * @return JSONResponse The verzoek record, or a 401/404 error envelope.
	 *
	 * @spec openspec/changes/archive/2026-07-15-dso-connector-adapter/specs/dso-connector-adapter/spec.md#requirement-rest-surface-to-list-and-complete-mapped-verzoeken-req-004
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function status(string $id = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'dso.status');

		if ($id === '') {
			return new JSONResponse(
				['error' => 'missing_id', 'message' => $this->l->t('The verzoek id is required')],
				Http::STATUS_BAD_REQUEST
			);
		}

		try {
			$result = $this->ingestService->getRequest(uuid: $id);
		} catch (DsoTranslationException $exception) {
			return new JSONResponse(
				['error' => 'verzoek_not_found', 'message' => $exception->getMessage()],
				Http::STATUS_NOT_FOUND
			);
		}

		return new JSONResponse($result);
	}//end status()

	/**
	 * Build and dispatch one outbound `status` (voortgangsinformatie) or
	 * `besluit` message for a previously received verzoek.
	 *
	 * @param string $id The `dso_verzoek` uuid.
	 *
	 * @return JSONResponse The dispatch outcome, or a 400/401/404/502/503 error envelope.
	 *
	 * @spec openspec/changes/archive/2026-07-15-dso-connector-adapter/specs/dso-connector-adapter/spec.md#requirement-outbound-status-besluit-post-with-per-message-audit-req-006
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function postOutbound(string $id = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: 'dso.status-post');

		if ($id === '') {
			return new JSONResponse(
				['error' => 'missing_id', 'message' => $this->l->t('The verzoek id is required')],
				Http::STATUS_BAD_REQUEST
			);
		}

		$type = (string)$this->request->getParam('type', 'status');
		$body = $this->request->getParams();
		unset($body['type'], $body['id']);

		try {
			$result = $this->ingestService->postOutbound(requestUuid: $id, type: $type, fields: $body);
			return new JSONResponse($result);
		} catch (DsoTranslationException $exception) {
			return new JSONResponse(
				['error' => 'invalid_request', 'message' => $exception->getMessage()],
				Http::STATUS_BAD_REQUEST
			);
		} catch (DsoProviderException $exception) {
			$status = Http::STATUS_BAD_GATEWAY;
			if (str_contains($exception->getMessage(), 'No active DSO source') === true) {
				$status = Http::STATUS_SERVICE_UNAVAILABLE;
			}

			return new JSONResponse(
				['error' => 'outbound_failed', 'message' => $exception->getMessage()],
				$status
			);
		}//end try

	}//end postOutbound()

	/**
	 * Read the raw request body bytes for signature verification.
	 *
	 * Signature verification MUST run over the exact bytes DSO-LV signed,
	 * not `$this->request->getParams()` (which is decoded/normalized and
	 * would desync from the signed payload for non-form content types).
	 *
	 * @return string The raw request body.
	 *
	 * @spec openspec/changes/archive/2026-07-15-dso-stam-pkioverheid-signature-verification/tasks.md#task-3
	 */
	private function getRawContent(): string {
		return (new RawRequestBody())->read();
	}//end getRawContent()
}//end class

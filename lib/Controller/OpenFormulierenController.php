<?php

/**
 * Integriq Open Formulieren Controller.
 *
 * REST controller for the open-formulieren-intake bridge: the signed
 * inbound submission webhook, gated by HMAC against the `open-formulieren`
 * consumer and run as that consumer's account, like the DSO STAM intake. The
 * submit creates its case in the inbound request; nothing is staged, so there
 * is no status read or handoff trigger (open-formulieren-submits-into-its-case
 * task 1.4 removed them with the staging schema).
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/open-formulieren-intake/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Service\Portal\PortalConnectionAlertsInterface;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\OpenFormulieren\DestinationSubmitterInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\OpenRegister\Exception\FormSubmitRefusedException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Signed inbound submission webhook.
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) -- the webhook maps the
 * connection's signature/availability refusals, OpenRegister's submit refusal
 * and DoesNotExistException onto HTTP answers, next to the controller's
 * normal request/response collaborators (was suppressed before task 1.4 too).
 *
 * @spec openspec/specs/open-formulieren-intake/spec.md
 */
class OpenFormulierenController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string $appName App identifier ("integriq").
	 * @param IRequest $request Current request.
	 * @param OpenFormulierenConnection $connection The consumer that authenticates the webhook and its account.
	 * @param PortalConnectionAlertsInterface $alerts Admin alerts when a submission is refused (shared with DSO).
	 * @param IL10N $l The localization service.
	 * @param LoggerInterface $logger Logger for non-fatal diagnostics.
	 * @param DestinationSubmitterInterface $submitter Creates the case in the inbound request.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly OpenFormulierenConnection $connection,
		private readonly PortalConnectionAlertsInterface $alerts,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly DestinationSubmitterInterface $submitter,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * Receive a signed Open Formulieren submission.
	 *
	 * Open Formulieren is an integriq consumer (`authorizationType:
	 * open-formulieren`). The HMAC over the exact raw body authenticates it
	 * against that consumer's trust, and the consumer's account (`userId`) is
	 * who every write runs as, inside OpenRegister's `runAs()`. A bad signature
	 * answers 401 before any state change. A missing connection, account or
	 * right answers 503 before anything is written, so Open Formulieren
	 * delivers again. The submission is mapped and its case created in this
	 * request through OpenRegister's form submit path, with the submission id
	 * as idempotency key and `externalReference`: 201 with the case reference,
	 * or the refusal's status (422 with findings) so Open Formulieren reports
	 * the failure on its side. No submission is stored to process later.
	 * Expected JSON body: see design.md §5 of open-formulieren-intake.
	 *
	 * @return JSONResponse 201 with OpenRegister's answer (reference, id, ...), or a 400/401/422/503 error envelope.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-signed-inbound-submission-webhook-req-001
	 * @spec openspec/changes/openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#requirement-the-intake-acts-as-the-open-formulieren-connections-account-req-006
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function inbound(): JSONResponse {
		$rawBody  = $this->getRawContent();
		$identity = $this->identify(rawBody: $rawBody);
		if ($identity instanceof JSONResponse) {
			return $identity;
		}

		// Payload access goes through the framework's normalised params (NC decodes
		// a JSON body into params), NOT a second json_decode($rawBody): signature
		// verification already ran over the exact raw bytes above.
		$body = $this->request->getParams();
		if ((string)($body['form']['slug'] ?? '') === '') {
			return new JSONResponse(
				['error' => 'missing_form_slug', 'message' => $this->l->t('The "form.slug" field is required')],
				Http::STATUS_BAD_REQUEST
			);
		}

		return $this->submitCase(identity: $identity, body: $body, payloadHash: hash('sha256', $rawBody));
	}//end inbound()

	/**
	 * Create the case as the connection's account and answer 201, or the refusal.
	 *
	 * @param DsoIdentity          $identity    The authenticated consumer.
	 * @param array<string, mixed> $body        The decoded body.
	 * @param string               $payloadHash The sha256 of the raw body, for the audit log.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-an-open-formulieren-submit-must-create-its-case-in-the-inbound-request-req-010
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
	 */
	private function submitCase(DsoIdentity $identity, array $body, string $payloadHash): JSONResponse {
		$submissionMeta = (array)($body['submission'] ?? []);
		try {
			$answer = $this->connection->runAs(
				$identity->account,
				fn (): array => $this->submitter->submit(
					formSlug: (string)($body['form']['slug'] ?? ''),
					submissionId: (string)($submissionMeta['uuid'] ?? ''),
					values: (array)($body['values'] ?? []),
					payloadHash: $payloadHash,
					attachments: (array)($body['attachments'] ?? [])
				)
			);
		} catch (FormSubmitRefusedException $refusal) {
			return $this->refused(refusal: $refusal, submissionMeta: $submissionMeta);
		} catch (DoesNotExistException $exception) {
			// An unknown OpenRegister object: ApiContractMiddleware answers 404.
			throw $exception;
		} catch (Throwable $exception) {
			return $this->notStored(submissionMeta: $submissionMeta, reason: $exception->getMessage());
		}

		return new JSONResponse($answer, Http::STATUS_CREATED);
	}//end submitCase()

	/**
	 * The answer to a refused submit: OpenRegister's status and body; a 5xx
	 * refusal is answered as "not stored" so Open Formulieren delivers again.
	 *
	 * @param FormSubmitRefusedException $refusal        The refusal.
	 * @param array<string, mixed>       $submissionMeta The submission metadata.
	 *
	 * @return JSONResponse
	 */
	private function refused(FormSubmitRefusedException $refusal, array $submissionMeta): JSONResponse {
		if ($refusal->getStatus() >= 500) {
			return $this->notStored(submissionMeta: $submissionMeta, reason: $refusal->getMessage());
		}

		return new JSONResponse(['error' => 'submission_refused'] + $refusal->toBody(), $refusal->getStatus());
	}//end refused()

	/**
	 * Authenticate the submission against the Open Formulieren connection.
	 *
	 * @param string $rawBody The exact raw request body.
	 *
	 * @return DsoIdentity|JSONResponse The identity, or the 401/503 answer.
	 *
	 * @spec openspec/changes/openformulieren-intake-through-an-integriq-connection/tasks.md#task-2
	 */
	private function identify(string $rawBody): DsoIdentity|JSONResponse {
		try {
			return $this->connection->authenticate(
				rawBody: $rawBody,
				headerOf: fn (string $name): string => (string)$this->request->getHeader($name)
			);
		} catch (DsoSignatureException) {
			// Undifferentiated error body: never leak which check failed.
			$this->logger->warning('[OpenFormulierenController] webhook signature validation failed');
			return new JSONResponse(['error' => 'invalid signature'], Http::STATUS_UNAUTHORIZED);
		} catch (DsoConnectionUnavailableException $exception) {
			$this->logger->error(
				'[OpenFormulierenController] submission refused, the Open Formulieren connection is not usable; answering 503 so the sender retries',
				['reason' => $exception->getReason(), 'detail' => $exception->getMessage()]
			);
			$this->alerts->notify(reason: $exception->getReason(), channel: DsoConnectionUnavailableException::CHANNEL_OPEN_FORMULIEREN);

			return new JSONResponse(
				[
					'error' => $exception->getErrorCode(),
					'message' => $this->l->t('The submission could not be stored. Try again later.'),
				],
				Http::STATUS_SERVICE_UNAVAILABLE
			);
		}//end try

	}//end identify()

	/**
	 * Answer 503 for a submission that was not stored, log it and alert the admins.
	 *
	 * @param array<string, mixed> $submissionMeta The payload's `submission` block.
	 * @param string               $reason         Why it was not stored (secret-free).
	 *
	 * @return JSONResponse The 503 answer.
	 *
	 * @spec openspec/changes/openformulieren-intake-through-an-integriq-connection/tasks.md#task-2
	 */
	private function notStored(array $submissionMeta, string $reason): JSONResponse {
		$this->logger->error(
			'[OpenFormulierenController] submission not stored, answering 503 so the sender retries',
			['submissionUuid' => (string)($submissionMeta['uuid'] ?? ''), 'exception' => $reason]
		);
		$this->alerts->notify(
			reason: PortalConnectionAlertsInterface::REASON_SUBMISSION_NOT_STORED,
			channel: DsoConnectionUnavailableException::CHANNEL_OPEN_FORMULIEREN
		);

		return new JSONResponse(
			[
				'error' => PortalConnectionAlertsInterface::REASON_SUBMISSION_NOT_STORED,
				'message' => $this->l->t('The submission could not be stored. Try again later.'),
			],
			Http::STATUS_SERVICE_UNAVAILABLE
		);

	}//end notStored()

	/**
	 * Read the raw request body bytes for signature verification.
	 *
	 * @return string The raw request body.
	 */
	private function getRawContent(): string {
		return (new RawRequestBody())->read();
	}//end getRawContent()
}//end class

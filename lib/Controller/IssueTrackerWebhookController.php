<?php

/**
 * The webhook receiver of the issue-tracker sync.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use InvalidArgumentException;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\IssueTrackerSync\InboundOutcome;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCA\Integriq\Service\IssueTrackerSync\IssueWebhookReceiver;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Throwable;

/**
 * Receives GitHub's `issues`, `issue_comment` and `label` deliveries. The signature is checked by
 * the `github-issues-webhook` consumer before the body is read (REQ-ITS-003); every write runs as
 * that consumer's account, and a write that fails answers 503 so GitHub delivers again.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class IssueTrackerWebhookController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string               $appName  The app name.
	 * @param IRequest             $request  The request.
	 * @param WebhookGateInterface $gate     The consumer model: signature, account and refusals.
	 * @param IssueWebhookReceiver $receiver Parses, applies and logs a delivery.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly WebhookGateInterface $gate,
		private readonly IssueWebhookReceiver $receiver,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Receive one GitHub delivery.
	 *
	 * @return JSONResponse `{result, reason}`; 401 on a bad signature, 400 on a body that is no event, 503 when not stored.
	 *
	 * @contract tests/postman/integriq-issue-tracker-sync.postman_collection.json
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function github(): JSONResponse {
		$rawBody  = $this->rawContent();
		$identity = $this->gate->identify(profile: WebhookProfilesInterface::GITHUB_ISSUES, rawBody: $rawBody, request: $this->request);
		if ($identity instanceof JSONResponse) {
			return $identity;
		}

		try {
			$event = $this->receiver->parse(
				headers: [
					'X-GitHub-Event' => (string) $this->request->getHeader('X-GitHub-Event'),
					'X-GitHub-Delivery' => (string) $this->request->getHeader('X-GitHub-Delivery'),
				],
				body: $rawBody
			);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'not a GitHub event'], Http::STATUS_BAD_REQUEST);
		}

		if ($event === null) {
			return new JSONResponse(['result' => InboundOutcome::SKIPPED, 'reason' => 'event not synced']);
		}

		try {
			$outcome = $this->gate->deliver(identity: $identity, operation: fn (): InboundOutcome => $this->receiver->apply(event: $event));
		} catch (Throwable $exception) {
			return $this->gate->notStored(profile: WebhookProfilesInterface::GITHUB_ISSUES, reason: $exception->getMessage());
		}

		return new JSONResponse(['result' => $outcome->result, 'reason' => $outcome->reason]);
	}//end github()

	/**
	 * The raw request body, as signed.
	 *
	 * @return string
	 */
	private function rawContent(): string {
		$content = file_get_contents(filename: 'php://input');
		if ($content === false) {
			return '';
		}

		return $content;
	}//end rawContent()
}//end class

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

use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCP\AppFramework\Controller;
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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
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
			$answer = $this->receiver->answer(delivery: $this->delivery(rawBody: $rawBody), deliver: $this->deliverAs(identity: $identity));
		} catch (Throwable $exception) {
			return $this->gate->notStored(profile: WebhookProfilesInterface::GITHUB_ISSUES, reason: $exception->getMessage());
		}

		return new JSONResponse($answer['data'], $answer['status']);
	}//end github()

	/**
	 * The delivery as the receiver reads it: GitHub's event and delivery headers and the raw body.
	 *
	 * @param string $rawBody The raw body.
	 *
	 * @return array{headers: array<string, string>, body: string}
	 */
	private function delivery(string $rawBody): array {
		$headers = [
			'X-GitHub-Event' => (string) $this->request->getHeader('X-GitHub-Event'),
			'X-GitHub-Delivery' => (string) $this->request->getHeader('X-GitHub-Delivery'),
		];

		return ['headers' => $headers, 'body' => $rawBody];
	}//end delivery()

	/**
	 * Runs an apply step under the gate's delivery accounting for this sender.
	 *
	 * @param mixed $identity The identified sender, as the gate's identify() returned it.
	 *
	 * @return callable(callable): mixed
	 */
	private function deliverAs(mixed $identity): callable {
		return fn (callable $operation): mixed => $this->gate->deliver(identity: $identity, operation: $operation);
	}//end deliverAs()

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

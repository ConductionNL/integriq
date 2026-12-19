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
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\Intake\WebhookGateInterface;
use OCA\Integriq\Service\Intake\WebhookProfilesInterface;
use OCA\Integriq\Service\IssueTrackerSync\GitHubIssueMapper;
use OCA\Integriq\Service\IssueTrackerSync\InboundIssueSync;
use OCA\Integriq\Service\IssueTrackerSync\InboundOutcome;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Service\IssueTrackerSync\TrackerEvent;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Receives GitHub's `issues`, `issue_comment` and `label` deliveries. The signature is checked by
 * the `github-issues-webhook` consumer before the body is read (REQ-ITS-003); every write runs as
 * that consumer's account, and a write that fails answers 503 so GitHub delivers again.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) -- a webhook controller wires its gate, parser, sync, settings and attributes
 */
final class IssueTrackerWebhookController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string             $appName   The app name.
	 * @param IRequest           $request   The request.
	 * @param WebhookGateInterface $gate    The consumer model: signature, account and refusals.
	 * @param GitHubIssueMapper  $mapper    Parses GitHub deliveries.
	 * @param InboundIssueSync   $sync      Applies an event to its case.
	 * @param IssueSyncSettings  $settings  The stored sync configuration.
	 * @param LoggerInterface    $logger    The logger.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly WebhookGateInterface $gate,
		private readonly GitHubIssueMapper $mapper,
		private readonly InboundIssueSync $sync,
		private readonly IssueSyncSettings $settings,
		private readonly LoggerInterface $logger,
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
			$event = $this->mapper->parseEvent(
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

		return $this->deliver(identity: $identity, event: $event);
	}//end github()

	/**
	 * Apply the event as the consumer's account and log what it did.
	 *
	 * @param DsoIdentity  $identity The consumer the delivery authenticated as.
	 * @param TrackerEvent $event    The parsed event.
	 *
	 * @return JSONResponse
	 */
	private function deliver(DsoIdentity $identity, TrackerEvent $event): JSONResponse {
		$config = $this->settings->current();
		try {
			$outcome = $this->gate->deliver(
				identity: $identity,
				operation: fn (): InboundOutcome => $this->sync->apply(event: $event, config: $config)
			);
		} catch (Throwable $exception) {
			return $this->gate->notStored(profile: WebhookProfilesInterface::GITHUB_ISSUES, reason: $exception->getMessage());
		}

		$this->logger->info(
			'[IssueTrackerSync] delivery '.$event->deliveryId.': '.$outcome->result,
			['reason' => $outcome->reason, 'case' => $outcome->caseId, 'unmappedLogins' => $outcome->unmapped]
		);

		return new JSONResponse(['result' => $outcome->result, 'reason' => $outcome->reason]);
	}//end deliver()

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

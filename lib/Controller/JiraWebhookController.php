<?php

/**
 * The public receiver of Jira Cloud webhook deliveries.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\JiraTempoSync\JiraWebhookReceiver;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Public and without CSRF because Jira Cloud calls it server to server. It is
 * gated by the HMAC signature over the raw body under the broker-held secret;
 * the receiver refuses an unsigned, forged or repeated delivery before it reads
 * anything.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraWebhookController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string              $appName  The app name.
	 * @param IRequest            $request  The request.
	 * @param JiraWebhookReceiver $receiver Handles the delivery.
	 * @param RawRequestBody      $rawBody  Reads the raw body the signature covers.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly JiraWebhookReceiver $receiver,
		private readonly RawRequestBody $rawBody,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Receive one Jira webhook delivery.
	 *
	 * @return JSONResponse The outcome, secret-free: 401 refused, 200 handled or repeated, 202 ignored, 503 Jira unreadable.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function receive(): JSONResponse {
		$answer = $this->receiver->receive(
			body: $this->rawBody->read(),
			headers: [
				'X-Hub-Signature'                => (string) $this->request->getHeader('X-Hub-Signature'),
				'X-Atlassian-Webhook-Identifier' => (string) $this->request->getHeader('X-Atlassian-Webhook-Identifier'),
			]
		);

		return new JSONResponse(['outcome' => $answer['outcome']], $answer['status']);
	}//end receive()
}//end class

<?php

/**
 * Receives Tempo Cloud webhook deliveries for the Jira and Tempo sync.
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

use OCA\Integriq\Service\JiraTempoSync\SyncSettings;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookReceiver;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Public and without CSRF because Tempo Cloud calls it server to server. A
 * delivery is gated by the HMAC signature over the raw body and timestamp under
 * the broker-held shared secret; the receiver refuses an unsigned, forged or
 * repeated delivery before it reads anything. The GET is Tempo's one-time
 * subscription check: it echoes the `randomString` challenge as text/plain.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
 */
final class TempoWebhookController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string               $appName  The app name.
	 * @param IRequest             $request  The request.
	 * @param TempoWebhookReceiver $receiver Handles the delivery.
	 * @param RawRequestBody       $rawBody  Reads the raw body the signature covers.
	 * @param SyncSettings         $settings The sync settings.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly TempoWebhookReceiver $receiver,
		private readonly RawRequestBody $rawBody,
		private readonly SyncSettings $settings,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Answer Tempo's subscription check with its challenge, only while the sync is enabled.
	 *
	 * @param string $randomString The challenge Tempo sends.
	 *
	 * @return DataDisplayResponse The challenge as text/plain, 404 when disabled, 400 on a malformed challenge.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function verify(string $randomString=''): DataDisplayResponse {
		if ($this->settings->settings()['enabled'] !== true) {
			return new DataDisplayResponse('', 404, ['Content-Type' => 'text/plain']);
		}

		if (preg_match('/^[A-Za-z0-9_-]{1,256}$/', $randomString) !== 1) {
			return new DataDisplayResponse('', 400, ['Content-Type' => 'text/plain']);
		}

		return new DataDisplayResponse($randomString, 200, ['Content-Type' => 'text/plain']);
	}//end verify()

	/**
	 * Receive one Tempo webhook delivery.
	 *
	 * @return JSONResponse The outcome, secret-free: 401 refused, 200 handled or repeated, 202 ignored, 503 Tempo unreadable.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-arrive-by-webhook-req-jts-016
	 */
	#[NoCSRFRequired]
	#[PublicPage]
	#[AnonRateLimit(limit: 300, period: 60)]
	public function receive(): JSONResponse {
		$answer = $this->receiver->receive(
			body: $this->rawBody->read(),
			headers: [
				'Tempo-Timestamp' => (string) $this->request->getHeader('Tempo-Timestamp'),
				'Tempo-Signature' => (string) $this->request->getHeader('Tempo-Signature'),
			]
		);

		return new JSONResponse(['outcome' => $answer['outcome']], $answer['status']);
	}//end receive()
}//end class

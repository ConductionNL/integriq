<?php

/**
 * Registers or removes a source's webhook at its provider on an administrator's request.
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
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\WebhookRegistration;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use Throwable;

/**
 * The "Register webhook" button on a source: the same lifecycle the
 * `integriq.source-webhook-ensure` flow step runs.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
class SourceWebhookController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                   $appName      The app id.
	 * @param IRequest                 $request      The request.
	 * @param WebhookRegistration      $registration The registration lifecycle.
	 * @param ConnectionStoreInterface $store        Reads the source raw.
	 * @param IL10N                    $l            Translations.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly WebhookRegistration $registration,
		private readonly ConnectionStoreInterface $store,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Register, keep or refresh the source's webhook; `active: false` removes it.
	 *
	 * @param string $id The source uuid.
	 *
	 * @return JSONResponse The outcome.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function ensure(string $id): JSONResponse {
		$source = $this->store->findSourceRaw(uuid: $id);
		if ($source === null) {
			return new JSONResponse(['error' => $this->l->t('Not Found')], Http::STATUS_NOT_FOUND);
		}

		$active = ($this->request->getParam('active', true) !== false && $this->request->getParam('active', true) !== 'false');
		try {
			$result = $this->registration->ensure(source: $source, options: ['active' => $active]);
		} catch (Throwable) {
			$error = $this->l->t('The webhook state could not be saved on the source.');
			return new JSONResponse(['outcome' => 'failed', 'error' => $error], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$status = Http::STATUS_OK;
		if (in_array($result['outcome'], ['registered', 'kept', 'refreshed', 'removed', 'absent'], true) === false) {
			$status = Http::STATUS_CONFLICT;
		}

		return new JSONResponse($result, $status);
	}//end ensure()
}//end class

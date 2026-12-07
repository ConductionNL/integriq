<?php

/**
 * Integriq OfficeAddinController.
 *
 * The Word and Excel add-in: the manifest an administrator deploys through
 * Microsoft 365 centralized deployment, and the task pane Word and Excel
 * frame. The pane signs in through Nextcloud login flow v2, as the Outlook
 * pane does, and sends the open document to {@see OfficeIntakeController}.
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
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Office\OfficeDocumentAddinManifest;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Serves the Word and Excel add-in: its manifest and its pane.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */
class OfficeAddinController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest                    $request  The request.
	 * @param OfficeDocumentAddinManifest $manifest The manifest and the pane's policy.
	 * @param IL10N                       $l        Translations.
	 */
	public function __construct(
		IRequest $request,
		private readonly OfficeDocumentAddinManifest $manifest,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * The add-in manifest, as a download for centralized deployment.
	 *
	 * @return DataDownloadResponse The manifest XML.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function manifest(): DataDownloadResponse {
		return new DataDownloadResponse(
			data: $this->manifest->xml(),
			filename: 'integriq-word-excel-add-in.xml',
			contentType: 'application/xml'
		);

	}//end manifest()

	/**
	 * The task pane Word and Excel frame. Public: it carries no data, only
	 * its strings; every call it makes signs in.
	 *
	 * @return TemplateResponse The pane.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function pane(): TemplateResponse {
		$response = new TemplateResponse(
			appName: AppIdentity::APP_ID,
			templateName: 'office-pane',
			params: [
				'strings' => $this->paneStrings(),
			],
			renderAs: TemplateResponse::RENDER_AS_BASE
		);
		$response->setContentSecurityPolicy(csp: $this->manifest->panePolicy());

		return $response;

	}//end pane()

	/**
	 * The pane's strings, translated here so the pane needs no l10n script.
	 *
	 * @return array<string,string> The strings by key.
	 */
	private function paneStrings(): array {
		return [
			'title' => $this->l->t('Send to intake'),
			'intro' => $this->l->t('Send the open document to Integriq. A routing rule opens the case it belongs to; otherwise it waits in the intake inbox.'),
			'titleLabel' => $this->l->t('Title'),
			'signIn' => $this->l->t('Sign in to Nextcloud'),
			'signingIn' => $this->l->t('Waiting for the sign-in window…'),
			'signOut' => $this->l->t('Sign out'),
			'send' => $this->l->t('Send to intake'),
			'sending' => $this->l->t('Sending the document…'),
			'routed' => $this->l->t('The document opened a case.'),
			'held' => $this->l->t('The document is in the intake inbox. No routing rule matched it yet.'),
			'notAllowed' => $this->l->t('You may not send documents to intake. An administrator must grant you that in Integriq.'),
			'notSupported' => $this->l->t('This Word or Excel cannot hand over the whole document. Use the web version or a current desktop version.'),
			'failed' => $this->l->t('The document could not be sent to intake.'),
		];

	}//end paneStrings()
}//end class

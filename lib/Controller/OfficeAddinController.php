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
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\TemplateResponse;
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
	 * @param OfficeDocumentAddinManifest $manifest The manifest, the pane's policy and its strings.
	 */
	public function __construct(
		IRequest $request,
		private readonly OfficeDocumentAddinManifest $manifest,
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
	#[AnonRateLimit(limit: 120, period: 60)]
	public function pane(): TemplateResponse {
		$response = new TemplateResponse(
			appName: AppIdentity::APP_ID,
			templateName: 'office-pane',
			params: [
				'strings' => $this->manifest->paneStrings(),
			],
			renderAs: TemplateResponse::RENDER_AS_BASE
		);
		$response->setContentSecurityPolicy(csp: $this->manifest->panePolicy());

		return $response;

	}//end pane()
}//end class

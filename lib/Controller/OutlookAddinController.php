<?php

/**
 * Outlook add-in controller.
 *
 * Serves the two halves of "send this mail to intake" from inside Outlook:
 * the Office add-in manifest an administrator deploys through Microsoft 365
 * centralized deployment, and the task pane that manifest points at. The pane
 * reads the open message as EML and posts it to the existing mail import
 * (`POST /api/mail-intake/import`) under the mailbox source an administrator
 * named in the `outlook_intake_source` setting, so a mail sent from Outlook
 * takes exactly the path an uploaded `.eml` takes (design D4: no second
 * intake channel for the same mail).
 *
 * The pane page itself is public: Outlook loads it in an iframe where a
 * Nextcloud session cookie does not survive in every client. The pane signs
 * in through Nextcloud login flow v2 and calls the import with the app
 * password it gets back, so every write still runs as a signed-in user under
 * the `mail.import` action. The page carries no data, only the source id and
 * its own strings.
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
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Mail\OutlookAddinManifest;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;

/**
 * The Outlook add-in manifest, its task pane and the pane's mailbox source.
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 */
class OutlookAddinController extends Controller {

	/**
	 * The app setting naming the mailbox source the pane imports under.
	 *
	 * @var string
	 */
	public const SOURCE_KEY = 'outlook_intake_source';

	/**
	 * HTTP 400, kept local so the class stays within its coupling budget.
	 *
	 * @var int
	 */
	private const STATUS_BAD_REQUEST = 400;

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request.
	 * @param IAppConfig $appConfig Holds the mailbox source setting.
	 * @param OutlookAddinManifest $manifest Writes the add-in manifest.
	 * @param IL10N $l Translations.
	 */
	public function __construct(
		IRequest $request,
		private readonly IAppConfig $appConfig,
		private readonly OutlookAddinManifest $manifest,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * The Office add-in manifest, as a download.
	 *
	 * Its task pane URL is this instance's `/outlook/pane` route, so the file
	 * an administrator deploys always points back at the instance it came
	 * from. The add-in id is derived from the instance id: downloading the
	 * manifest again yields the same add-in, not a second one.
	 *
	 * @return DataDownloadResponse The manifest file.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function manifest(): DataDownloadResponse {
		return new DataDownloadResponse(
			data: $this->manifest->xml(),
			filename: 'integriq-outlook-add-in.xml',
			contentType: 'application/xml'
		);

	}//end manifest()

	/**
	 * The task pane Outlook loads.
	 *
	 * Public, because the pane signs in on its own (login flow v2) and a
	 * session cookie does not reach it in every Outlook client. Its policy
	 * lets Office.js load from Microsoft and lets the Outlook hosts frame the
	 * page, on this route only.
	 *
	 * @return TemplateResponse The pane.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function pane(): TemplateResponse {
		$response = new TemplateResponse(
			appName: AppIdentity::APP_ID,
			templateName: 'outlook-pane',
			params: [
				'sourceId' => $this->sourceId(),
				'officeJs' => OutlookAddinManifest::OFFICE_JS_URL,
				'strings' => $this->paneStrings(),
			],
			renderAs: TemplateResponse::RENDER_AS_BASE
		);
		$response->setContentSecurityPolicy(csp: $this->manifest->panePolicy());

		return $response;

	}//end pane()

	/**
	 * The mailbox source the pane imports under.
	 *
	 * @return JSONResponse `{"sourceId": string}`, empty when none is set.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function getSource(): JSONResponse {
		return new JSONResponse(['sourceId' => $this->sourceId()]);

	}//end getSource()

	/**
	 * Name the mailbox source the pane imports under. An empty value clears it.
	 *
	 * @return JSONResponse `{"sourceId": string}`, or 400 for a value that cannot be an id.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function setSource(): JSONResponse {
		$sourceId = trim((string)$this->request->getParam('sourceId', ''));
		if ($sourceId === '') {
			$this->appConfig->deleteKey(AppIdentity::APP_ID, self::SOURCE_KEY);

			return new JSONResponse(['sourceId' => '']);
		}

		if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sourceId) !== 1) {
			return new JSONResponse(
				['error' => $this->l->t('A mailbox source id holds only letters, digits, dashes and underscores.')],
				self::STATUS_BAD_REQUEST
			);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::SOURCE_KEY, $sourceId);

		return new JSONResponse(['sourceId' => $sourceId]);

	}//end setSource()

	/**
	 * The configured mailbox source id, or an empty string.
	 *
	 * @return string
	 */
	private function sourceId(): string {
		return $this->appConfig->getValueString(AppIdentity::APP_ID, self::SOURCE_KEY, '');

	}//end sourceId()

	/**
	 * The strings the pane shows, translated on the server so the pane needs
	 * no Nextcloud script to translate them.
	 *
	 * @return array<string, string>
	 */
	private function paneStrings(): array {
		return [
			'title' => $this->l->t('Send to intake'),
			'intro' => $this->l->t('Send the open mail to Integriq. It links to the case it mentions, or opens a new one.'),
			'signIn' => $this->l->t('Sign in to Nextcloud'),
			'signingIn' => $this->l->t('Waiting for the sign-in window…'),
			'signOut' => $this->l->t('Sign out'),
			'send' => $this->l->t('Send to intake'),
			'sending' => $this->l->t('Sending the mail…'),
			'linked' => $this->l->t('The mail is filed with the case it mentions.'),
			'caseCreated' => $this->l->t('The mail opened a new case.'),
			'unassigned' => $this->l->t('The mail is in the intake inbox. Nobody has picked it up yet.'),
			'openCase' => $this->l->t('Open the case'),
			'noSource' => $this->l->t('An administrator has not chosen the mailbox the add-in files mail under yet.'),
			'notAllowed' => $this->l->t('You may not import mail yet. An administrator must grant you mail import in Integriq.'),
			'notSupported' => $this->l->t('This Outlook cannot hand over the whole mail. Use Outlook on the web or a current Outlook.'),
			'failed' => $this->l->t('The mail could not be sent to intake.'),
		];

	}//end paneStrings()
}//end class

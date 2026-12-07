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
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;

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
	 * Where Office.js is served from. The pane loads it from Microsoft, as
	 * every Office add-in must.
	 *
	 * @var string
	 */
	public const OFFICE_JS_HOST = 'https://appsforoffice.microsoft.com';

	/**
	 * The Office.js script the pane loads.
	 *
	 * @var string
	 */
	public const OFFICE_JS_URL = self::OFFICE_JS_HOST . '/lib/1/hosted/office.js';

	/**
	 * The Outlook hosts that frame the task pane (Outlook on the web, Microsoft
	 * 365 and outlook.com). The desktop clients render the pane in their own
	 * web view, which sends no frame ancestor.
	 *
	 * @var array<int, string>
	 */
	public const OUTLOOK_HOSTS = [
		'https://outlook.office.com',
		'https://outlook.office365.com',
		'https://outlook.live.com',
	];

	/**
	 * The Office add-in manifest namespace.
	 *
	 * @var string
	 */
	public const MANIFEST_NS = 'http://schemas.microsoft.com/office/appforoffice/1.1';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request.
	 * @param IAppConfig $appConfig Holds the mailbox source setting.
	 * @param IConfig $config Reads the instance id the add-in id derives from.
	 * @param IURLGenerator $urlGenerator Builds this instance's absolute URLs.
	 * @param IL10N $l Translations.
	 */
	public function __construct(
		IRequest $request,
		private readonly IAppConfig $appConfig,
		private readonly IConfig $config,
		private readonly IURLGenerator $urlGenerator,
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
	 * @return DataDownloadResponse<int, string, array<string, mixed>>
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[AuthorizedAdminSetting(settings: IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function manifest(): DataDownloadResponse {
		return new DataDownloadResponse(
			data: $this->manifestXml(),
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
	 * @return TemplateResponse<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function pane(): TemplateResponse {
		$response = new TemplateResponse(
			appName: AppIdentity::APP_ID,
			templateName: 'outlook-pane',
			params: [
				'sourceId' => $this->sourceId(),
				'officeJs' => self::OFFICE_JS_URL,
				'strings' => $this->paneStrings(),
			],
			renderAs: TemplateResponse::RENDER_AS_BASE
		);
		$response->setContentSecurityPolicy(csp: $this->panePolicy());

		return $response;

	}//end pane()

	/**
	 * The mailbox source the pane imports under.
	 *
	 * @return JSONResponse `{"sourceId": string}`, empty when none is set.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	#[AuthorizedAdminSetting(settings: IntegriqAdmin::class)]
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
	#[AuthorizedAdminSetting(settings: IntegriqAdmin::class)]
	public function setSource(): JSONResponse {
		$sourceId = trim((string)$this->request->getParam('sourceId', ''));
		if ($sourceId === '') {
			$this->appConfig->deleteKey(AppIdentity::APP_ID, self::SOURCE_KEY);

			return new JSONResponse(['sourceId' => '']);
		}

		if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sourceId) !== 1) {
			return new JSONResponse(
				['error' => $this->l->t('A mailbox source id holds only letters, digits, dashes and underscores.')],
				Http::STATUS_BAD_REQUEST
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
	 * The pane's policy: Office.js from Microsoft, framed by Outlook.
	 *
	 * @return ContentSecurityPolicy
	 */
	private function panePolicy(): ContentSecurityPolicy {
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedScriptDomain(domain: self::OFFICE_JS_HOST);
		$policy->addAllowedConnectDomain(domain: self::OFFICE_JS_HOST);
		foreach (self::OUTLOOK_HOSTS as $host) {
			$policy->addAllowedFrameAncestorDomain(domain: $host);
		}

		return $policy;

	}//end panePolicy()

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

	/**
	 * The add-in manifest XML.
	 *
	 * @return string
	 */
	private function manifestXml(): string {
		$pane = $this->urlGenerator->linkToRouteAbsolute('integriq.outlookAddin.pane');
		$base = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');
		$icon = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppIdentity::APP_ID, 'outlook-addin-64.png'));
		$iconLarge = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppIdentity::APP_ID, 'outlook-addin-128.png'));
		$id = $this->addinId();
		$name = 'Integriq';
		$description = $this->l->t('Send the open mail to Integriq intake.');

		$xml = new \DOMDocument('1.0', 'UTF-8');
		$xml->formatOutput = true;
		$root = $xml->createElementNS(self::MANIFEST_NS, 'OfficeApp');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
		$root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'MailApp');
		$xml->appendChild($root);

		$this->child(doc: $xml, parent: $root, name: 'Id', text: $id);
		$this->child(doc: $xml, parent: $root, name: 'Version', text: '1.0.0.0');
		$this->child(doc: $xml, parent: $root, name: 'ProviderName', text: 'Conduction');
		$this->child(doc: $xml, parent: $root, name: 'DefaultLocale', text: 'en-US');
		$this->valued(doc: $xml, parent: $root, name: 'DisplayName', value: $name);
		$this->valued(doc: $xml, parent: $root, name: 'Description', value: $description);
		$this->valued(doc: $xml, parent: $root, name: 'IconUrl', value: $icon);
		$this->valued(doc: $xml, parent: $root, name: 'HighResolutionIconUrl', value: $iconLarge);
		$this->valued(doc: $xml, parent: $root, name: 'SupportUrl', value: $base);

		$domains = $xml->createElementNS(self::MANIFEST_NS, 'AppDomains');
		$this->child(doc: $xml, parent: $domains, name: 'AppDomain', text: $base);
		$root->appendChild($domains);

		$hosts = $xml->createElementNS(self::MANIFEST_NS, 'Hosts');
		$host = $xml->createElementNS(self::MANIFEST_NS, 'Host');
		$host->setAttribute('Name', 'Mailbox');
		$hosts->appendChild($host);
		$root->appendChild($hosts);

		$requirements = $xml->createElementNS(self::MANIFEST_NS, 'Requirements');
		$sets = $xml->createElementNS(self::MANIFEST_NS, 'Sets');
		$set = $xml->createElementNS(self::MANIFEST_NS, 'Set');
		$set->setAttribute('Name', 'Mailbox');
		$set->setAttribute('MinVersion', '1.1');
		$sets->appendChild($set);
		$requirements->appendChild($sets);
		$root->appendChild($requirements);

		$form = $xml->createElementNS(self::MANIFEST_NS, 'FormSettings');
		$read = $xml->createElementNS(self::MANIFEST_NS, 'Form');
		$read->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'ItemRead');
		$desktop = $xml->createElementNS(self::MANIFEST_NS, 'DesktopSettings');
		$this->valued(doc: $xml, parent: $desktop, name: 'SourceLocation', value: $pane);
		$this->child(doc: $xml, parent: $desktop, name: 'RequestedHeight', text: '360');
		$read->appendChild($desktop);
		$form->appendChild($read);
		$root->appendChild($form);

		$this->child(doc: $xml, parent: $root, name: 'Permissions', text: 'ReadItem');

		$rule = $xml->createElementNS(self::MANIFEST_NS, 'Rule');
		$rule->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'ItemIs');
		$rule->setAttribute('ItemType', 'Message');
		$rule->setAttribute('FormType', 'Read');
		$root->appendChild($rule);

		$this->child(doc: $xml, parent: $root, name: 'DisableEntityHighlighting', text: 'true');

		return (string)$xml->saveXML();

	}//end manifestXml()

	/**
	 * A stable GUID for this instance's add-in.
	 *
	 * @return string
	 */
	private function addinId(): string {
		$seed = (string)$this->config->getSystemValueString('instanceid', '') . '|integriq-outlook-add-in';
		$hash = md5($seed);

		return sprintf(
			'%s-%s-%s-%s-%s',
			substr($hash, 0, 8),
			substr($hash, 8, 4),
			'4' . substr($hash, 13, 3),
			dechex((hexdec($hash[16]) & 0x3) | 0x8) . substr($hash, 17, 3),
			substr($hash, 20, 12)
		);

	}//end addinId()

	/**
	 * Append an element with text.
	 *
	 * @param \DOMDocument $doc The document.
	 * @param \DOMElement $parent The parent.
	 * @param string $name The element name.
	 * @param string $text Its text.
	 *
	 * @return void
	 */
	private function child(\DOMDocument $doc, \DOMElement $parent, string $name, string $text): void {
		$element = $doc->createElementNS(self::MANIFEST_NS, $name);
		$element->appendChild($doc->createTextNode($text));
		$parent->appendChild($element);

	}//end child()

	/**
	 * Append an element carrying a `DefaultValue` attribute.
	 *
	 * @param \DOMDocument $doc The document.
	 * @param \DOMElement $parent The parent.
	 * @param string $name The element name.
	 * @param string $value Its default value.
	 *
	 * @return void
	 */
	private function valued(\DOMDocument $doc, \DOMElement $parent, string $name, string $value): void {
		$element = $doc->createElementNS(self::MANIFEST_NS, $name);
		$element->setAttribute('DefaultValue', $value);
		$parent->appendChild($element);

	}//end valued()
}//end class

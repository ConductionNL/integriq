<?php

/**
 * Integriq OfficeAddinController.
 *
 * The Word and Excel add-in: the manifest an administrator deploys through
 * Microsoft 365 centralized deployment, and the task pane Word and Excel
 * frame. The pane signs in through Nextcloud login flow v2, as the Outlook
 * pane does, and sends the open document to {@see OfficeIntakeController}.
 *
 * The manifest is a sibling of the Outlook add-in's
 * ({@see \OCA\Integriq\Service\Mail\OutlookAddinManifest}): a TaskPaneApp for
 * the Document and Workbook hosts instead of a MailApp, with its own stable id
 * per instance, reading the open document and nothing else.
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

use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use XMLWriter;

/**
 * Serves the Word and Excel add-in: its manifest and its pane.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */
class OfficeAddinController extends Controller {

	/**
	 * The Office add-in manifest namespace (the same as the Outlook add-in's).
	 *
	 * @var string
	 */
	public const MANIFEST_NS = 'http://schemas.microsoft.com/office/appforoffice/1.1';

	/**
	 * Where Office.js is served from: the only script host the pane allows
	 * (src/office/pane.js loads it from there).
	 *
	 * @var string
	 */
	public const OFFICE_JS_HOST = 'https://appsforoffice.microsoft.com';

	/**
	 * The route of the pane the manifest points at.
	 *
	 * @var string
	 */
	public const PANE_ROUTE = 'integriq.officeAddin.pane';

	/**
	 * The Office hosts the add-in loads in: Word (Document) and Excel (Workbook).
	 *
	 * @var array<int,string>
	 */
	public const HOSTS = ['Document', 'Workbook'];

	/**
	 * Where Word and Excel on the web frame a task pane from.
	 *
	 * @var array<int,string>
	 */
	public const OFFICE_WEB_HOSTS = [
		'https://*.officeapps.live.com',
		'https://*.office.com',
		'https://*.sharepoint.com',
		'https://onedrive.live.com',
	];


	/**
	 * Constructor.
	 *
	 * @param IRequest      $request      The request.
	 * @param IConfig       $config       For the instance id the add-in id derives from.
	 * @param IURLGenerator $urlGenerator For the pane and icon addresses.
	 * @param IL10N         $l            For the description and the pane's strings.
	 */
	public function __construct(
		IRequest $request,
		private readonly IConfig $config,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: 'integriq', request: $request);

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
			data: $this->manifestXml(),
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
			appName: $this->appName,
			templateName: 'office-pane',
			params: [
				'strings' => $this->paneStrings(),
			],
			renderAs: TemplateResponse::RENDER_AS_BASE
		);
		$response->setContentSecurityPolicy(csp: $this->panePolicy());

		return $response;

	}//end pane()

	/**
	 * The manifest XML.
	 *
	 * @return string The manifest.
	 */
	private function manifestXml(): string {
		$base = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');

		$xml = new XMLWriter();
		$xml->openMemory();
		$xml->setIndent(true);
		$xml->startDocument('1.0', 'UTF-8');
		$xml->startElementNs(null, 'OfficeApp', self::MANIFEST_NS);
		$xml->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
		$xml->writeAttribute('xsi:type', 'TaskPaneApp');

		$xml->writeElement('Id', $this->addinId());
		$xml->writeElement('Version', '1.0.0.0');
		$xml->writeElement('ProviderName', 'Conduction');
		$xml->writeElement('DefaultLocale', 'en-US');
		$this->valued(xml: $xml, name: 'DisplayName', value: 'Integriq');
		$this->valued(xml: $xml, name: 'Description', value: $this->l->t('Send the open document to Integriq intake.'));
		$this->valued(xml: $xml, name: 'IconUrl', value: $this->image(name: 'outlook-addin-64.png'));
		$this->valued(xml: $xml, name: 'HighResolutionIconUrl', value: $this->image(name: 'outlook-addin-128.png'));
		$this->valued(xml: $xml, name: 'SupportUrl', value: $base);

		$xml->startElement('AppDomains');
		$xml->writeElement('AppDomain', $base);
		$xml->endElement();

		$xml->startElement('Hosts');
		foreach (self::HOSTS as $name) {
			$xml->startElement('Host');
			$xml->writeAttribute('Name', $name);
			$xml->endElement();
		}

		$xml->endElement();

		// The File requirement set offers getFileAsync, which is how the pane
		// reads the whole document; a host without it does not load the add-in.
		$xml->startElement('Requirements');
		$xml->startElement('Sets');
		$xml->startElement('Set');
		$xml->writeAttribute('Name', 'File');
		$xml->writeAttribute('MinVersion', '1.1');
		$xml->endElement();
		$xml->endElement();
		$xml->endElement();

		$xml->startElement('DefaultSettings');
		$this->valued(xml: $xml, name: 'SourceLocation', value: $this->urlGenerator->linkToRouteAbsolute(self::PANE_ROUTE));
		$xml->endElement();

		$xml->writeElement('Permissions', 'ReadDocument');
		$xml->endElement();
		$xml->endDocument();

		return $xml->outputMemory();

	}//end manifestXml()

	/**
	 * The pane's policy: Office.js from Microsoft, framed only by Word and Excel.
	 *
	 * The desktop applications host the pane in a web view with no frame
	 * ancestor; on the web it is framed by the Office hosts listed here, and
	 * by nothing else.
	 *
	 * @return ContentSecurityPolicy The policy.
	 */
	private function panePolicy(): ContentSecurityPolicy {
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedScriptDomain(domain: self::OFFICE_JS_HOST);
		$policy->addAllowedConnectDomain(domain: self::OFFICE_JS_HOST);
		foreach (self::OFFICE_WEB_HOSTS as $host) {
			$policy->addAllowedFrameAncestorDomain(domain: $host);
		}

		return $policy;

	}//end panePolicy()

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

	/**
	 * A stable add-in id for this instance, distinct from the Outlook add-in's.
	 *
	 * @return string A version 4 shaped GUID.
	 */
	private function addinId(): string {
		$hash = md5((string)$this->config->getSystemValueString('instanceid', '') . '|integriq-office-document-add-in');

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
	 * The absolute address of one of the app's images.
	 *
	 * @param string $name The image file name.
	 *
	 * @return string The address.
	 */
	private function image(string $name): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath($this->appName, $name));

	}//end image()

	/**
	 * Write one manifest element whose value is its DefaultValue attribute.
	 *
	 * @param XMLWriter $xml   The manifest being written.
	 * @param string    $name  The element name.
	 * @param string    $value The DefaultValue.
	 *
	 * @return void
	 */
	private function valued(XMLWriter $xml, string $name, string $value): void {
		$xml->startElement($name);
		$xml->writeAttribute('DefaultValue', $value);
		$xml->endElement();

	}//end valued()
}//end class

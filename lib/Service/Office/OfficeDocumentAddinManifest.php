<?php

/**
 * Integriq OfficeDocumentAddinManifest.
 *
 * The add-in manifest for the Word and Excel task pane, and the content
 * security policy and strings of the pane it points at. A sibling of the Outlook add-in
 * ({@see \OCA\Integriq\Service\Mail\OutlookAddinManifest}): a TaskPaneApp for
 * the Document and Workbook hosts instead of a MailApp, with its own stable
 * id per instance, reading the open document and nothing else.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Office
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

namespace OCA\Integriq\Service\Office;

use DOMDocument;
use DOMElement;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Mail\OutlookAddinManifest;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Builds the Word and Excel add-in manifest and the pane's policy.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */
class OfficeDocumentAddinManifest {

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
	 * @param IConfig       $config       For the instance id the add-in id derives from.
	 * @param IURLGenerator $urlGenerator For the pane and icon addresses.
	 * @param IL10N         $l            For the description and the pane's strings.
	 */
	public function __construct(
		private readonly IConfig $config,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
	) {

	}//end __construct()

	/**
	 * The manifest XML.
	 *
	 * @return string The manifest.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function xml(): string {
		$base = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');

		$xml = new DOMDocument('1.0', 'UTF-8');
		$xml->formatOutput = true;
		$root = $xml->createElementNS(OutlookAddinManifest::MANIFEST_NS, 'OfficeApp');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
		$root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'TaskPaneApp');
		$xml->appendChild($root);

		$this->element(parent: $root, name: 'Id', text: $this->addinId());
		$this->element(parent: $root, name: 'Version', text: '1.0.0.0');
		$this->element(parent: $root, name: 'ProviderName', text: 'Conduction');
		$this->element(parent: $root, name: 'DefaultLocale', text: 'en-US');
		$this->element(parent: $root, name: 'DisplayName', value: 'Integriq');
		$this->element(parent: $root, name: 'Description', value: $this->l->t('Send the open document to Integriq intake.'));
		$this->element(parent: $root, name: 'IconUrl', value: $this->image(name: 'outlook-addin-64.png'));
		$this->element(parent: $root, name: 'HighResolutionIconUrl', value: $this->image(name: 'outlook-addin-128.png'));
		$this->element(parent: $root, name: 'SupportUrl', value: $base);

		$domains = $this->element(parent: $root, name: 'AppDomains');
		$this->element(parent: $domains, name: 'AppDomain', text: $base);

		$hosts = $this->element(parent: $root, name: 'Hosts');
		foreach (self::HOSTS as $name) {
			$this->element(parent: $hosts, name: 'Host')->setAttribute('Name', $name);
		}

		// The File requirement set offers getFileAsync, which is how the pane
		// reads the whole document; a host without it does not load the add-in.
		$sets = $this->element(parent: $this->element(parent: $root, name: 'Requirements'), name: 'Sets');
		$set = $this->element(parent: $sets, name: 'Set');
		$set->setAttribute('Name', 'File');
		$set->setAttribute('MinVersion', '1.1');

		$defaults = $this->element(parent: $root, name: 'DefaultSettings');
		$this->element(parent: $defaults, name: 'SourceLocation', value: $this->urlGenerator->linkToRouteAbsolute(self::PANE_ROUTE));

		$this->element(parent: $root, name: 'Permissions', text: 'ReadDocument');

		return (string)$xml->saveXML();

	}//end xml()

	/**
	 * The pane's policy: Office.js from Microsoft, framed only by Word and Excel.
	 *
	 * The desktop applications host the pane in a web view with no frame
	 * ancestor; on the web it is framed by the Office hosts listed here, and
	 * by nothing else.
	 *
	 * @return ContentSecurityPolicy The policy.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function panePolicy(): ContentSecurityPolicy {
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedScriptDomain(domain: OutlookAddinManifest::OFFICE_JS_HOST);
		$policy->addAllowedConnectDomain(domain: OutlookAddinManifest::OFFICE_JS_HOST);
		foreach (self::OFFICE_WEB_HOSTS as $host) {
			$policy->addAllowedFrameAncestorDomain(domain: $host);
		}

		return $policy;

	}//end panePolicy()

	/**
	 * The pane's strings, translated here so the pane needs no l10n script.
	 *
	 * @return array<string,string> The strings by key.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function paneStrings(): array {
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
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppIdentity::APP_ID, $name));

	}//end image()

	/**
	 * Append one manifest element, with text or a DefaultValue.
	 *
	 * @param DOMElement  $parent The parent element.
	 * @param string      $name   The element name.
	 * @param string|null $text   The text content, if any.
	 * @param string|null $value  The DefaultValue attribute, if any.
	 *
	 * @return DOMElement The new element.
	 */
	private function element(DOMElement $parent, string $name, ?string $text = null, ?string $value = null): DOMElement {
		$doc = $parent->ownerDocument;
		$element = $doc->createElementNS(OutlookAddinManifest::MANIFEST_NS, $name);
		if ($text !== null) {
			$element->appendChild($doc->createTextNode($text));
		}

		if ($value !== null) {
			$element->setAttribute('DefaultValue', $value);
		}

		$parent->appendChild($element);

		return $element;

	}//end element()
}//end class

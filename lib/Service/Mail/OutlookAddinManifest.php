<?php

/**
 * Outlook add-in manifest.
 *
 * Writes the Office add-in manifest an administrator deploys through
 * Microsoft 365 centralized deployment: a mail app that reads the open
 * message, whose task pane is this instance's `/outlook/pane` route. The
 * add-in id is derived from the instance id, so downloading the manifest
 * again yields the same add-in, not a second one.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Mail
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

namespace OCA\Integriq\Service\Mail;

use DOMDocument;
use DOMElement;
use OCA\Integriq\Kernel\AppIdentity;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * The Office add-in manifest for this instance.
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 */
class OutlookAddinManifest {

	/**
	 * The Office add-in manifest namespace.
	 *
	 * @var string
	 */
	public const MANIFEST_NS = 'http://schemas.microsoft.com/office/appforoffice/1.1';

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
	 * The route the task pane is served on.
	 *
	 * @var string
	 */
	public const PANE_ROUTE = 'integriq.outlookAddin.pane';

	/**
	 * Constructor.
	 *
	 * @param IConfig $config Reads the instance id the add-in id derives from.
	 * @param IURLGenerator $urlGenerator Builds this instance's absolute URLs.
	 * @param IL10N $l Translations.
	 */
	public function __construct(
		private readonly IConfig $config,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
	) {

	}//end __construct()

	/**
	 * The add-in manifest XML.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	public function xml(): string {
		$pane = $this->urlGenerator->linkToRouteAbsolute(self::PANE_ROUTE);
		$base = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');
		$icon = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppIdentity::APP_ID, 'outlook-addin-64.png'));
		$iconLarge = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppIdentity::APP_ID, 'outlook-addin-128.png'));
		$id = $this->addinId();
		$description = $this->l->t('Send the open mail to Integriq intake.');

		$xml = new DOMDocument('1.0', 'UTF-8');
		$xml->formatOutput = true;
		$root = $xml->createElementNS(self::MANIFEST_NS, 'OfficeApp');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
		$root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'MailApp');
		$xml->appendChild($root);

		$this->appendIdentity(
			doc: $xml,
			root: $root,
			values: ['id' => $id, 'description' => $description, 'icon' => $icon, 'iconLarge' => $iconLarge, 'base' => $base]
		);

		$this->appendHostRequirements(doc: $xml, root: $root, base: $base);

		$this->appendReadForm(doc: $xml, root: $root, pane: $pane);

		$this->child(doc: $xml, parent: $root, name: 'Permissions', text: 'ReadItem');

		$this->appendReadRule(doc: $xml, root: $root);

		$this->child(doc: $xml, parent: $root, name: 'DisableEntityHighlighting', text: 'true');

		return (string)$xml->saveXML();

	}//end xml()

	/**
	 * Append the add-in's identity: id, version, provider, names, icons and support URL.
	 *
	 * @param DOMDocument $doc  The manifest document.
	 * @param DOMElement  $root The OfficeApp element.
	 * @param array<string, string> $values id, description, icon, iconLarge and base.
	 * @return void
	 */
	private function appendIdentity(DOMDocument $doc, DOMElement $root, array $values): void {
		$v = $values;
		$this->child(doc: $doc, parent: $root, name: 'Id', text: $v['id']);
		$this->child(doc: $doc, parent: $root, name: 'Version', text: '1.0.0.0');
		$this->child(doc: $doc, parent: $root, name: 'ProviderName', text: 'Conduction');
		$this->child(doc: $doc, parent: $root, name: 'DefaultLocale', text: 'en-US');
		$this->valued(doc: $doc, parent: $root, name: 'DisplayName', value: 'Integriq');
		$this->valued(doc: $doc, parent: $root, name: 'Description', value: $v['description']);
		$this->valued(doc: $doc, parent: $root, name: 'IconUrl', value: $v['icon']);
		$this->valued(doc: $doc, parent: $root, name: 'HighResolutionIconUrl', value: $v['iconLarge']);
		$this->valued(doc: $doc, parent: $root, name: 'SupportUrl', value: $v['base']);
	}//end appendIdentity()

	/**
	 * Append the app domain, the Mailbox host and the Mailbox 1.1 requirement.
	 *
	 * @param DOMDocument $doc  The manifest document.
	 * @param DOMElement  $root The OfficeApp element.
	 * @param string      $base The instance base URL.
	 * @return void
	 */
	private function appendHostRequirements(DOMDocument $doc, DOMElement $root, string $base): void {
		$domains = $doc->createElementNS(self::MANIFEST_NS, 'AppDomains');
		$this->child(doc: $doc, parent: $domains, name: 'AppDomain', text: $base);
		$root->appendChild($domains);

		$hosts = $doc->createElementNS(self::MANIFEST_NS, 'Hosts');
		$host = $doc->createElementNS(self::MANIFEST_NS, 'Host');
		$host->setAttribute('Name', 'Mailbox');
		$hosts->appendChild($host);
		$root->appendChild($hosts);

		$requirements = $doc->createElementNS(self::MANIFEST_NS, 'Requirements');
		$sets = $doc->createElementNS(self::MANIFEST_NS, 'Sets');
		$set = $doc->createElementNS(self::MANIFEST_NS, 'Set');
		$set->setAttribute('Name', 'Mailbox');
		$set->setAttribute('MinVersion', '1.1');
		$sets->appendChild($set);
		$requirements->appendChild($sets);
		$root->appendChild($requirements);
	}//end appendHostRequirements()

	/**
	 * Append the read-form settings pointing at the task pane.
	 *
	 * @param DOMDocument $doc  The manifest document.
	 * @param DOMElement  $root The OfficeApp element.
	 * @param string      $pane The task pane URL.
	 * @return void
	 */
	private function appendReadForm(DOMDocument $doc, DOMElement $root, string $pane): void {
		$form = $doc->createElementNS(self::MANIFEST_NS, 'FormSettings');
		$read = $doc->createElementNS(self::MANIFEST_NS, 'Form');
		$read->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'ItemRead');
		$desktop = $doc->createElementNS(self::MANIFEST_NS, 'DesktopSettings');
		$this->valued(doc: $doc, parent: $desktop, name: 'SourceLocation', value: $pane);
		$this->child(doc: $doc, parent: $desktop, name: 'RequestedHeight', text: '360');
		$read->appendChild($desktop);
		$form->appendChild($read);
		$root->appendChild($form);
	}//end appendReadForm()

	/**
	 * Append the rule that shows the add-in on a read message.
	 *
	 * @param DOMDocument $doc  The manifest document.
	 * @param DOMElement  $root The OfficeApp element.
	 * @return void
	 */
	private function appendReadRule(DOMDocument $doc, DOMElement $root): void {
		$rule = $doc->createElementNS(self::MANIFEST_NS, 'Rule');
		$rule->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'ItemIs');
		$rule->setAttribute('ItemType', 'Message');
		$rule->setAttribute('FormType', 'Read');
		$root->appendChild($rule);
	}//end appendReadRule()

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
	 * @param DOMDocument $doc The document.
	 * @param DOMElement $parent The parent.
	 * @param string $name The element name.
	 * @param string $text Its text.
	 *
	 * @return void
	 */
	private function child(DOMDocument $doc, DOMElement $parent, string $name, string $text): void {
		$element = $doc->createElementNS(self::MANIFEST_NS, $name);
		$element->appendChild($doc->createTextNode($text));
		$parent->appendChild($element);

	}//end child()

	/**
	 * Append an element carrying a `DefaultValue` attribute.
	 *
	 * @param DOMDocument $doc The document.
	 * @param DOMElement $parent The parent.
	 * @param string $name The element name.
	 * @param string $value Its default value.
	 *
	 * @return void
	 */
	private function valued(DOMDocument $doc, DOMElement $parent, string $name, string $value): void {
		$element = $doc->createElementNS(self::MANIFEST_NS, $name);
		$element->setAttribute('DefaultValue', $value);
		$parent->appendChild($element);

	}//end valued()
	/**
	 * The pane's policy: Office.js from Microsoft, framed by Outlook.
	 *
	 * @return ContentSecurityPolicy
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	public function panePolicy(): ContentSecurityPolicy {
		$policy = new ContentSecurityPolicy();
		$policy->addAllowedScriptDomain(domain: self::OFFICE_JS_HOST);
		$policy->addAllowedConnectDomain(domain: self::OFFICE_JS_HOST);
		foreach (self::OUTLOOK_HOSTS as $host) {
			$policy->addAllowedFrameAncestorDomain(domain: $host);
		}

		return $policy;

	}//end panePolicy()
}//end class

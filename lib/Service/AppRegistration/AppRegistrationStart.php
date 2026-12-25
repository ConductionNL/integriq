<?php

/**
 * Starts a provider app registration: the manifest and where the browser posts it.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AppRegistration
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

namespace OCA\Integriq\Service\AppRegistration;

use InvalidArgumentException;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IConfig;
use OCP\IURLGenerator;

/**
 * `configuration.registration` of a source says what the provider needs:
 *
 * - `manifestTemplate`: the app manifest; every text in it is a template over `name`, `homepage`,
 *   `callbackUrl` and `webhookUrl`. `manifestField` names the form field it is posted in (default `manifest`).
 * - `webhookFlow`: the flow whose webhook trigger address is `webhookUrl`; `dropWhenWebhookPrivate` lists
 *   the manifest keys left out when that address is not reachable from the internet.
 * - `createUrl` (a personal app) and `orgCreateUrl` (an organisation's app): templates over `state` and
 *   `organization`; `ownerPattern` checks the organisation name, and `ownerCheck` (optional: `url`, a template
 *   over `organization`, with `field`, `equals` and `label`) asks the provider whether it is an organisation.
 * - `defaultName` (a template over `instanceName`) and `nameMaxLength`.
 *
 * The callback address is integriq's generic callback route for this source.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
final class AppRegistrationStart {
	/**
	 * Constructor.
	 *
	 * @param AppRegistrationNonce $nonces    Issues the nonce.
	 * @param WebhookTemplates     $templates Renders the manifest and the URLs.
	 * @param WebhookFlows         $flows     The flow whose hook address the manifest carries.
	 * @param IURLGenerator        $urls      The callback route and the homepage.
	 * @param IConfig              $config    The instance name.
	 * @param OwnerCheck           $owners    Asks the provider whether an organisation exists.
	 */
	public function __construct(
		private readonly AppRegistrationNonce $nonces,
		private readonly WebhookTemplates $templates,
		private readonly WebhookFlows $flows,
		private readonly IURLGenerator $urls,
		private readonly IConfig $config,
		private readonly OwnerCheck $owners,
	) {
	}//end __construct()

	/**
	 * Start a registration.
	 *
	 * @param ObjectEntity         $source The source with `configuration.registration`.
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $form   `ownerType` (`organization` or `user`), `organization` and `name`.
	 *
	 * @return array{action: string, manifest: string, manifestField: string, webhookActive: bool}
	 *
	 * @throws InvalidArgumentException When the source has no registration or the form is unusable.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function start(ObjectEntity $source, string $userId, array $form): array {
		$registration = new RegistrationConfig(source: $source);
		$sourceId     = (string) $source->getUuid();
		$name         = $this->name(registration: $registration, given: trim((string) ($form['name'] ?? '')));
		$webhookUrl   = $this->webhookUrl(registration: $registration, organisation: $source->getOrganisation());
		$manifest     = $this->templates->render(
			request: $registration->section(name: 'manifestTemplate'),
			context: [
				'name'        => $name,
				'homepage'    => $this->urls->getAbsoluteURL('/'),
				'callbackUrl' => $this->callbackUrl(sourceId: $sourceId),
				'webhookUrl'  => $webhookUrl,
			]
		);
		$webhookActive = (new PublicUrl())->isPublic(url: $webhookUrl);
		if ($webhookActive === false) {
			foreach ($registration->list(name: 'dropWhenWebhookPrivate') as $key) {
				unset($manifest[$key]);
			}
		}

		$state = $this->nonces->issue(userId: $userId, sourceId: $sourceId, now: time());

		return [
			'action'        => $this->action(registration: $registration, form: $form, state: $state),
			'manifest'      => (string) json_encode($manifest, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
			'manifestField' => $registration->text(name: 'manifestField', default: 'manifest'),
			'webhookActive' => $webhookActive,
		];
	}//end start()

	/**
	 * The absolute callback address of a source's registration.
	 *
	 * @param string $sourceId The source uuid.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function callbackUrl(string $sourceId): string {
		return $this->urls->linkToRouteAbsolute('integriq.appRegistration.callback', ['id' => $sourceId]);
	}//end callbackUrl()

	/**
	 * The app name the administrator typed, or the default name, within the length the provider takes.
	 *
	 * @param RegistrationConfig $registration The registration.
	 * @param string             $given        The typed name.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the name is too long.
	 */
	private function name(RegistrationConfig $registration, string $given): string {
		$name = $given;
		if ($name === '') {
			$instance = trim((string) $this->config->getAppValue('theming', 'name', 'Nextcloud'));
			if ($instance === '') {
				$instance = 'Nextcloud';
			}

			$rendered = $this->templates->render(
				request: ['name' => $registration->text(name: 'defaultName', default: '{{ instanceName }}')],
				context: ['instanceName' => mb_substr($instance, 0, 25)]
			);
			$name     = trim((string) $rendered['name']);
		}

		$max = (int) $registration->text(name: 'nameMaxLength', default: '100');
		if ($name === '' || mb_strlen($name) > $max) {
			throw new InvalidArgumentException(message: 'The app name must be 1 to '.$max.' characters.');
		}

		return $name;
	}//end name()

	/**
	 * The hook address of the registration's webhook flow, or '' without one.
	 *
	 * @param RegistrationConfig $registration The registration.
	 * @param string|null        $organisation The source's organisation, in which a flow slug is looked up.
	 *
	 * @return string
	 */
	private function webhookUrl(RegistrationConfig $registration, ?string $organisation): string {
		$flowId = $registration->text(name: 'webhookFlow', default: '');
		if ($flowId === '') {
			return '';
		}

		return (string) ($this->flows->find(flowId: $flowId, organisation: $organisation)['hookUrl'] ?? '');
	}//end webhookUrl()

	/**
	 * Where the browser posts the manifest: an organisation's or the personal app settings.
	 *
	 * @param RegistrationConfig   $registration The registration.
	 * @param array<string, mixed> $form         The start form.
	 * @param string               $state        The nonce.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the owner is not usable.
	 */
	private function action(RegistrationConfig $registration, array $form, string $state): string {
		$ownerType = (string) ($form['ownerType'] ?? 'organization');
		$template  = 'createUrl';
		$context   = ['state' => rawurlencode($state), 'organization' => ''];
		if ($ownerType !== 'user') {
			$template                = 'orgCreateUrl';
			$context['organization'] = rawurlencode($this->organization(registration: $registration, form: $form));
		}

		$rendered = $this->templates->render(request: ['url' => $registration->text(name: $template, default: '')], context: $context);
		$action   = (string) ($rendered['url'] ?? '');
		if (str_starts_with($action, 'https://') === false) {
			throw new InvalidArgumentException(message: 'The registration of this source names no https address to create the app at.');
		}

		return $action;
	}//end action()

	/**
	 * The organisation the form names, checked against `ownerPattern` and, when configured, `ownerCheck`.
	 *
	 * @param RegistrationConfig   $registration The registration.
	 * @param array<string, mixed> $form         The start form.
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the owner is not usable or not an organisation.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
	 */
	private function organization(RegistrationConfig $registration, array $form): string {
		$organization = trim((string) ($form['organization'] ?? ''));
		$pattern      = $registration->text(name: 'ownerPattern', default: '/^[A-Za-z0-9._-]{1,100}$/');
		if (($form['ownerType'] ?? 'organization') !== 'organization' || preg_match($pattern, $organization) !== 1) {
			throw new InvalidArgumentException(message: 'Name an organisation, or choose your personal account.');
		}

		$this->checkOwner(registration: $registration, organization: $organization);

		return $organization;
	}//end organization()

	/**
	 * Ask the provider whether the organisation exists, when the registration configures `ownerCheck`.
	 *
	 * @param RegistrationConfig $registration The registration.
	 * @param string             $organization The typed organisation.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the owner is not an organisation or could not be checked.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
	 */
	private function checkOwner(RegistrationConfig $registration, string $organization): void {
		$rule = $registration->section(name: 'ownerCheck');
		if ($rule === []) {
			return;
		}

		$rendered    = $this->templates->render(
			request: ['url' => (string) ($rule['url'] ?? '')],
			context: ['organization' => rawurlencode($organization)]
		);
		$rule['url'] = (string) ($rendered['url'] ?? '');
		$this->owners->assert(rule: $rule, owner: $organization);
	}//end checkOwner()
}//end class

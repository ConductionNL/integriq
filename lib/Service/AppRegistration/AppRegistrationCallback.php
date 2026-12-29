<?php

/**
 * Completes a provider app registration when the provider sends the browser back.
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

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use RuntimeException;
use SensitiveParameter;

/**
 * The provider calls back twice, both times on the same integriq route:
 *
 * 1. After the app was created, with `code` and `state`. The nonce is checked first, then the code is
 *    exchanged at `conversion` (`method`, `url` and `headers` templates over `code`, `expect` status,
 *    `codePattern`). The answer's fields named in `credential.fieldMap` (field => answer path, plus
 *    `credential.defaults`, `credential.required`) become one broker credential (`credential.provider`,
 *    `credential.name`), referenced from the source at `credential.writeTo` (default
 *    `authentication.credential`). The public `facts` (field => answer path) and the credential id
 *    go into `registration.state`. The browser goes on to `install.urlTemplate` (over `facts`).
 * 2. After the app was installed, with `install.callbackParam` and the `state` the browser was sent off
 *    with (a fresh nonce, put on the install URL after step 1 and used once). Without a valid `state` nothing is
 *    stored, so a link on another site cannot make the browser write an installation id. The callback value
 *    (checked against `install.pattern`) is written into `install.credentialField` of that credential.
 *
 * No secret is returned, logged or written to the source; an error names the step, never a value.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
final class AppRegistrationCallback {
	/**
	 * The HTTP client for the code exchange.
	 *
	 * @var ClientInterface
	 */
	private readonly ClientInterface $http;

	/**
	 * Constructor.
	 *
	 * @param AppRegistrationNonce       $nonces      Checks the nonce.
	 * @param AppRegistrationCredentials $credentials Mints and completes the credential.
	 * @param WebhookTemplates           $templates   Renders the requests and URLs.
	 * @param ConnectionStoreInterface    $store         Writes the state onto the source.
	 * @param AppRegistrationOrganisation $organisations The organisation the credential belongs to.
	 * @param AppRegistrationDisconnect   $disconnector  Forgets a registered app.
	 * @param ClientInterface|null        $http          The HTTP client; a plain one when null.
	 */
	public function __construct(
		private readonly AppRegistrationNonce $nonces,
		private readonly AppRegistrationCredentials $credentials,
		private readonly WebhookTemplates $templates,
		private readonly ConnectionStoreInterface $store,
		private readonly AppRegistrationOrganisation $organisations,
		private readonly AppRegistrationDisconnect $disconnector,
		?ClientInterface $http=null,
	) {
		$this->http = ($http ?? new Client(['timeout' => 30]));
	}//end __construct()

	/**
	 * Handle a callback.
	 *
	 * @param ObjectEntity         $source The source, read raw.
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $query  The query the provider sent.
	 *
	 * @return array{outcome: string, redirect: string} `created` (redirect to install, or '') or `installed`.
	 *
	 * @throws RuntimeException With the reason when a step fails.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function handle(ObjectEntity $source, string $userId, array $query): array {
		try {
			$registration = new RegistrationConfig(source: $source);
		} catch (\InvalidArgumentException $exception) {
			throw new RuntimeException(message: $exception->getMessage());
		}

		$install = $registration->section(name: 'install');
		$param   = (string) ($install['callbackParam'] ?? '');
		if ($param !== '' && ($query[$param] ?? null) !== null && ($query['code'] ?? null) === null) {
			$this->nonces->consume(userId: $userId, sourceId: (string) $source->getUuid(), state: ($query['state'] ?? null), now: time());

			return $this->install(source: $source, registration: $registration, userId: $userId, value: $query[$param]);
		}

		return $this->convert(source: $source, registration: $registration, userId: $userId, query: $query);
	}//end handle()

	/**
	 * Connect an app the administrator created by hand: the form carries the credential's
	 * own fields (the names of `credential.fieldMap` and `credential.defaults`), which are
	 * stored in one broker credential and referenced from the source like a registered app.
	 *
	 * @param ObjectEntity         $source The source declaring an app registration.
	 * @param string               $userId The administrator, who owns the credential.
	 * @param array<string, mixed> $form   The submitted fields.
	 *
	 * @return array{outcome: string, redirect: string}
	 *
	 * @throws RuntimeException When a required field is missing.
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function manual(ObjectEntity $source, string $userId, #[SensitiveParameter] array $form): array {
		$registration = new RegistrationConfig(source: $source);
		$credential   = $registration->section(name: 'credential');
		$fields       = array_map('strval', (array) ($credential['defaults'] ?? []));
		$names        = array_merge(array_keys((array) ($credential['fieldMap'] ?? [])), array_keys($fields));
		foreach ($names as $name) {
			$value = ($form[$name] ?? null);
			if (is_scalar($value) === true && trim((string) $value) !== '') {
				$fields[(string) $name] = trim((string) $value);
			}
		}

		foreach ((array) ($credential['required'] ?? []) as $field) {
			if (($fields[(string) $field] ?? '') === '') {
				throw new RuntimeException(message: 'Fill in '.$field.'.');
			}
		}

		$facts        = array_intersect_key($fields, ['appId' => true, 'installationId' => true]);
		$named        = $this->named(credential: $credential, facts: $facts);
		$owner        = $this->organisations->ownerFor(source: $source, userId: $userId);
		$credentialId = $this->credentials->mint(owner: $owner, name: $named['name'], provider: $named['provider'], fields: $fields);

		$state = ['credentialId' => $credentialId, 'facts' => $facts, 'installed' => (($fields['installationId'] ?? '') !== ''), 'manual' => true];
		$this->saveState(source: $source, state: $state, writeTo: (string) ($credential['writeTo'] ?? 'authentication.credential'));

		return ['outcome' => 'connected', 'redirect' => ''];
	}//end manual()

	/**
	 * Disconnect the source from the app it registered: the credential is forgotten at its scope
	 * and the registration state and credential reference are cleared.
	 *
	 * @param ObjectEntity $source The source, read raw.
	 *
	 * @return array{disconnected: bool, credentialRemoved: bool, brokerMessage: string}
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-registered-app-credential-belongs-to-an-organisation-req-par-002
	 */
	public function disconnect(ObjectEntity $source): array {
		return $this->disconnector->disconnect(source: $source);
	}//end disconnect()

	/**
	 * Exchange the code, store the credential and the facts, and answer where to install.
	 *
	 * @param ObjectEntity         $source       The source.
	 * @param RegistrationConfig   $registration The registration.
	 * @param string               $userId       The administrator.
	 * @param array<string, mixed> $query        The callback query.
	 *
	 * @return array{outcome: string, redirect: string}
	 *
	 * @throws RuntimeException When a step fails.
	 */
	private function convert(ObjectEntity $source, RegistrationConfig $registration, string $userId, array $query): array {
		$this->nonces->consume(userId: $userId, sourceId: (string) $source->getUuid(), state: ($query['state'] ?? null), now: time());
		$conversion = $registration->section(name: 'conversion');
		$code       = ($query['code'] ?? null);
		$pattern    = (string) ($conversion['codePattern'] ?? '/^[A-Za-z0-9_-]{1,200}$/');
		if (is_string($code) === false || preg_match($pattern, $code) !== 1) {
			throw new RuntimeException(message: 'The provider sent no usable code back. Start the registration again.');
		}

		$answer     = $this->exchange(conversion: $conversion, code: $code);
		$credential = $registration->section(name: 'credential');
		$fields     = $this->fields(registration: $registration, credential: $credential, answer: $answer);
		$facts      = $this->facts(registration: $registration, answer: $answer);
		$named      = $this->named(credential: $credential, facts: $facts);
		$owner      = $this->organisations->ownerFor(source: $source, userId: $userId);
		$credentialId = $this->credentials->mint(owner: $owner, name: $named['name'], provider: $named['provider'], fields: $fields);

		$state = ['credentialId' => $credentialId, 'facts' => $facts, 'installed' => false];
		$this->saveState(source: $source, state: $state, writeTo: (string) ($credential['writeTo'] ?? 'authentication.credential'));

		$nonce    = $this->nonces->issue(userId: $userId, sourceId: (string) $source->getUuid(), now: time());
		$redirect = $this->withState(url: $this->installUrl(registration: $registration, facts: $facts), nonce: $nonce);

		return ['outcome' => 'created', 'redirect' => $redirect];
	}//end convert()

	/**
	 * Where the browser goes to install: the install address over the facts.
	 *
	 * @param RegistrationConfig   $registration The registration.
	 * @param array<string,string> $facts        The public facts of the created app.
	 *
	 * @return string The address, or '' when the registration has no install step.
	 */
	private function installUrl(RegistrationConfig $registration, array $facts): string {
		$template = ($registration->section(name: 'install')['urlTemplate'] ?? null);
		if (is_string($template) === false) {
			return '';
		}

		return (string) ($this->templates->render(request: ['url' => $template], context: ['facts' => $facts])['url'] ?? '');
	}//end installUrl()

	/**
	 * The address with the one-time `state` the install callback must hand back.
	 *
	 * @param string $url   The install address, '' for none.
	 * @param string $nonce The one-time state.
	 *
	 * @return string The address with `state`, or '' when there is no address.
	 */
	private function withState(string $url, string $nonce): string {
		if ($url === '') {
			return '';
		}

		return $url.$this->stateSeparator(url: $url).'state='.rawurlencode($nonce);
	}//end withState()

	/**
	 * The character that starts the next query parameter of an address.
	 *
	 * @param string $url The address.
	 *
	 * @return string `&` when the address has a query, else `?`.
	 */
	private function stateSeparator(string $url): string {
		if (str_contains($url, '?') === true) {
			return '&';
		}

		return '?';
	}//end stateSeparator()

	/**
	 * The credential's rendered name and its broker provider.
	 *
	 * @param array<string, mixed>  $credential The credential configuration.
	 * @param array<string, string> $facts      The app's public facts the name may use.
	 *
	 * @return array{name: string, provider: string}
	 */
	private function named(array $credential, array $facts): array {
		$rendered = $this->templates->render(request: ['name' => (string) ($credential['name'] ?? 'App registration')], context: ['facts' => $facts]);

		return ['name' => (string) $rendered['name'], 'provider' => (string) ($credential['provider'] ?? 'generic-private-key')];
	}//end named()

	/**
	 * Send the code to the conversion endpoint and decode the answer.
	 *
	 * @param array<string, mixed> $conversion The conversion configuration.
	 * @param string               $code       The code.
	 *
	 * @return array<mixed>
	 *
	 * @throws RuntimeException When the endpoint is not https or refuses.
	 */
	private function exchange(array $conversion, string $code): array {
		$request = $this->templates->render(
			request: ['url' => (string) ($conversion['url'] ?? ''), 'headers' => (array) ($conversion['headers'] ?? [])],
			context: ['code' => rawurlencode($code)]
		);
		if (str_starts_with((string) $request['url'], 'https://') === false) {
			throw new RuntimeException(message: 'The registration of this source names no https conversion address.');
		}

		$response = $this->http->request(
			strtoupper((string) ($conversion['method'] ?? 'POST')),
			(string) $request['url'],
			['headers' => $request['headers'], 'http_errors' => false]
		);
		$status   = $response->getStatusCode();
		if ($status !== (int) ($conversion['expect'] ?? 201)) {
			throw new RuntimeException(
				message: 'The provider refused the conversion (HTTP '.$status.'). A code works once and for a short time: start again.'
			);
		}

		$answer = json_decode((string) $response->getBody(), true);
		if (is_array($answer) === false) {
			throw new RuntimeException(message: 'The provider answered the conversion without an object.');
		}

		return $answer;
	}//end exchange()

	/**
	 * The credential fields from the answer: mapped values as text, defaults, the required ones present.
	 *
	 * @param RegistrationConfig   $registration The registration.
	 * @param array<string, mixed> $credential   The credential configuration.
	 * @param array<mixed>         $answer       The conversion answer.
	 *
	 * @return array<string, string>
	 *
	 * @throws RuntimeException When a required field is missing.
	 */
	private function fields(RegistrationConfig $registration, array $credential, array $answer): array {
		$fields = array_map('strval', (array) ($credential['defaults'] ?? []));
		foreach ((array) ($credential['fieldMap'] ?? []) as $field => $path) {
			$value = $registration->valueAt(data: $answer, path: (string) $path);
			if (is_scalar($value) === true && (string) $value !== '') {
				$fields[(string) $field] = (string) $value;
			}
		}

		foreach ((array) ($credential['required'] ?? []) as $field) {
			if (($fields[(string) $field] ?? '') === '') {
				throw new RuntimeException(message: 'The provider answered the conversion without '.$field.'.');
			}
		}

		return $fields;
	}//end fields()

	/**
	 * The public facts of the created app.
	 *
	 * @param RegistrationConfig $registration The registration.
	 * @param array<mixed>       $answer       The conversion answer.
	 *
	 * @return array<string, string>
	 *
	 * @throws RuntimeException When a fact in `requiredFacts` is missing.
	 */
	private function facts(RegistrationConfig $registration, array $answer): array {
		$facts = [];
		foreach ($registration->section(name: 'facts') as $field => $path) {
			$value = $registration->valueAt(data: $answer, path: (string) $path);
			if (is_scalar($value) === true) {
				$facts[(string) $field] = (string) $value;
			}
		}

		foreach ($registration->list(name: 'requiredFacts') as $field) {
			if (($facts[$field] ?? '') === '') {
				throw new RuntimeException(message: 'The provider answered the conversion without '.$field.'.');
			}
		}

		return $facts;
	}//end facts()

	/**
	 * Record the installation on the credential and the source.
	 *
	 * @param ObjectEntity         $source       The source.
	 * @param RegistrationConfig   $registration The registration.
	 * @param string               $userId       The administrator.
	 * @param mixed                $value        The installation value the provider sent.
	 *
	 * @return array{outcome: string, redirect: string}
	 *
	 * @throws RuntimeException When nothing was created yet or the value is unusable.
	 */
	private function install(ObjectEntity $source, RegistrationConfig $registration, string $userId, mixed $value): array {
		$install = $registration->section(name: 'install');
		$state   = $registration->section(name: 'state');
		if (($state['credentialId'] ?? '') === '') {
			throw new RuntimeException(message: 'No app was created from this source yet. Start the registration first.');
		}

		if (is_string($value) === false || preg_match((string) ($install['pattern'] ?? '/^[A-Za-z0-9_-]{1,100}$/'), $value) !== 1) {
			throw new RuntimeException(message: 'The provider sent no usable installation back. Install the app again.');
		}

		$field = (string) ($install['credentialField'] ?? 'installationId');
		$this->credentials->addField(userId: $userId, credentialId: (string) $state['credentialId'], field: $field, value: $value);
		$state['facts']           = (array) ($state['facts'] ?? []);
		$state['facts'][$field]   = $value;
		$state['installed']       = true;
		$this->saveState(source: $source, state: $state, writeTo: '');

		return ['outcome' => 'installed', 'redirect' => ''];
	}//end install()

	/**
	 * Write the registration state, and the credential reference at a configuration path, onto the source.
	 * A state written with a reference names a credential minted just now, so it records the mint's scope.
	 *
	 * @param ObjectEntity         $source  The source.
	 * @param array<string, mixed> $state   The state.
	 * @param string               $writeTo The configuration path of the credential reference, '' for none.
	 *
	 * @return void
	 */
	private function saveState(ObjectEntity $source, array $state, string $writeTo): void {
		$configuration = (array) (((array) $source->getObject())['configuration'] ?? []);
		if ($writeTo !== '') {
			$state['scope'] = AppRegistrationCredentials::SCOPE;
			$configuration  = self::withValue(data: $configuration, path: $writeTo, value: ['credentialRef' => ['credentialId' => $state['credentialId']]]);
		}

		$configuration['registration']['state'] = $state;

		$changes = ['registration' => $configuration['registration']];
		$top     = explode('.', $writeTo)[0];
		if ($top !== '' && $top !== 'registration') {
			$changes[$top] = $configuration[$top];
		}

		$this->store->updateSource(uuid: (string) $source->getUuid(), changes: ['configuration' => $changes]);
		$source->setObject(array_replace((array) $source->getObject(), ['configuration' => $configuration]));
	}//end saveState()

	/**
	 * A copy of the data with a value at a dot path.
	 *
	 * @param array<string, mixed> $data  The data.
	 * @param string               $path  The dot path.
	 * @param mixed                $value The value.
	 *
	 * @return array<string, mixed>
	 */
	private static function withValue(array $data, string $path, mixed $value): array {
		$segments = explode('.', $path);
		$head     = array_shift($segments);
		if ($segments === []) {
			$data[$head] = $value;
			return $data;
		}

		$data[$head] = self::withValue(data: (array) ($data[$head] ?? []), path: implode('.', $segments), value: $value);

		return $data;
	}//end withValue()
}//end class

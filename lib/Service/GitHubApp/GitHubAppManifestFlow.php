<?php

/**
 * The one-click GitHub App creation: manifest out, code back, secrets into the broker, installation recorded.
 *
 * @category Service
 * @package  OCA\Integriq\Service\GitHubApp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\GitHubApp;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCP\IConfig;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Start builds the manifest and its form target; convert exchanges GitHub's code and puts the private key,
 * webhook secret and client secret straight into one inject-only broker credential (the REQ-GHA-001 shape);
 * install records the installation id on that credential and runs the connection test. Only the App id,
 * slug, owner, name and credential id are kept in app config `github_app_connection`. No secret is returned
 * or logged; an error names the step, never a value.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) One flow from manifest to installed connection: URL generator, config,
 *                                                 broker, nonce, connection test and HTTP client are each one step of it.
 * @SuppressWarnings(PHPMD.StaticAccess)           GitHubAppManifest and GitHubAppTokenProvider::assertAppCredential are
 *                                                 pure functions over values, as GitHubAppPermissions::missing already is.
 */
final class GitHubAppManifestFlow {
	/**
	 * The app config key holding the connection's public facts.
	 */
	public const CONFIG_KEY = 'github_app_connection';

	/**
	 * The broker provider for the connection: a plain inject-only secret integriq signs with itself.
	 */
	public const PROVIDER = 'generic-private-key';

	/**
	 * Constructor.
	 *
	 * @param IURLGenerator          $urls       The URL generator, for absolute integriq routes.
	 * @param IConfig                $config     The config.
	 * @param ContainerInterface     $container  The server container, to reach the broker.
	 * @param GitHubAppManifestNonce $nonces     The nonce store.
	 * @param GitHubAppConnection    $connection The connection test.
	 * @param ClientInterface|null   $http       The HTTP client for the conversion (a default one when null).
	 */
	public function __construct(
		private readonly IURLGenerator $urls,
		private readonly IConfig $config,
		private readonly ContainerInterface $container,
		private readonly GitHubAppManifestNonce $nonces,
		private readonly GitHubAppConnection $connection,
		private readonly ?ClientInterface $http=null,
	) {
	}//end __construct()

	/**
	 * Start a creation: the manifest, where to post it and whether webhooks can be active.
	 *
	 * @param string $userId       The administrator.
	 * @param string $ownerType    'organization' or 'user'.
	 * @param string $organization The organisation login.
	 * @param string $name         The App name; empty means the default.
	 *
	 * @return array{action: string, manifest: string, webhookActive: bool}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function start(string $userId, string $ownerType, string $organization, string $name): array {
		if (trim($name) === '') {
			$name = $this->defaultName();
		}

		$manifest = GitHubAppManifest::build(
			name: $name,
			homepage: $this->urls->getAbsoluteURL('/'),
			webhookUrl: $this->urls->linkToRouteAbsolute('integriq.issueTrackerWebhook.github'),
			redirectUrl: $this->urls->linkToRouteAbsolute('integriq.gitHubAppManifest.callback'),
			setupUrl: $this->urls->linkToRouteAbsolute('integriq.gitHubAppManifest.installed')
		);
		$action   = GitHubAppManifest::action(
			ownerType: $ownerType,
			organization: trim($organization),
			state: $this->nonces->issue(userId: $userId, now: time())
		);

		return [
			'action'        => $action,
			'manifest'      => json_encode($manifest, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
			'webhookActive' => $manifest['hook_attributes']['active'],
		];
	}//end start()

	/**
	 * Whether GitHub can reach this instance's webhook URL.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function webhookPublic(): bool {
		return GitHubAppManifest::isPublic(url: $this->urls->linkToRouteAbsolute('integriq.issueTrackerWebhook.github'));
	}//end webhookPublic()

	/**
	 * The default App name: "<instance name> integriq".
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function defaultName(): string {
		$instance = trim((string) $this->config->getAppValue('theming', 'name', 'Nextcloud'));
		if ($instance === '') {
			$instance = 'Nextcloud';
		}

		return mb_substr($instance, 0, 25).' integriq';
	}//end defaultName()

	/**
	 * Exchange GitHub's code after the nonce checks out; answers where to send the browser next.
	 *
	 * @param string $userId The administrator.
	 * @param mixed  $code   The code GitHub handed back.
	 * @param mixed  $state  The state GitHub handed back.
	 *
	 * @return string The App's installation page.
	 *
	 * @throws RuntimeException When the nonce, the code, the conversion or the broker refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function convert(string $userId, mixed $code, mixed $state): string {
		$this->nonces->consume(userId: $userId, state: $state, now: time());
		if (is_string($code) === false || preg_match('/^[A-Za-z0-9_-]{1,100}$/', $code) !== 1) {
			throw new RuntimeException(message: 'GitHub sent no usable code back. Start again with Create GitHub App.');
		}

		$app  = $this->conversion(code: $code);
		$slug = (string) ($app['slug'] ?? '');
		$id   = $app['id'] ?? null;
		if ((is_int($id) === false && is_string($id) === false) || preg_match('/^[a-z0-9-]+$/', $slug) !== 1
			|| is_string($app['pem'] ?? null) === false
		) {
			throw new RuntimeException(message: 'GitHub answered the conversion without an App id, slug or key.');
		}

		$secret = ['appId' => (string) $id, 'installationId' => '', 'privateKeyPem' => $app['pem']];
		foreach (['webhookSecret' => 'webhook_secret', 'clientSecret' => 'client_secret', 'clientId' => 'client_id'] as $field => $answer) {
			if (is_string($app[$answer] ?? null) === true && $app[$answer] !== '') {
				$secret[$field] = $app[$answer];
			}
		}

		$credentialId = $this->mint(userId: $userId, label: 'GitHub App '.$slug, secret: $secret);
		$this->remember(
			facts: [
				'credentialId' => $credentialId,
				'appId'        => (string) $id,
				'slug'         => $slug,
				'name'         => (string) ($app['name'] ?? $slug),
				'owner'        => (string) ($app['owner']['login'] ?? ''),
				'installationId' => '',
			]
		);

		return 'https://github.com/apps/'.$slug.'/installations/new';
	}//end convert()

	/**
	 * Record the installation GitHub reports on the stored credential and run the connection test.
	 *
	 * @param string $userId         The administrator.
	 * @param mixed  $installationId The installation id from GitHub's setup redirect.
	 *
	 * @return array<string, mixed> The connection test's answer.
	 *
	 * @throws RuntimeException When no App was created here, the id is not a number or the broker refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function install(string $userId, mixed $installationId): array {
		$facts = $this->facts();
		if (($facts['credentialId'] ?? '') === '') {
			throw new RuntimeException(message: 'No GitHub App was created from this instance yet. Start with Create GitHub App.');
		}

		if (is_string($installationId) === false || preg_match('/^[0-9]{1,20}$/', $installationId) !== 1) {
			throw new RuntimeException(message: 'GitHub sent no installation id back. Install the App again from its GitHub page.');
		}

		$broker = $this->broker();
		try {
			$stored = json_decode((string) $broker->resolveInjectable($facts['credentialId'], BrokeredCallServiceInterface::APP_ID, $userId), true);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The stored App credential could not be read ('.$exception::class.').');
		}

		if (is_array($stored) === false) {
			throw new RuntimeException(message: 'The stored App credential is not a GitHub App connection.');
		}

		$stored['installationId'] = $installationId;
		$this->rewrite(broker: $broker, credentialId: $facts['credentialId'], userId: $userId, secret: $stored);
		$facts['installationId'] = $installationId;
		$this->remember(facts: $facts);

		return $this->connection->test(credentialId: $facts['credentialId']);
	}//end install()

	/**
	 * Store an App the administrator already has (REQ-GHA-007) and test it.
	 *
	 * @param string $userId         The administrator.
	 * @param string $appId          The App id.
	 * @param string $installationId The installation id.
	 * @param string $privateKeyPem  The uploaded private key.
	 * @param string $webhookSecret  The webhook secret, or ''.
	 *
	 * @return array{credentialId: string, test: array<string, mixed>}
	 *
	 * @throws RuntimeException When a field is not usable or the broker refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public function manual(string $userId, string $appId, string $installationId, string $privateKeyPem, string $webhookSecret): array {
		if (preg_match('/^[0-9]{1,20}$/', $appId) !== 1 || preg_match('/^[0-9]{1,20}$/', $installationId) !== 1) {
			throw new RuntimeException(message: 'The App id and installation id are numbers.');
		}

		$secret = ['appId' => $appId, 'installationId' => $installationId, 'privateKeyPem' => $privateKeyPem];
		if ($webhookSecret !== '') {
			$secret['webhookSecret'] = $webhookSecret;
		}

		GitHubAppTokenProvider::assertAppCredential(credential: $secret);
		$credentialId = $this->mint(userId: $userId, label: 'GitHub App '.$appId, secret: $secret);
		$this->remember(
			facts: ['credentialId' => $credentialId, 'appId' => $appId, 'slug' => '', 'name' => '', 'owner' => '', 'installationId' => $installationId]
		);

		return ['credentialId' => $credentialId, 'test' => $this->connection->test(credentialId: $credentialId)];
	}//end manual()

	/**
	 * The connection's public facts (never a secret).
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function facts(): array {
		$facts = json_decode((string) $this->config->getAppValue('integriq', self::CONFIG_KEY, ''), true);
		if (is_array($facts) === false) {
			return [];
		}

		$strings = [];
		foreach ($facts as $key => $value) {
			$strings[(string) $key] = '';
			if (is_scalar($value) === true) {
				$strings[(string) $key] = (string) $value;
			}
		}

		return $strings;
	}//end facts()

	/**
	 * Keep the public facts.
	 *
	 * @param array<string, string> $facts The facts.
	 *
	 * @return void
	 */
	private function remember(array $facts): void {
		$this->config->setAppValue('integriq', self::CONFIG_KEY, json_encode($facts, JSON_THROW_ON_ERROR));
	}//end remember()

	/**
	 * POST the manifest code to GitHub's conversion endpoint.
	 *
	 * @param string $code The code.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When GitHub does not answer 201 with an object.
	 */
	private function conversion(string $code): array {
		$http     = ($this->http ?? new Client(['timeout' => 30]));
		$response = $http->request(
			'POST',
			'https://api.github.com/app-manifests/'.rawurlencode($code).'/conversions',
			['headers' => ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'], 'http_errors' => false]
		);
		if ($response->getStatusCode() !== 201) {
			throw new RuntimeException(
				message: 'GitHub refused the App conversion (HTTP '.$response->getStatusCode().'). A code works once and for an hour: start again.'
			);
		}

		$data = json_decode((string) $response->getBody(), true);
		if (is_array($data) === false) {
			throw new RuntimeException(message: 'GitHub answered the conversion without an object.');
		}

		return $data;
	}//end conversion()

	/**
	 * Mint one inject-only credential, owned by the administrator and allowed for integriq.
	 *
	 * @param string               $userId The administrator.
	 * @param string               $label  The credential name.
	 * @param array<string, mixed> $secret The connection JSON.
	 *
	 * @return string The credential id.
	 *
	 * @throws RuntimeException When the broker is missing or refuses.
	 */
	private function mint(string $userId, string $label, array $secret): string {
		$broker = $this->broker();
		$value  = json_encode($secret, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		try {
			$credential = $this->mintWith(broker: $broker, label: $label, userId: $userId, value: $value);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The credential broker refused to store the App ('.$exception::class.').');
		}

		$credentialId = '';
		if (is_object($credential) === true && method_exists($credential, 'getUuid') === true) {
			$credentialId = (string) $credential->getUuid();
		}
		if ($credentialId === '') {
			throw new RuntimeException(message: 'The credential broker stored the App without an id.');
		}

		return $credentialId;
	}//end mint()

	/**
	 * Mint through the broker's value-object API on OpenRegister main, else its positional one.
	 *
	 * @param object $broker The broker.
	 * @param string $label  The credential name.
	 * @param string $userId The owner.
	 * @param string $value  The secret.
	 *
	 * @return mixed The minted credential.
	 */
	private function mintWith(object $broker, string $label, string $userId, string $value): mixed {
		$apps = [BrokeredCallServiceInterface::APP_ID];
		if (method_exists($broker, 'mintCredential') === false || class_exists(self::MINT) === false) {
			return $broker->mint($label, self::PROVIDER, $userId, $apps, $value, 'personal', null);
		}

		$mintClass    = self::MINT;
		$optionsClass = self::MINT_OPTIONS;

		return $broker->mintCredential(new $mintClass($label, self::PROVIDER, $userId), new $optionsClass($apps, $value, 'personal', null));
	}//end mintWith()

	/**
	 * The mint value objects of OpenRegister main.
	 */
	private const MINT = 'OCA\OpenRegister\Service\Credential\CredentialMint';

	/**
	 * The mint options value object of OpenRegister main.
	 */
	private const MINT_OPTIONS = 'OCA\OpenRegister\Service\Credential\CredentialMintOptions';

	/**
	 * The secret request value object for a rewrite.
	 */
	private const REQUEST = 'OCA\OpenRegister\Service\Credential\InjectableSecretRequest';

	/**
	 * Rewrite the credential in place with the installation id.
	 *
	 * @param object               $broker       The broker.
	 * @param string               $credentialId The credential.
	 * @param string               $userId       The administrator.
	 * @param array<string, mixed> $secret       The new connection JSON.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker cannot or will not rewrite.
	 */
	private function rewrite(object $broker, string $credentialId, string $userId, array $secret): void {
		if (method_exists($broker, 'rewriteInjectable') === false || class_exists(self::REQUEST) === false) {
			throw new RuntimeException(message: 'The installed OpenRegister broker cannot record the installation id.');
		}

		$requestClass = self::REQUEST;
		try {
			$broker->rewriteInjectable(
				new $requestClass($credentialId, BrokeredCallServiceInterface::APP_ID, $userId),
				json_encode($secret, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
			);
		} catch (Throwable $exception) {
			throw new RuntimeException(message: 'The installation id could not be recorded ('.$exception::class.').');
		}
	}//end rewrite()

	/**
	 * The OpenRegister credential broker.
	 *
	 * @return object
	 *
	 * @throws RuntimeException When OpenRegister's broker is not available.
	 */
	private function broker(): object {
		try {
			return $this->container->get(BrokeredCallService::BROKER_CLASS);
		} catch (Throwable) {
			throw new RuntimeException(message: 'The OpenRegister credential broker is not available.');
		}
	}//end broker()
}//end class

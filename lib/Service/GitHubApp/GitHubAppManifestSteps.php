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
use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCP\IConfig;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use RuntimeException;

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
final class GitHubAppManifestSteps {
	/**
	 * The app config key holding the connection's public facts.
	 */
	public const CONFIG_KEY = GitHubAppConnectionFacts::KEY;

	/**
	 * The broker provider for the connection: a plain inject-only secret integriq signs with itself.
	 */
	public const PROVIDER = GitHubAppCredentialStore::PROVIDER;

	/**
	 * GitHub's public lookup of an account; its `type` is `Organization` for an organisation.
	 */
	private const OWNER_LOOKUP = 'https://api.github.com/users/';

	/**
	 * The owner check: the field and value an organisation carries, and the provider's name.
	 */
	private const OWNER_RULE = ['field' => 'type', 'equals' => 'Organization', 'label' => 'GitHub'];

	/**
	 * The flow that receives GitHub's webhook deliveries, as the GitHub App source template names it.
	 */
	private const WEBHOOK_FLOW = 'github-webhook';

	/**
	 * Constructor.
	 *
	 * @param IURLGenerator          $urls       The URL generator, for absolute integriq routes.
	 * @param IConfig                $config     The config.
	 * @param ContainerInterface     $container  The server container, to reach the broker.
	 * @param GitHubAppManifestNonce $nonces     The nonce store.
	 * @param GitHubAppConnection    $connection The connection test.
	 * @param OwnerCheck             $owners     Asks GitHub whether a named owner is an organisation.
	 * @param ClientInterface|null   $http       The HTTP client for the conversion (a default one when null).
	 * @param WebhookFlows|null    $flows      Finds the `github-webhook` flow's hook address; no webhook without it.
	 */
	public function __construct(
		private readonly IURLGenerator $urls,
		private readonly IConfig $config,
		ContainerInterface $container,
		private readonly GitHubAppManifestNonce $nonces,
		private readonly GitHubAppConnection $connection,
		private readonly OwnerCheck $owners,
		private readonly ?ClientInterface $http=null,
		private readonly ?WebhookFlows $flows=null,
	) {
		$this->store = new GitHubAppCredentialStore(container: $container);
		$this->facts  = new GitHubAppConnectionFacts(config: $config);
	}//end __construct()

	/**
	 * The connection's public facts (never a secret).
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function facts(): array {
		return $this->facts->read();
	}//end facts()

	/**
	 * The connection's public facts in app config.
	 *
	 * @var GitHubAppConnectionFacts
	 */
	private readonly GitHubAppConnectionFacts $facts;

	/**
	 * The broker reads and writes of the connection's credential.
	 *
	 * @var GitHubAppCredentialStore
	 */
	private readonly GitHubAppCredentialStore $store;

	/**
	 * Start a creation: the manifest, where to post it and whether webhooks can be active.
	 *
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $form   The start form: ownerType, organization and name (empty means the default).
	 *
	 * @return array{action: string, manifest: string, webhookActive: bool}
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function start(string $userId, array $form): array {
		$this->store->assertCanMint();
		$owner    = $this->checkedOwner(owner: GitHubAppOwner::fromForm(form: $form));
		$name     = $this->appName(owner: $owner);
		$manifest = GitHubAppManifest::build(name: $name, urls: $this->manifestUrls());
		$action   = GitHubAppManifest::action(
			owner: new GitHubAppOwner(type: $owner->type, organization: trim($owner->organization), name: $name),
			state: $this->nonces->issue(userId: $userId, now: time())
		);

		return [
			'action'        => $action,
			'manifest'      => json_encode($manifest, (JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
			'webhookActive' => isset($manifest['hook_attributes']),
		];
	}//end start()

	/**
	 * Refuse an organisation owner that GitHub does not know as an organisation (a user account, say),
	 * before the browser is sent there: GitHub would otherwise create the App on the signed-in user.
	 *
	 * @param GitHubAppOwner $owner The owner from the form.
	 *
	 * @return GitHubAppOwner The same owner, once checked.
	 *
	 * @throws \InvalidArgumentException When the owner is not an organisation or could not be checked.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
	 */
	private function checkedOwner(GitHubAppOwner $owner): GitHubAppOwner {
		$login = trim($owner->organization);
		if ($owner->type === 'organization' && GitHubAppManifest::isLogin(login: $login) === true) {
			$this->owners->assert(rule: self::OWNER_RULE + ['url' => self::OWNER_LOOKUP.rawurlencode($login)], owner: $login);
		}

		return $owner;
	}//end checkedOwner()

	/**
	 * The App name the administrator typed, or the default name when empty.
	 *
	 * @param GitHubAppOwner $owner The owner and the typed name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	private function appName(GitHubAppOwner $owner): string {
		if (trim($owner->name) === '') {
			return $this->defaultName();
		}

		return $owner->name;
	}//end appName()

	/**
	 * The homepage and the absolute integriq routes the manifest points at.
	 *
	 * @return GitHubAppManifestUrls
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function manifestUrls(): GitHubAppManifestUrls {
		return new GitHubAppManifestUrls(
			homepage: $this->urls->getAbsoluteURL('/'),
			webhook: $this->webhookUrl(),
			redirect: $this->urls->linkToRouteAbsolute('integriq.gitHubAppManifest.callback'),
			setup: $this->urls->linkToRouteAbsolute('integriq.gitHubAppManifest.installed')
		);
	}//end manifestUrls()

	/**
	 * Whether GitHub can reach this instance's webhook URL.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function webhookPublic(): bool {
		return GitHubAppManifest::isPublic(url: $this->webhookUrl());
	}//end webhookPublic()

	/**
	 * The hook address of the `github-webhook` flow, which receives GitHub's deliveries since
	 * the issue sync's own webhook route was removed; '' without that flow, so the manifest
	 * then asks for no webhook.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	private function webhookUrl(): string {
		return (string) ($this->flows?->find(flowId: self::WEBHOOK_FLOW)['hookUrl'] ?? '');
	}//end webhookUrl()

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
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $query  The callback query: the code and state GitHub handed back.
	 *
	 * @return string The App's installation page.
	 *
	 * @throws RuntimeException When the nonce, the code, the conversion or the broker refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function convert(string $userId, array $query): string {
		$answer = new GitHubAppManifestAnswer(code: ($query['code'] ?? null), state: ($query['state'] ?? null));
		$this->nonces->consume(userId: $userId, state: $answer->state);
		$code = GitHubAppConversion::code(code: $answer->code);
		$app  = GitHubAppConversion::convertedApp(app: GitHubAppConversion::fetch(http: ($this->http ?? new Client(['timeout' => 30])), code: $code));

		$this->storeConverted(userId: $userId, app: $app);

		return 'https://github.com/apps/'.$app['slug'].'/installations/new';
	}//end convert()

	/**
	 * Put the converted App into the broker and remember its facts. The github-issues flows find the
	 * App through their own `github-app` source and credential (REQ-ITS-021). A broker refusal names the App GitHub already created and the way back.
	 *
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $app    GitHub's conversion answer.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the broker refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	private function storeConverted(string $userId, array $app): void {
		$secret = GitHubAppConversion::appSecret(app: $app);
		try {
			$credentialId = $this->store->mint(write: new GitHubAppCredentialWrite(userId: $userId, target: 'GitHub App '.$app['slug'], secret: $secret));
		} catch (RuntimeException $exception) {
			throw new RuntimeException(message: GitHubAppConversion::recovery(slug: $app['slug'], reason: $exception->getMessage()));
		}

		$this->facts->remember(facts: GitHubAppConversion::appFacts(app: $app, credentialId: $credentialId));
	}//end storeConverted()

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
		$facts = $this->createdFacts();
		if (is_string($installationId) === false || preg_match('/^[0-9]{1,20}$/', $installationId) !== 1) {
			throw new RuntimeException(message: 'GitHub sent no installation id back. Install the App again from its GitHub page.');
		}

		$broker = $this->store->broker();
		$stored = $this->store->stored(broker: $broker, write: new GitHubAppCredentialWrite(userId: $userId, target: $facts['credentialId'], secret: []));
		$stored['installationId'] = $installationId;
		$this->store->rewrite(broker: $broker, write: new GitHubAppCredentialWrite(userId: $userId, target: $facts['credentialId'], secret: $stored));
		$facts['installationId'] = $installationId;
		$this->facts->remember(facts: $facts);

		return $this->connection->test(credentialId: $facts['credentialId']);
	}//end install()

	/**
	 * The facts of an App created from this instance.
	 *
	 * @return array<string, string>
	 *
	 * @throws RuntimeException When no App was created here yet.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	private function createdFacts(): array {
		$facts = $this->facts->read();
		if (($facts['credentialId'] ?? '') === '') {
			throw new RuntimeException(message: 'No GitHub App was created from this instance yet. Start with Create GitHub App.');
		}

		return $facts;
	}//end createdFacts()

	/**
	 * Store an App the administrator already has (REQ-GHA-007) and test it.
	 *
	 * @param string               $userId The administrator.
	 * @param array<string, mixed> $form   The manual form: appId, installationId, privateKeyPem and webhookSecret.
	 *
	 * @return array{credentialId: string, test: array<string, mixed>}
	 *
	 * @throws RuntimeException When a field is not usable or the broker refuses.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	public function manual(string $userId, array $form): array {
		$app = GitHubAppManualApp::fromForm(form: $form);
		if (preg_match('/^[0-9]{1,20}$/', $app->appId) !== 1 || preg_match('/^[0-9]{1,20}$/', $app->installationId) !== 1) {
			throw new RuntimeException(message: 'The App id and installation id are numbers.');
		}

		GitHubAppTokenProvider::assertAppCredential(credential: $app->secret());
		$credentialId = $this->store->mint(write: new GitHubAppCredentialWrite(userId: $userId, target: 'GitHub App '.$app->appId, secret: $app->secret()));
		$this->facts->remember(facts: $app->facts(credentialId: $credentialId));

		return ['credentialId' => $credentialId, 'test' => $this->connection->test(credentialId: $credentialId)];
	}//end manual()

}//end class

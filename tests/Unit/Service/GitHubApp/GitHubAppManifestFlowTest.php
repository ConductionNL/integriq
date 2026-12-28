<?php

/**
 * Tests for the one-click GitHub App creation: manifest, nonce and conversion.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\GitHubApp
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

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionFacts;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialStore;
use OCA\Integriq\Service\GitHubApp\GitHubAppDisconnect;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifest;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestFlow;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestNonce;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestSteps;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestUrls;
use OCA\Integriq\Service\GitHubApp\GitHubAppManualApp;
use OCA\Integriq\Service\GitHubApp\GitHubAppOwner;
use OCP\IConfig;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppManifestFlowTest extends TestCase {
	/**
	 * In-memory user and app values.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * What the fake broker minted.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $minted = [];

	/**
	 * The owner check the steps get; a stub that accepts every owner when null.
	 *
	 * @var OwnerCheck|null
	 */
	private ?OwnerCheck $owners = null;

	/**
	 * The manifest asks for what the consumers need, is private and uses integriq URLs.
	 *
	 * @return void
	 */
	public function testTheManifestIsBuiltFromTheConsumers(): void {
		$manifest = GitHubAppManifest::build(
			name: 'Example integriq',
			urls: new GitHubAppManifestUrls(
				homepage: 'https://cloud.example.org/',
				webhook: 'https://cloud.example.org/apps/integriq/api/flows/github-webhook/hook',
				redirect: 'https://cloud.example.org/apps/integriq/api/github-app/manifest/callback',
				setup: 'https://cloud.example.org/apps/integriq/api/github-app/manifest/installed'
			)
		);

		$this->assertSame(expected: ['issues' => 'write', 'metadata' => 'read'], actual: $manifest['default_permissions']);
		$this->assertSame(expected: ['issues', 'issue_comment', 'label'], actual: $manifest['default_events']);
		$this->assertFalse(condition: $manifest['public']);
		$this->assertSame(expected: ['url' => 'https://cloud.example.org/apps/integriq/api/flows/github-webhook/hook', 'active' => true], actual: $manifest['hook_attributes']);
		$this->assertStringEndsWith(suffix: '/apps/integriq/api/github-app/manifest/callback', string: $manifest['redirect_url']);
		$this->assertStringEndsWith(suffix: '/apps/integriq/api/github-app/manifest/installed', string: $manifest['setup_url']);
	}//end testTheManifestIsBuiltFromTheConsumers()

	/**
	 * A URL GitHub cannot reach gets an inactive webhook.
	 *
	 * @return void
	 */
	public function testANonPublicInstanceGetsAnInactiveWebhook(): void {
		foreach (['http://localhost:8080/x', 'http://127.0.0.1/x', 'https://10.1.2.3/x', 'https://192.168.1.4/x', 'https://nc.local/x', 'https://nextcloud/x'] as $url) {
			$this->assertFalse(condition: GitHubAppManifest::isPublic(url: $url), message: $url);
		}

		$this->assertTrue(condition: GitHubAppManifest::isPublic(url: 'https://cloud.conduction.nl/apps/integriq'));
		$manifest = GitHubAppManifest::build(name: 'x', urls: new GitHubAppManifestUrls(homepage: 'http://localhost:8080/', webhook: 'http://localhost:8080/w', redirect: 'r', setup: 's'));
		// GitHub refuses a localhost hook URL even when inactive: no webhook and no events at all.
		$this->assertArrayNotHasKey(key: 'hook_attributes', array: $manifest);
		$this->assertArrayNotHasKey(key: 'default_events', array: $manifest);
		$this->assertSame(expected: ['issues' => 'write', 'metadata' => 'read'], actual: $manifest['default_permissions']);
	}//end testANonPublicInstanceGetsAnInactiveWebhook()

	/**
	 * The form posts to the organisation's or the personal App settings; a bad owner is refused.
	 *
	 * @return void
	 */
	public function testTheFormTargetsTheOwner(): void {
		$this->assertSame(
			expected: 'https://github.com/organizations/ConductionNL/settings/apps/new?state=abc',
			actual: GitHubAppManifest::action(owner: new GitHubAppOwner(type: 'organization', organization: 'ConductionNL', name: ''), state: 'abc')
		);
		$this->assertSame(expected: 'https://github.com/settings/apps/new?state=abc', actual: GitHubAppManifest::action(owner: new GitHubAppOwner(type: 'user', organization: '', name: ''), state: 'abc'));
		$this->expectException(InvalidArgumentException::class);
		GitHubAppManifest::action(owner: new GitHubAppOwner(type: 'organization', organization: '../evil', name: ''), state: 'abc');
	}//end testTheFormTargetsTheOwner()

	/**
	 * The forms are read as trimmed text: no owner type means an organisation, a non-scalar is empty,
	 * and an empty webhook secret stays out of the stored connection.
	 *
	 * @return void
	 */
	public function testTheFormsAreReadAsTrimmedText(): void {
		$owner = GitHubAppOwner::fromForm(form: ['organization' => ' example-org ', 'name' => ['not', 'text']]);
		$this->assertSame(expected: ['organization', 'example-org', ''], actual: [$owner->type, $owner->organization, $owner->name]);
		$this->assertSame(expected: 'user', actual: GitHubAppOwner::fromForm(form: ['ownerType' => 'user'])->type);

		$app = GitHubAppManualApp::fromForm(form: ['appId' => ' 42 ', 'installationId' => '7', 'privateKeyPem' => 'pem', 'webhookSecret' => '']);
		$this->assertSame(expected: ['appId' => '42', 'installationId' => '7', 'privateKeyPem' => 'pem'], actual: $app->secret());
		$withSecret = GitHubAppManualApp::fromForm(form: ['appId' => '42', 'webhookSecret' => 'whsec']);
		$this->assertSame(expected: 'whsec', actual: $withSecret->secret()['webhookSecret']);
	}//end testTheFormsAreReadAsTrimmedText()

	/**
	 * An organisation owner GitHub does not know as an organisation is refused before the browser leaves;
	 * a personal account is not looked up.
	 *
	 * @return void
	 */
	public function testAPersonalAccountNamedAsOrganisationIsRefusedBeforeTheBrowserLeaves(): void {
		$asked        = [];
		$this->owners = $this->createMock(OwnerCheck::class);
		$this->owners->method('assert')->willReturnCallback(function (array $rule, string $owner) use (&$asked): void {
			$asked[] = $rule['url'];
			throw new \InvalidArgumentException($owner.' is a personal '.$rule['label'].' account, not an organisation.');
		});
		$flow = $this->flow(http: $this->conversionAnswer());

		$personal = $flow->start(userId: 'admin', form: ['ownerType' => 'user', 'name' => '']);
		$this->assertStringStartsWith(prefix: 'https://github.com/settings/apps/new?state=', string: $personal['action']);
		$this->assertSame(expected: [], actual: $asked);

		try {
			$flow->start(userId: 'admin', form: ['ownerType' => 'organization', 'organization' => 'example-user', 'name' => '']);
			$this->fail(message: 'A personal account was accepted as an organisation.');
		} catch (\InvalidArgumentException $exception) {
			$this->assertSame(expected: 'example-user is a personal GitHub account, not an organisation.', actual: $exception->getMessage());
		}

		$this->assertSame(expected: ['https://api.github.com/users/example-user'], actual: $asked);
	}//end testAPersonalAccountNamedAsOrganisationIsRefusedBeforeTheBrowserLeaves()

	/**
	 * Start answers the manifest and a state that the callback then accepts once.
	 *
	 * @return void
	 */
	public function testStartIssuesANonceTheCallbackAccepts(): void {
		$flow  = $this->flow(http: $this->conversionAnswer());
		$start = $flow->start(userId: 'admin', form: ['ownerType' => 'organization', 'organization' => 'example-org', 'name' => '']);
		$this->assertStringStartsWith(prefix: 'https://github.com/organizations/example-org/settings/apps/new?state=', string: $start['action']);
		$manifest = json_decode($start['manifest'], true);
		$this->assertSame(expected: 'Example Cloud integriq', actual: $manifest['name']);
		$this->assertTrue(condition: $start['webhookActive']);

		parse_str((string) parse_url($start['action'], PHP_URL_QUERY), $query);
		$next = $flow->convert(userId: 'admin', query: ['code' => 'code123', 'state' => $query['state']]);

		$this->assertSame(expected: 'https://github.com/apps/example-integriq/installations/new', actual: $next);
		$this->assertCount(expectedCount: 1, haystack: $this->minted);
		$this->assertSame(expected: 'generic-private-key', actual: $this->minted[0]['provider']);
		$this->assertSame(expected: ['integriq'], actual: $this->minted[0]['apps']);
		$secret = json_decode($this->minted[0]['secret'], true);
		$this->assertSame(expected: '424242', actual: $secret['appId']);
		$this->assertSame(expected: '', actual: $secret['installationId']);
		$this->assertSame(expected: 'whsec-fixture', actual: $secret['webhookSecret']);
		$this->assertSame(expected: 'client-secret-fixture', actual: $secret['clientSecret']);

		$facts = $flow->facts();
		$this->assertSame(expected: ['credentialId', 'appId', 'slug', 'name', 'owner', 'ownerType', 'installationId'], actual: array_keys($facts));
		// The old hand-written issue sync is no longer wired to the App (REQ-ITS-021).
		$this->assertArrayNotHasKey(key: 'a:integriq:issue_tracker_sync', array: $this->values);
		$this->assertSame(expected: 'cred-1', actual: $facts['credentialId']);
		$this->assertSame(expected: 'example-org', actual: $facts['owner']);
		$stored = implode(' ', $this->values);
		foreach (['whsec-fixture', 'client-secret-fixture', 'PRIVATE KEY'] as $secretPart) {
			$this->assertStringNotContainsString(needle: $secretPart, haystack: $stored);
		}

		// The nonce is used up.
		$this->expectException(RuntimeException::class);
		$flow->convert(userId: 'admin', query: ['code' => 'code123', 'state' => $query['state']]);
	}//end testStartIssuesANonceTheCallbackAccepts()

	/**
	 * When the broker refuses after GitHub created the App, the message names the App and the way back.
	 *
	 * @return void
	 */
	public function testAFailedStoreAfterTheConversionNamesTheRecovery(): void {
		$flow  = $this->flow(http: $this->conversionAnswer());
		$state = $this->nonce()->issue(userId: 'refused-admin', now: time());
		try {
			$flow->convert(userId: 'refused-admin', query: ['code' => 'code123', 'state' => $state]);
			$this->fail('A refused store must throw.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: 'GitHub created the App "example-integriq"', haystack: $exception->getMessage());
			$this->assertStringContainsString(needle: 'I already have an App', haystack: $exception->getMessage());
			$this->assertStringNotContainsString(needle: 'whsec-fixture', haystack: $exception->getMessage());
		}

		$this->assertSame(expected: [], actual: $flow->facts());
	}//end testAFailedStoreAfterTheConversionNamesTheRecovery()

	/**
	 * A missing state is refused before GitHub is called.
	 *
	 * @return void
	 */
	public function testAMissingStateIsRefused(): void {
		$this->assertRefused(state: null, user: 'admin', now: time(), message: 'no state');
	}//end testAMissingStateIsRefused()

	/**
	 * Another administrator's state is refused.
	 *
	 * @return void
	 */
	public function testAnotherUsersStateIsRefused(): void {
		$this->assertRefused(state: 'from-admin', user: 'other-admin', now: time(), message: 'No App creation was started by you');
	}//end testAnotherUsersStateIsRefused()

	/**
	 * A state older than an hour is refused.
	 *
	 * @return void
	 */
	public function testAnExpiredStateIsRefused(): void {
		$this->assertRefused(state: 'from-admin', user: 'admin', now: (time() - GitHubAppManifestNonce::TTL - 5), message: 'more than an hour ago');
	}//end testAnExpiredStateIsRefused()

	/**
	 * A wrong state is refused.
	 *
	 * @return void
	 */
	public function testAWrongStateIsRefused(): void {
		$this->assertRefused(state: 'not-the-nonce', user: 'admin', now: time(), message: 'does not match');
	}//end testAWrongStateIsRefused()

	/**
	 * A refused conversion names the status and stores nothing.
	 *
	 * @return void
	 */
	public function testARefusedConversionStoresNothing(): void {
		$flow  = $this->flow(http: $this->client(status: 404, body: '{"message":"Not Found"}'));
		$state = $this->nonce()->issue(userId: 'admin', now: time());
		try {
			$flow->convert(userId: 'admin', query: ['code' => 'expired', 'state' => $state]);
			$this->fail('A refused conversion must throw.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: 'HTTP 404', haystack: $exception->getMessage());
		}

		$this->assertSame(expected: [], actual: $this->minted);
		$this->assertSame(expected: [], actual: $flow->facts());
	}//end testARefusedConversionStoresNothing()

	/**
	 * Assert that a callback with this state and user is refused without calling GitHub.
	 *
	 * @param string|null $state   The state to send back.
	 * @param string      $user    The user the callback arrives for.
	 * @param int         $now     When the nonce was issued.
	 * @param string      $message Part of the expected message.
	 *
	 * @return void
	 */
	private function assertRefused(?string $state, string $user, int $now, string $message): void {
		$http  = $this->createMock(ClientInterface::class);
		$http->expects($this->never())->method('request');
		$issued = $this->nonce()->issue(userId: 'admin', now: $now);
		if ($state === 'from-admin') {
			$state = $issued;
		}

		try {
			$this->flow(http: $http)->convert(userId: $user, query: ['code' => 'code123', 'state' => $state]);
			$this->fail('The callback must be refused.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: $message, haystack: $exception->getMessage());
		}

		$this->assertSame(expected: [], actual: $this->minted);
	}//end assertRefused()

	/**
	 * The flow over in-memory config, a fake broker and the given HTTP client.
	 *
	 * @param ClientInterface $http The HTTP client.
	 *
	 * @return GitHubAppManifestFlow
	 */
	private function flow(ClientInterface $http): GitHubAppManifestFlow {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example.org/');
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => 'https://cloud.example.org/apps/integriq/'.$route
		);

		$minted = &$this->minted;
		$broker = new class($minted) {
			/**
			 * @param array<int, array<string, mixed>> $minted Where mints are recorded.
			 */
			public function __construct(private array &$minted) {
			}

			/**
			 * The positional mint of an older broker.
			 *
			 * @return object
			 */
			public function mint(string $name, string $provider, string $owner, array $apps, string $secret, string $scope, ?string $organisation): object {
				if ($owner === 'refused-admin') {
					throw new RuntimeException('refused');
				}

				$this->minted[] = ['name' => $name, 'provider' => $provider, 'owner' => $owner, 'apps' => $apps, 'secret' => $secret, 'scope' => $scope];

				return new class {
					/**
					 * @return string
					 */
					public function getUuid(): string {
						return 'cred-1';
					}
				};
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		return new GitHubAppManifestFlow(steps: new GitHubAppManifestSteps(
			urls: $urls,
			config: $this->config(),
			container: $container,
			nonces: $this->nonce(),
			connection: new GitHubAppConnection(
				check: new GitHubAppConnectionCheck(credentials: new GitHubAppCredentialReader(container: $container)),
				disconnect: new GitHubAppDisconnect(
					facts: new GitHubAppConnectionFacts(config: $this->config()),
					store: new GitHubAppCredentialStore(container: $container),
					config: $this->config()
				)
			),
			owners: ($this->owners ?? $this->createMock(OwnerCheck::class)),
			http: $http,
			flows: $this->webhookFlows()
		));
	}//end flow()

	/**
	 * A nonce store over the in-memory config.
	 *
	 * @return GitHubAppManifestNonce
	 */
	private function nonce(): GitHubAppManifestNonce {
		return new GitHubAppManifestNonce(config: $this->config());
	}//end nonce()

	/**
	 * In-memory IConfig for user and app values.
	 *
	 * @return IConfig
	 */
	private function config(): IConfig {
		$values = &$this->values;
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static function (string $user, string $app, string $key, mixed $default='') use (&$values): string {
				return $values["u:$user:$app:$key"] ?? $default;
			}
		);
		$config->method('setUserValue')->willReturnCallback(
			static function (string $user, string $app, string $key, mixed $value) use (&$values): void {
				$values["u:$user:$app:$key"] = (string) $value;
			}
		);
		$config->method('deleteUserValue')->willReturnCallback(
			static function (string $user, string $app, string $key) use (&$values): void {
				unset($values["u:$user:$app:$key"]);
			}
		);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, mixed $default='') use (&$values): string {
				if ($app === 'theming' && $key === 'name') {
					return 'Example Cloud';
				}

				return $values["a:$app:$key"] ?? $default;
			}
		);
		$config->method('setAppValue')->willReturnCallback(
			static function (string $app, string $key, mixed $value) use (&$values): void {
				$values["a:$app:$key"] = (string) $value;
			}
		);

		return $config;
	}//end config()

	/**
	 * GitHub's recorded conversion answer (fixture values, no real App).
	 *
	 * @return ClientInterface
	 */
	private function conversionAnswer(): ClientInterface {
		return $this->client(
			status: 201,
			body: json_encode(
				[
					'id'             => 424242,
					'slug'           => 'example-integriq',
					'name'           => 'Example integriq',
					'owner'          => ['login' => 'example-org'],
					'client_id'      => 'Iv1.fixture',
					'client_secret'  => 'client-secret-fixture',
					'webhook_secret' => 'whsec-fixture',
					'pem'            => "-----BEGIN RSA PRIVATE KEY-----\nfixture\n-----END RSA PRIVATE KEY-----\n",
				]
			)
		);
	}//end conversionAnswer()

	/**
	 * A client that answers every request with one response.
	 *
	 * @param int    $status The status.
	 * @param string $body   The body.
	 *
	 * @return ClientInterface
	 */
	private function client(int $status, string $body): ClientInterface {
		$http = $this->createMock(ClientInterface::class);
		$http->method('request')->willReturnCallback(
			function (string $method, string $url) use ($status, $body): Response {
				$this->assertSame(expected: 'POST', actual: $method);
				$this->assertMatchesRegularExpression(pattern: '#^https://api\.github\.com/app-manifests/[^/]+/conversions$#', string: $url);

				return new Response($status, [], $body);
			}
		);

		return $http;
	}//end client()

	/**
	 * A flow lookup that answers the github-webhook flow with a public hook address.
	 *
	 * @return WebhookFlows
	 */
	private function webhookFlows(): WebhookFlows {
		$flows = $this->createMock(WebhookFlows::class);
		$flows->method('find')->willReturnCallback(
			static fn (string $flowId): ?array => ($flowId === 'github-webhook' ? ['enabled' => true, 'hookUrl' => 'https://cloud.example.org/apps/integriq/api/flows/github-webhook/hook'] : null)
		);

		return $flows;
	}//end webhookFlows()
}//end class

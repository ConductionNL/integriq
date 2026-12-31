<?php

/**
 * The generic provider app registration, driven by the `github-app` template.
 * Each step is checked against what the GitHub-specific classes do today, so
 * the one-click flow on the Connections tab can move to it without a change
 * GitHub would notice.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\AppRegistration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Controller\AppRegistrationController;
use OCA\Integriq\Flow\SourcePreference;
use OCA\Integriq\Service\AppRegistration\AppCredentialOwner;
use OCA\Integriq\Service\AppRegistration\AppRegistrationCallback;
use OCA\Integriq\Service\AppRegistration\AppRegistrationCredentials;
use OCA\Integriq\Service\AppRegistration\AppRegistrationDisconnect;
use OCA\Integriq\Service\AppRegistration\AppRegistrationNonce;
use OCA\Integriq\Service\AppRegistration\AppRegistrationOrganisation;
use OCA\Integriq\Service\AppRegistration\AppRegistrationStart;
use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCA\Integriq\Service\AppRegistration\PublicUrl;
use OCA\Integriq\Service\Authentication\SignedJwtExchange;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCA\Integriq\Service\SourceWebhook\WebhookTemplates;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Twig\Loader\ArrayLoader;

/**
 * Start, code exchange, credential, install redirect, install callback, the nonce, and the token.
 */
class AppRegistrationTest extends TestCase {
	/**
	 * The callback address of the source.
	 */
	private const CALLBACK = 'https://cloud.example/index.php/apps/integriq/api/sources/source-uuid/app-registration/callback';

	/**
	 * The hook address of the webhook flow.
	 */
	private const HOOK = 'https://cloud.example/index.php/apps/openregister/api/v1/flows/hooks/abc';

	/**
	 * User preferences, by key.
	 *
	 * @var array<string, string>
	 */
	private array $preferences = [];

	/**
	 * The source as stored.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * The owner check the start step gets; a stub that accepts every owner when null.
	 *
	 * @var OwnerCheck|null
	 */
	private ?OwnerCheck $owners = null;

	/**
	 * The minted credentials: name, provider and fields.
	 *
	 * @var list<array{0: string, 1: string, 2: array<string, mixed>}>
	 */
	private array $minted = [];

	/**
	 * Who each minted credential was minted for.
	 *
	 * @var list<AppCredentialOwner>
	 */
	private array $mintedFor = [];

	/**
	 * Fields added to a credential.
	 *
	 * @var list<array{0: string, 1: string, 2: string}>
	 */
	private array $added = [];

	/**
	 * The requests the fake provider received.
	 *
	 * @var list<array{request: \Psr\Http\Message\RequestInterface}>
	 */
	private array $sent = [];

	/**
	 * The hook address of the webhook flow.
	 *
	 * @var string
	 */
	private string $hookUrl = self::HOOK;

	/**
	 * Store the `github-app` template as the source.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$template = json_decode((string) file_get_contents(__DIR__.'/../../../../configurations/github-app/sources/github-app.json'), true);
		$template['configuration']['registration']['webhookFlow'] = 'flow-uuid';
		$this->stored = $template;
	}//end setUp()

	/**
	 * The source as stored now.
	 *
	 * @return ObjectEntity
	 */
	private function source(): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('source-uuid');
		$source->setObject($this->stored);

		return $source;
	}//end source()

	/**
	 * The user preferences double.
	 *
	 * @return IConfig
	 */
	private function config(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('setUserValue')->willReturnCallback(function (string $user, string $app, string $key, string $value): void {
			$this->preferences[$user.'/'.$key] = $value;
		});
		$config->method('getUserValue')->willReturnCallback(fn (string $user, string $app, string $key, string $default=''): string => ($this->preferences[$user.'/'.$key] ?? $default));
		$config->method('deleteUserValue')->willReturnCallback(function (string $user, string $app, string $key): void {
			unset($this->preferences[$user.'/'.$key]);
		});
		$config->method('getAppValue')->willReturn('Zuiddrecht');

		return $config;
	}//end config()

	/**
	 * The URL generator double.
	 *
	 * @return IURLGenerator
	 */
	private function urls(): IURLGenerator {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example'.$path);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static function (string $route, array $parameters=[]): string {
				if ($route === 'integriq.appRegistration.callback') {
					return self::CALLBACK;
				}

				if ($route === 'settings.AdminSettings.index' && $parameters === ['section' => 'integriq']) {
					return 'https://cloud.example/index.php/settings/admin/integriq';
				}

				return 'https://cloud.example/index.php/apps/integriq/sources';
			}
		);

		return $urls;
	}//end urls()

	/**
	 * The start step.
	 *
	 * @return AppRegistrationStart
	 */
	private function starter(): AppRegistrationStart {
		$flows = $this->createMock(WebhookFlows::class);
		$flows->method('find')->willReturnCallback(fn (string $flowId): array => ['enabled' => true, 'hookUrl' => $this->hookUrl]);

		return new AppRegistrationStart(nonces: new AppRegistrationNonce(config: $this->config()), templates: new WebhookTemplates(), flows: $flows, urls: $this->urls(), config: $this->config(), owners: ($this->owners ?? $this->createMock(OwnerCheck::class)));
	}//end starter()

	/**
	 * The callback step over a fake provider.
	 *
	 * @param list<Response> $answers The provider's answers.
	 *
	 * @return AppRegistrationCallback
	 */
	private function callbackStep(array $answers): AppRegistrationCallback {
		$stack = HandlerStack::create(new MockHandler($answers));
		$stack->push(Middleware::history($this->sent));

		$credentials = $this->createMock(AppRegistrationCredentials::class);
		$credentials->method('mint')->willReturnCallback(function (AppCredentialOwner $owner, string $name, string $provider, array $fields): string {
			$this->minted[]    = [$name, $provider, $fields];
			$this->mintedFor[] = $owner;
			return 'credential-uuid';
		});
		$credentials->method('addField')->willReturnCallback(function (string $userId, string $credentialId, string $field, string $value): void {
			$this->added[] = [$credentialId, $field, $value];
		});

		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->method('updateSource')->willReturnCallback(function (string $uuid, array $changes): void {
			$this->stored['configuration'] = array_replace($this->stored['configuration'], $changes['configuration']);
		});

		$organisations = $this->createMock(AppRegistrationOrganisation::class);
		$organisations->method('ownerFor')->willReturnCallback(static fn (ObjectEntity $source, string $userId): AppCredentialOwner => new AppCredentialOwner(userId: $userId, organisation: 'org-uuid'));

		return new AppRegistrationCallback(
			nonces: new AppRegistrationNonce(config: $this->config()),
			credentials: $credentials,
			templates: new WebhookTemplates(),
			store: $store,
			organisations: $organisations,
			http: new Client(['handler' => $stack])
		);
	}//end callbackStep()

	/**
	 * GitHub's conversion answer, synthetic.
	 *
	 * @return array<string, mixed>
	 */
	private static function conversionAnswer(): array {
		return [
			'id'             => 4242,
			'slug'           => 'zuiddrecht-integriq',
			'name'           => 'Zuiddrecht integriq',
			'owner'          => ['login' => 'example-org'],
			'pem'            => "-----BEGIN RSA PRIVATE KEY-----\nsynthetic\n-----END RSA PRIVATE KEY-----",
			'webhook_secret' => 'synthetic-webhook-secret',
			'client_id'      => 'Iv1.synthetic',
			'client_secret'  => 'synthetic-client-secret',
		];
	}//end conversionAnswer()

	/**
	 * What the deleted GitHub App classes produced for the same input, recorded before they went.
	 *
	 * @return array<string, mixed>
	 */
	private static function recorded(): array {
		return json_decode((string) file_get_contents(__DIR__ . '/../../../fixtures/parity/github-app-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
	}//end recorded()

	/**
	 * The started registration posts the same manifest to the same address the GitHub App screen used,
	 * as recorded from GitHubAppManifest in tests/fixtures/parity/github-app-manifest.json.
	 *
	 * @return void
	 */
	public function testStartReproducesTheGitHubManifestAndAction(): void {
		$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'organization', 'organization' => 'example-org', 'name' => '']);

		parse_str((string) parse_url($start['action'], PHP_URL_QUERY), $query);
		$recorded = self::recorded();
		self::assertEquals($recorded['manifestPublicHook'], json_decode($start['manifest'], true));
		self::assertSame(
			str_replace('%7Bstate%7D', rawurlencode((string) $query['state']), (string) $recorded['organizationAction']),
			$start['action']
		);
		self::assertSame('manifest', $start['manifestField']);
		self::assertTrue($start['webhookActive']);

		$personal = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user', 'name' => 'Own name']);
		self::assertStringStartsWith('https://github.com/settings/apps/new?state=', $personal['action']);
		self::assertSame('Own name', json_decode($personal['manifest'], true)['name']);
	}//end testStartReproducesTheGitHubManifestAndAction()

	/**
	 * A webhook address GitHub cannot reach leaves the hook out, as the recorded GitHubAppManifest did.
	 *
	 * @return void
	 */
	public function testAPrivateWebhookIsLeftOut(): void {
		$this->hookUrl = 'https://cloud.local/hook';
		$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
		$recorded = self::recorded();

		self::assertEquals($recorded['manifestPrivateHook'], json_decode($start['manifest'], true));
		self::assertFalse($start['webhookActive']);
		self::assertSame($recorded['privateAddressIsPublic'], (new PublicUrl())->isPublic(url: 'https://10.0.0.1/x'));
	}//end testAPrivateWebhookIsLeftOut()

	/**
	 * The shipped GitHub registration asks whether the organisation exists before the browser leaves,
	 * and a refusal stops the start; a personal account is not looked up.
	 *
	 * @return void
	 */
	public function testTheShippedRegistrationChecksTheOwnerBeforeTheBrowserLeaves(): void {
		$asked        = [];
		$this->owners = $this->createMock(OwnerCheck::class);
		$this->owners->method('assert')->willReturnCallback(function (array $rule, string $owner) use (&$asked): void {
			$asked[] = [$rule, $owner];
			if ($owner === 'example-user') {
				throw new \InvalidArgumentException('example-user is a personal GitHub account, not an organisation.');
			}
		});

		$this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'organization', 'organization' => 'example-org']);
		self::assertSame('https://api.github.com/users/example-org', $asked[0][0]['url']);
		self::assertSame(['type', 'Organization', 'GitHub'], [$asked[0][0]['field'], $asked[0][0]['equals'], $asked[0][0]['label']]);
		self::assertSame('example-org', $asked[0][1]);

		$this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
		self::assertCount(1, $asked);

		$this->expectExceptionMessage('example-user is a personal GitHub account');
		$this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'organization', 'organization' => 'example-user']);
	}//end testTheShippedRegistrationChecksTheOwnerBeforeTheBrowserLeaves()

	/**
	 * A registration without `ownerCheck` sends the browser on as before, without a lookup.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#scenario-a-personal-owner-and-a-registration-without-a-check-are-not-looked-up
	 */
	public function testARegistrationWithoutOwnerCheckSkipsTheLookup(): void {
		unset($this->stored['configuration']['registration']['ownerCheck']);
		$this->owners = $this->createMock(OwnerCheck::class);
		$this->owners->expects(self::never())->method('assert');

		$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'organization', 'organization' => 'example-org']);
		self::assertStringStartsWith('https://github.com/organizations/example-org/settings/apps/new?state=', $start['action']);
	}//end testARegistrationWithoutOwnerCheckSkipsTheLookup()

	/**
	 * An unusable owner or name, or a source without registration, is refused before a nonce is used.
	 *
	 * @return void
	 */
	public function testAnUnusableStartIsRefused(): void {
		foreach ([['ownerType' => 'organization', 'organization' => '-bad-'], ['ownerType' => 'user', 'name' => str_repeat('x', 35)], ['ownerType' => 'team']] as $form) {
			try {
				$this->starter()->start(source: $this->source(), userId: 'admin', form: $form);
				self::fail('Accepted '.json_encode($form));
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}

		$this->stored = ['configuration' => []];
		$this->expectException(\InvalidArgumentException::class);
		$this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
	}//end testAnUnusableStartIsRefused()

	/**
	 * The callback exchanges the code as GitHubAppConversion does, mints the same credential and sends the browser to install.
	 *
	 * @return void
	 */
	public function testTheCodeExchangeMintsTheSameCredential(): void {
		$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
		parse_str((string) parse_url($start['action'], PHP_URL_QUERY), $query);

		$result = $this->callbackStep([new Response(201, [], (string) json_encode(self::conversionAnswer()))])->handle(
			source: $this->source(),
			userId: 'admin',
			query: ['code' => 'abc_123', 'state' => $query['state']]
		);

		self::assertSame('created', $result['outcome']);
		self::assertMatchesRegularExpression('#^https://github\.com/apps/zuiddrecht-integriq/installations/new\?state=[0-9a-f]{64}$#', $result['redirect']);
		$request = $this->sent[0]['request'];
		self::assertSame(['POST', 'https://api.github.com/app-manifests/abc_123/conversions'], [$request->getMethod(), (string) $request->getUri()]);
		self::assertSame('2022-11-28', $request->getHeaderLine('X-GitHub-Api-Version'));
		self::assertSame(['github-app', 'generic-private-key'], [$this->minted[0][0], $this->minted[0][1]]);
		// What the retired GitHubAppConversion::appSecret() gave for this answer, recorded so the parity holds after it goes.
		self::assertEquals(
			[
				'appId'          => '4242',
				'installationId' => '',
				'privateKeyPem'  => "-----BEGIN RSA PRIVATE KEY-----\nsynthetic\n-----END RSA PRIVATE KEY-----",
				'webhookSecret'  => 'synthetic-webhook-secret',
				'clientSecret'   => 'synthetic-client-secret',
				'clientId'       => 'Iv1.synthetic',
			],
			$this->minted[0][2]
		);

		$configuration = $this->stored['configuration'];
		self::assertSame(['credentialRef' => ['credentialId' => 'credential-uuid']], $configuration['authentication']['credential']);
		self::assertSame('signedJwtExchange', $configuration['authentication']['type']);
		self::assertSame(['appId' => '4242', 'slug' => 'zuiddrecht-integriq', 'name' => 'Zuiddrecht integriq', 'owner' => 'example-org'], $configuration['registration']['state']['facts']);
		self::assertSame(['organisation', false], [$configuration['registration']['state']['scope'], $configuration['registration']['state']['installed']]);
		self::assertEquals([new AppCredentialOwner(userId: 'admin', organisation: 'org-uuid')], $this->mintedFor);
		self::assertStringNotContainsString('synthetic-', (string) json_encode($this->stored));
	}//end testTheCodeExchangeMintsTheSameCredential()

	/**
	 * An app created by hand is stored like a registered one, from the credential's own field names.
	 *
	 * @return void
	 */
	public function testAManualAppIsStoredLikeARegisteredOne(): void {
		$result = $this->callbackStep([])->manual(
			source: $this->source(),
			userId: 'admin',
			form: ['appId' => ' 4242 ', 'privateKeyPem' => 'synthetic-pem', 'installationId' => '9', 'unknown' => 'dropped']
		);

		self::assertSame(['outcome' => 'connected', 'redirect' => ''], $result);
		self::assertSame([['github-app', 'generic-private-key', ['installationId' => '9', 'appId' => '4242', 'privateKeyPem' => 'synthetic-pem']]], $this->minted);
		self::assertSame([], $this->sent);
		$configuration = $this->stored['configuration'];
		self::assertSame(['credentialRef' => ['credentialId' => 'credential-uuid']], $configuration['authentication']['credential']);
		self::assertSame(
			['credentialId' => 'credential-uuid', 'facts' => ['installationId' => '9', 'appId' => '4242'], 'installed' => true, 'manual' => true, 'scope' => 'organisation'],
			$configuration['registration']['state']
		);
	}//end testAManualAppIsStoredLikeARegisteredOne()

	/**
	 * A manual app without a required field mints nothing.
	 *
	 * @return void
	 */
	public function testAManualAppNeedsItsRequiredFields(): void {
		try {
			$this->callbackStep([])->manual(source: $this->source(), userId: 'admin', form: ['appId' => '4242', 'privateKeyPem' => '  ']);
			self::fail('A missing private key must be refused.');
		} catch (\RuntimeException $exception) {
			self::assertSame('Fill in privateKeyPem.', $exception->getMessage());
		}

		self::assertSame([], $this->minted);
	}//end testAManualAppNeedsItsRequiredFields()

	/**
	 * The install callback writes the installation id into the credential and the facts.
	 *
	 * @return void
	 */
	public function testTheInstallCallbackRecordsTheInstallation(): void {
		$this->stored['configuration']['registration']['state'] = ['credentialId' => 'credential-uuid', 'facts' => ['slug' => 'x'], 'installed' => false];
		$state = (new AppRegistrationNonce(config: $this->config()))->issue(userId: 'admin', sourceId: 'source-uuid', now: time());

		$result = $this->callbackStep([])->handle(source: $this->source(), userId: 'admin', query: ['installation_id' => '777', 'setup_action' => 'install', 'state' => $state]);

		self::assertSame(['outcome' => 'installed', 'redirect' => ''], $result);
		self::assertSame([['credential-uuid', 'installationId', '777']], $this->added);
		self::assertSame('777', $this->stored['configuration']['registration']['state']['facts']['installationId']);
		self::assertTrue($this->stored['configuration']['registration']['state']['installed']);

		$again = (new AppRegistrationNonce(config: $this->config()))->issue(userId: 'admin', sourceId: 'source-uuid', now: time());
		$this->expectException(RuntimeException::class);
		$this->callbackStep([])->handle(source: $this->source(), userId: 'admin', query: ['installation_id' => 'not a number', 'state' => $again]);
	}//end testTheInstallCallbackRecordsTheInstallation()

	/**
	 * The install callback needs the state the start of the install put in the URL: without it, or with a stale, foreign or used one, nothing is stored.
	 *
	 * @return void
	 */
	public function testTheInstallCallbackNeedsAValidState(): void {
		$this->stored['configuration']['registration']['state'] = ['credentialId' => 'credential-uuid', 'facts' => ['slug' => 'x'], 'installed' => false];
		$nonces = new AppRegistrationNonce(config: $this->config());
		$stale  = $nonces->issue(userId: 'admin', sourceId: 'source-uuid', now: (time() - 3601));

		$cases = [
			['admin', null, 'carries no state', false],
			['admin', $stale, 'more than an hour ago', false],
			['admin', $stale, 'No registration', false],
			['admin', 'wrong', 'does not match', true],
		];
		foreach ($cases as [$user, $given, $reason, $issue]) {
			if ($issue === true) {
				$nonces->issue(userId: 'admin', sourceId: 'source-uuid', now: time());
			}

			$query = ['installation_id' => '777', 'setup_action' => 'install'];
			if ($given !== null) {
				$query['state'] = $given;
			}

			try {
				$this->callbackStep([])->handle(source: $this->source(), userId: $user, query: $query);
				self::fail('The install callback went through.');
			} catch (RuntimeException $exception) {
				self::assertStringContainsString($reason, $exception->getMessage());
			}
		}

		self::assertSame([], $this->added);
		self::assertFalse($this->stored['configuration']['registration']['state']['installed']);
	}//end testTheInstallCallbackNeedsAValidState()

	/**
	 * The state the code exchange puts on the install URL is the one the install callback accepts, once.
	 *
	 * @return void
	 */
	public function testTheStateFromTheInstallRedirectCompletesTheInstallOnce(): void {
		$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
		parse_str((string) parse_url($start['action'], PHP_URL_QUERY), $query);
		$created = $this->callbackStep([new Response(201, [], (string) json_encode(self::conversionAnswer()))])->handle(
			source: $this->source(),
			userId: 'admin',
			query: ['code' => 'abc_123', 'state' => $query['state']]
		);
		parse_str((string) parse_url($created['redirect'], PHP_URL_QUERY), $install);

		$done = $this->callbackStep([])->handle(source: $this->source(), userId: 'admin', query: ['installation_id' => '777', 'state' => $install['state']]);
		self::assertSame('installed', $done['outcome']);
		self::assertSame([['credential-uuid', 'installationId', '777']], $this->added);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('No registration of this source was started by you');
		$this->callbackStep([])->handle(source: $this->source(), userId: 'admin', query: ['installation_id' => '778', 'state' => $install['state']]);
	}//end testTheStateFromTheInstallRedirectCompletesTheInstallOnce()

	/**
	 * A registered and installed App is what the github-api source waits for: its `preferSource`
	 * switches to github-app, whose authentication references the organisation credential.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#requirement-the-github-app-is-connected-through-the-github-app-sources-registration-req-gha-011
	 */
	public function testARegisteredAndInstalledAppSwitchesTheGitHubApiSource(): void {
		$api = json_decode((string) file_get_contents(__DIR__.'/../../../../configurations/github-issues/sources/github-api.json'), true);
		self::assertFalse(SourcePreference::connected(sourceData: $api, preferredData: $this->stored));

		$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
		parse_str((string) parse_url($start['action'], PHP_URL_QUERY), $query);
		$created = $this->callbackStep([new Response(201, [], (string) json_encode(self::conversionAnswer()))])
			->handle(source: $this->source(), userId: 'admin', query: ['code' => 'abc_123', 'state' => $query['state']]);
		self::assertFalse(SourcePreference::connected(sourceData: $api, preferredData: $this->stored));

		parse_str((string) parse_url($created['redirect'], PHP_URL_QUERY), $install);
		$this->callbackStep([])->handle(source: $this->source(), userId: 'admin', query: ['installation_id' => '777', 'state' => $install['state']]);

		self::assertSame('github-app', SourcePreference::preferred(sourceData: $api));
		self::assertTrue(SourcePreference::connected(sourceData: $api, preferredData: $this->stored));
		$state = $this->stored['configuration']['registration']['state'];
		self::assertSame(['credential-uuid', 'organisation', true], [$state['credentialId'], $state['scope'], $state['installed']]);
		self::assertSame(['credentialRef' => ['credentialId' => 'credential-uuid']], $this->stored['configuration']['authentication']['credential']);
	}//end testARegisteredAndInstalledAppSwitchesTheGitHubApiSource()

	/**
	 * A stale, foreign or missing nonce stops the callback before any conversion call.
	 *
	 * @return void
	 */
	public function testAStaleNonceIsRefusedBeforeAnyCall(): void {
		$nonces = new AppRegistrationNonce(config: $this->config());
		$state  = $nonces->issue(userId: 'admin', sourceId: 'source-uuid', now: (time() - 3601));

		foreach ([['admin', $state, 'more than an hour ago'], ['admin', 'other', 'No registration'], ['other', $state, 'No registration']] as [$user, $given, $reason]) {
			try {
				$this->callbackStep([new Response(201, [], '{}')])->handle(source: $this->source(), userId: $user, query: ['code' => 'abc', 'state' => $given]);
				self::fail('The callback went through.');
			} catch (RuntimeException $exception) {
				self::assertStringContainsString($reason, $exception->getMessage());
			}
		}

		self::assertSame([], $this->sent);
		self::assertSame([], $this->minted);
	}//end testAStaleNonceIsRefusedBeforeAnyCall()

	/**
	 * A refused or incomplete conversion mints nothing.
	 *
	 * @return void
	 */
	public function testARefusedConversionMintsNothing(): void {
		$answers = [
			[new Response(422, [], '{}'), 'HTTP 422'],
			[new Response(201, [], (string) json_encode(['id' => 1, 'slug' => 'x'])), 'without privateKeyPem'],
			[new Response(201, [], 'oops'), 'without an object'],
		];
		foreach ($answers as [$answer, $reason]) {
			$start = $this->starter()->start(source: $this->source(), userId: 'admin', form: ['ownerType' => 'user']);
			parse_str((string) parse_url($start['action'], PHP_URL_QUERY), $query);
			try {
				$this->callbackStep([$answer])->handle(source: $this->source(), userId: 'admin', query: ['code' => 'abc', 'state' => $query['state']]);
				self::fail('The conversion was accepted.');
			} catch (RuntimeException $exception) {
				self::assertStringContainsString($reason, $exception->getMessage());
			}
		}

		self::assertSame([], $this->minted);
	}//end testARefusedConversionMintsNothing()

	/**
	 * The template's token exchange sends what GitHubInstallationTokens sent, as recorded at the same clock.
	 *
	 * @return void
	 */
	public function testTheTemplateMintsTokensLikeTheTokenProvider(): void {
		$pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($pair, $pem);
		$credential = ['appId' => '4242', 'installationId' => '777', 'privateKeyPem' => (string) $pem];

		$generic = [];
		$stack   = HandlerStack::create(new MockHandler([new Response(201, [], '{"token":"t-1","expires_at":"2099-01-01T00:00:00Z"}')]));
		$stack->push(Middleware::history($generic));
		$authentication = $this->stored['configuration']['authentication'];
		$authentication['credential'] = (string) json_encode($credential);
		$service = new AuthenticationService(new ArrayLoader([]), new SignedJwtExchange(http: new Client(['handler' => $stack]), clock: static fn (): int => 1766300000));
		self::assertSame('t-1', $service->fetchSignedJwtExchangeToken($authentication));

		$theirs = self::recorded()['tokenRequest'];
		$ours   = $generic[0]['request'];
		self::assertSame([$theirs['uri'], $theirs['method']], [(string) $ours->getUri(), $ours->getMethod()]);
		self::assertSame($theirs['accept'], $ours->getHeaderLine('Accept'));
		$claims = static fn (string $authorization): array => (array) json_decode((string) base64_decode(strtr(explode('.', $authorization)[1], '-_', '+/')), true);
		self::assertEquals($theirs['claims'], $claims($ours->getHeaderLine('Authorization')));
	}//end testTheTemplateMintsTokensLikeTheTokenProvider()

	/**
	 * The controller answers the auto-post page, sends the browser on after the code, and back after the install.
	 *
	 * @return void
	 */
	public function testTheController(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->method('findSourceRaw')->willReturnCallback(fn (string $uuid): ?ObjectEntity => ($uuid === 'source-uuid' ? $this->source() : null));
		$store->method('updateSource')->willReturnCallback(function (string $uuid, array $changes): void {
			$this->stored['configuration'] = array_replace($this->stored['configuration'], $changes['configuration']);
		});
		$request = $this->createMock(IRequest::class);
		// The state is the nonce the start step issued, read when the callback runs.
		$request->method('getParams')->willReturnCallback(
			fn (): array => ['ownerType' => 'user', 'installation_id' => '9', 'state' => (json_decode((string) reset($this->preferences), true)['nonce'] ?? null)]
		);
		$this->stored['configuration']['registration']['state'] = ['credentialId' => 'credential-uuid'];

		$controller = new AppRegistrationController('integriq', $request, $this->starter(), $this->callbackStep([]), $store, $session, $this->urls(), $l10n, $this->createMock(AppRegistrationDisconnect::class));

		$page = $controller->start(id: 'source-uuid');
		self::assertInstanceOf(TemplateResponse::class, $page);
		self::assertSame('app-registration', $page->getTemplateName());
		self::assertStringStartsWith('https://github.com/settings/apps/new', $page->getParams()['action']);

		$back = $controller->callback(id: 'source-uuid');
		self::assertInstanceOf(RedirectResponse::class, $back);
		self::assertSame('https://cloud.example/index.php/settings/admin/integriq?appRegistration=installed#connections', $back->getRedirectURL());

		$missing = $controller->start(id: 'missing');
		self::assertInstanceOf(RedirectResponse::class, $missing);
		self::assertStringContainsString('appRegistrationError=', $missing->getRedirectURL());

		$disconnector = $this->createMock(AppRegistrationDisconnect::class);
		$disconnector->expects(self::once())->method('disconnect')->willReturn(['disconnected' => true, 'credentialRemoved' => true, 'brokerMessage' => '']);
		$wired = new AppRegistrationController('integriq', $request, $this->starter(), $this->callbackStep([]), $store, $session, $this->urls(), $l10n, $disconnector);
		self::assertSame(['disconnected' => true, 'credentialRemoved' => true, 'brokerMessage' => ''], $wired->disconnect(id: 'source-uuid')->getData());
		self::assertSame(404, $wired->disconnect(id: 'missing')->getStatus());

		$manualRequest = $this->createMock(IRequest::class);
		$manualRequest->method('getParams')->willReturn(['appId' => '4242', 'privateKeyPem' => 'synthetic-pem']);
		$manual = new AppRegistrationController('integriq', $manualRequest, $this->starter(), $this->callbackStep([]), $store, $session, $this->urls(), $l10n, $this->createMock(AppRegistrationDisconnect::class));
		self::assertSame(['outcome' => 'connected'], $manual->manual(id: 'source-uuid')->getData());
		self::assertSame(404, $manual->manual(id: 'missing')->getStatus());
		$incomplete = $this->createMock(IRequest::class);
		$incomplete->method('getParams')->willReturn(['appId' => '4242']);
		$refused = (new AppRegistrationController('integriq', $incomplete, $this->starter(), $this->callbackStep([]), $store, $session, $this->urls(), $l10n, $this->createMock(AppRegistrationDisconnect::class)))->manual(id: 'source-uuid');
		self::assertSame([400, ['message' => 'Fill in privateKeyPem.']], [$refused->getStatus(), $refused->getData()]);
	}//end testTheController()
}//end class

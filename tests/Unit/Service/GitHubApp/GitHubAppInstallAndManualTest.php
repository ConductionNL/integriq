<?php

/**
 * Tests for the install callback, the manual fallback and the broker reads and writes behind them.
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
use InvalidArgumentException;
use OCA\Integriq\Controller\GitHubAppManifestController;
use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionFacts;
use OCA\Integriq\Service\GitHubApp\GitHubAppConversion;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialStore;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialWrite;
use OCA\Integriq\Service\GitHubApp\GitHubAppDisconnect;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifest;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestFlow;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestNonce;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestSteps;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
 */
final class GitHubAppInstallAndManualTest extends TestCase {
	/**
	 * In-memory app values.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * The fake broker.
	 *
	 * @var GitHubAppFakeBroker
	 */
	private GitHubAppFakeBroker $broker;

	/**
	 * A fresh broker per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->broker = new GitHubAppFakeBroker();
	}//end setUp()

	/**
	 * The install callback writes the installation id into the stored credential and the facts,
	 * then runs the connection test (which here cannot read the credential, so it fails offline).
	 *
	 * @return void
	 */
	public function testInstallRecordsTheInstallationId(): void {
		$this->values['a:integriq:github_app_connection'] = json_encode(['credentialId' => 'cred-1', 'appId' => '42', 'slug' => 's', 'name' => 'n', 'owner' => 'o', 'installationId' => '']);
		$this->broker->secrets['cred-1'] = json_encode(['appId' => '42', 'installationId' => '', 'privateKeyPem' => 'pem']);
		$flow = $this->flow();

		$test = $flow->install(userId: 'admin', installationId: '987');

		$this->assertFalse(condition: $test['ok']);
		$this->assertSame(expected: '987', actual: json_decode($this->broker->secrets['cred-1'], true)['installationId']);
		$this->assertSame(expected: '987', actual: $flow->facts()['installationId']);
	}//end testInstallRecordsTheInstallationId()

	/**
	 * Install refuses before anything was created, and refuses a non-numeric installation id.
	 *
	 * @return void
	 */
	public function testInstallRefusesWithoutAnAppOrAnId(): void {
		try {
			$this->flow()->install(userId: 'admin', installationId: '1');
			$this->fail('Install without an App must throw.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: 'No GitHub App was created', haystack: $exception->getMessage());
		}

		$this->values['a:integriq:github_app_connection'] = json_encode(['credentialId' => 'cred-1']);
		$this->expectExceptionMessage('no installation id');
		$this->flow()->install(userId: 'admin', installationId: 'abc');
	}//end testInstallRefusesWithoutAnAppOrAnId()

	/**
	 * The manual fallback validates, mints through the value-object API and stores the facts.
	 *
	 * @return void
	 */
	public function testManualStoresAnExistingApp(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, $pem);
		$flow   = $this->flow();
		$answer = $flow->manual(userId: 'admin', form: ['appId' => '42', 'installationId' => '7', 'privateKeyPem' => $pem, 'webhookSecret' => 'whsec']);

		$this->assertSame(expected: 'cred-1', actual: $answer['credentialId']);
		$this->assertFalse(condition: $answer['test']['ok']);
		$this->assertCount(expectedCount: 1, haystack: $this->broker->mints);
		$this->assertSame(expected: GitHubAppCredentialStore::PROVIDER, actual: $this->broker->mints[0][0]->provider);
		$this->assertSame(expected: ['credentialId' => 'cred-1', 'appId' => '42', 'slug' => '', 'name' => '', 'owner' => '', 'installationId' => '7'], actual: $flow->facts());

		$this->expectExceptionMessage('are numbers');
		$flow->manual(userId: 'admin', form: ['appId' => 'x', 'installationId' => '7', 'privateKeyPem' => $pem]);
	}//end testManualStoresAnExistingApp()

	/**
	 * The default name, a typed name and the webhook reachability come from config and the URLs.
	 *
	 * @return void
	 */
	public function testNamesAndWebhookReachability(): void {
		$flow = $this->flow();
		$this->assertSame(expected: 'Nextcloud integriq', actual: $flow->defaultName());
		$this->assertTrue(condition: $flow->webhookPublic());

		$start    = $flow->start(userId: 'admin', form: ['ownerType' => 'user', 'name' => 'My own App']);
		$manifest = json_decode($start['manifest'], true);
		$this->assertSame(expected: 'My own App', actual: $manifest['name']);
		$this->assertStringStartsWith(prefix: 'https://github.com/settings/apps/new?state=', string: $start['action']);

		$this->expectException(InvalidArgumentException::class);
		GitHubAppManifest::name(name: str_repeat('x', 35));
	}//end testNamesAndWebhookReachability()

	/**
	 * A conversion code, answer or body GitHub could not have sent is refused.
	 *
	 * @return void
	 */
	public function testMalformedConversionsAreRefused(): void {
		$cases = [
			static fn () => GitHubAppConversion::code(code: 'bad code!'),
			static fn () => GitHubAppConversion::convertedApp(app: ['id' => 1, 'slug' => 'Not A Slug', 'pem' => 'k']),
			static fn () => GitHubAppConversion::conversionObject(body: '"text"'),
		];
		foreach ($cases as $index => $case) {
			try {
				$case();
				$this->fail('Case '.$index.' must throw.');
			} catch (RuntimeException $exception) {
				$this->assertStringContainsString(needle: 'GitHub', haystack: $exception->getMessage());
			}
		}
	}//end testMalformedConversionsAreRefused()

	/**
	 * Every broker failure becomes a RuntimeException that names no secret.
	 *
	 * @return void
	 */
	public function testTheStoreTurnsBrokerFailuresIntoMessages(): void {
		$store = new GitHubAppCredentialStore(container: $this->container());
		$write = new GitHubAppCredentialWrite(userId: 'admin', target: 'cred-1', secret: ['appId' => '1']);

		$this->assertThrowsMessage(fn () => $store->stored(broker: $this->broker, write: $write), 'is not a GitHub App connection');
		$this->broker->nextId = '';
		$this->assertThrowsMessage(fn () => $store->mint(write: $write), 'without an id');
		$this->assertThrowsMessage(fn () => $store->rewrite(broker: new \stdClass(), write: $write), 'cannot record the installation id');

		$this->broker->refuse = true;
		$this->assertThrowsMessage(fn () => $store->stored(broker: $this->broker, write: $write), 'could not be read');
		$this->assertThrowsMessage(fn () => $store->mint(write: $write), 'refused to store');
		$this->assertThrowsMessage(fn () => $store->rewrite(broker: $this->broker, write: $write), 'could not be recorded');

		$missing = $this->createMock(ContainerInterface::class);
		$missing->method('get')->willThrowException(new RuntimeException('none'));
		$this->assertThrowsMessage(fn () => (new GitHubAppCredentialStore(container: $missing))->broker(), 'not available');
	}//end testTheStoreTurnsBrokerFailuresIntoMessages()

	/**
	 * The controller answers the facts, posts a started creation on to GitHub and sends errors back to the tab.
	 *
	 * @return void
	 */
	public function testTheRoutesAnswerAndRedirect(): void {
		$show = $this->controller(params: [])->show();
		$this->assertInstanceOf(expected: JSONResponse::class, actual: $show);
		$this->assertSame(expected: ['connection' => [], 'defaultName' => 'Nextcloud integriq', 'webhookPublic' => true], actual: $show->getData());

		$start = $this->controller(params: ['ownerType' => 'organization', 'organization' => 'example-org'])->start();
		$this->assertInstanceOf(expected: TemplateResponse::class, actual: $start);
		$this->assertStringStartsWith(prefix: 'https://github.com/organizations/example-org/', string: $start->getParams()['action']);
		$this->assertStringContainsString(needle: 'https://github.com', haystack: $start->getContentSecurityPolicy()->buildPolicy());

		$refused = $this->controller(params: ['ownerType' => 'organization', 'organization' => '../evil'])->start();
		$this->assertInstanceOf(expected: RedirectResponse::class, actual: $refused);
		$this->assertStringContainsString(needle: '?githubAppError=', haystack: $refused->getRedirectURL());
		$this->assertStringEndsWith(suffix: '#connections', string: $refused->getRedirectURL());

		$callback = $this->controller(params: [])->callback(code: 'code', state: 'not-the-nonce');
		$this->assertStringContainsString(needle: 'githubAppError=', haystack: $callback->getRedirectURL());

		$anonymous = $this->controller(params: [], signedIn: false)->callback(code: 'code', state: 'x');
		$this->assertStringContainsString(needle: 'githubAppError=Sign', haystack: $anonymous->getRedirectURL());
	}//end testTheRoutesAnswerAndRedirect()

	/**
	 * The install route reports a failed test or an error; the manual route answers JSON or a 400.
	 *
	 * @return void
	 */
	public function testTheInstallAndManualRoutes(): void {
		$none = $this->controller(params: ['installation_id' => '5'])->installed();
		$this->assertStringContainsString(needle: 'githubAppError=', haystack: $none->getRedirectURL());

		$this->values['a:integriq:github_app_connection'] = json_encode(['credentialId' => 'cred-1']);
		$this->broker->secrets['cred-1'] = json_encode(['appId' => '42']);
		$installed = $this->controller(params: ['installation_id' => '5'])->installed();
		$this->assertStringContainsString(needle: 'githubApp=installed-test-failed', haystack: $installed->getRedirectURL());

		$bad = $this->controller(params: ['appId' => 'x'])->manual();
		$this->assertSame(expected: 400, actual: $bad->getStatus());
		$this->assertStringContainsString(needle: 'numbers', haystack: $bad->getData()['message']);

		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, $pem);
		$good = $this->controller(params: ['appId' => '42', 'installationId' => '7', 'privateKeyPem' => $pem])->manual();
		$this->assertSame(expected: 200, actual: $good->getStatus());
		$this->assertSame(expected: 'cred-1', actual: $good->getData()['credentialId']);
	}//end testTheInstallAndManualRoutes()

	/**
	 * The controller over the flow, with these request parameters.
	 *
	 * @param array<string, mixed> $params   The request parameters.
	 * @param bool                 $signedIn Whether an administrator is signed in.
	 *
	 * @return GitHubAppManifestController
	 */
	private function controller(array $params, bool $signedIn=true): GitHubAppManifestController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(static fn (string $key): mixed => ($params[$key] ?? null));

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $user : null);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example.org/settings/admin/integriq');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new GitHubAppManifestController(appName: 'integriq', request: $request, flow: $this->flow(), session: $session, urls: $urls, l10n: $l10n);
	}//end controller()

	/**
	 * Assert that a call throws a RuntimeException containing the message.
	 *
	 * @param callable $call    The call.
	 * @param string   $message Part of the expected message.
	 *
	 * @return void
	 */
	private function assertThrowsMessage(callable $call, string $message): void {
		try {
			$call();
			$this->fail('Expected: '.$message);
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: $message, haystack: $exception->getMessage());
			$this->assertStringNotContainsString(needle: 'BEGIN', haystack: $exception->getMessage());
		}
	}//end assertThrowsMessage()

	/**
	 * A container that answers the fake broker.
	 *
	 * @return ContainerInterface
	 */
	private function container(): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->broker);

		return $container;
	}//end container()

	/**
	 * The flow over in-memory config and the fake broker. The connection test reads through a container
	 * without a broker, so it fails at the credential step and never calls GitHub.
	 *
	 * @return GitHubAppManifestFlow
	 */
	private function flow(): GitHubAppManifestFlow {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example.org/');
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => 'https://cloud.example.org/apps/integriq/'.$route
		);

		$values = &$this->values;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, mixed $default='') use (&$values): string {
				if ($app === 'theming' && $key === 'name') {
					return ' ';
				}

				return $values["a:$app:$key"] ?? $default;
			}
		);
		$config->method('setAppValue')->willReturnCallback(
			static function (string $app, string $key, mixed $value) use (&$values): void {
				$values["a:$app:$key"] = (string) $value;
			}
		);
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

		$noBroker = $this->createMock(ContainerInterface::class);
		$noBroker->method('get')->willThrowException(new RuntimeException('none'));

		return new GitHubAppManifestFlow(steps: new GitHubAppManifestSteps(
			urls: $urls,
			config: $config,
			container: $this->container(),
			nonces: new GitHubAppManifestNonce(config: $config),
			connection: new GitHubAppConnection(
				check: new GitHubAppConnectionCheck(credentials: new GitHubAppCredentialReader(container: $noBroker)),
				disconnect: new GitHubAppDisconnect(
					facts: new GitHubAppConnectionFacts(config: $config),
					store: new GitHubAppCredentialStore(container: $noBroker),
					config: $config
				)
			),
			owners: $this->createMock(OwnerCheck::class),
			http: $this->createMock(ClientInterface::class),
			flows: $this->webhookFlows()
		));
	}//end flow()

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

<?php

/**
 * Tests for the shared GitHub App connection: its credential, its connection test and its permission warnings.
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
use OCA\Integriq\Controller\GitHubAppConnectionController;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionFacts;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialStore;
use OCA\Integriq\Service\GitHubApp\GitHubAppDisconnect;
use OCA\Integriq\Service\GitHubApp\GitHubAppPermissions;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Runs the connection test against GitHub answers recorded in tests/fixtures/github-app, with a
 * throwaway RSA key generated per run. No real App is involved.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppConnectionTest extends TestCase {
	/**
	 * The throwaway private key.
	 *
	 * @var string
	 */
	private static string $pem = '';

	/**
	 * Generate the throwaway key once.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, self::$pem);
	}//end setUpBeforeClass()

	/**
	 * Scenario "A working connection shows the App, its permissions and its repositories".
	 *
	 * @return void
	 */
	public function testAWorkingConnectionShowsTheAppItsPermissionsAndRepositories(): void {
		$calls  = [];
		$result = $this->check(installation: 'installation.json', calls: $calls, secret: ['webhookSecret' => 'whsec']);

		$this->assertTrue(condition: $result['ok']);
		$this->assertSame(expected: ['slug' => 'example-integriq', 'name' => 'Example integriq'], actual: $result['app']);
		$this->assertSame(expected: 'example-org', actual: $result['account']);
		$this->assertSame(expected: ['issues' => 'write', 'metadata' => 'read'], actual: $result['permissions']);
		$this->assertSame(expected: ['example-org/example-repo', 'example-org/other-repo'], actual: $result['repositories']);
		$this->assertSame(expected: 2, actual: $result['repositoryCount']);
		$this->assertTrue(condition: $result['webhookSecret']);
		$this->assertSame(expected: [], actual: $result['warnings']);
		$this->assertSame(
			expected: [
				'GET https://api.github.com/app',
				'GET https://api.github.com/app/installations/456789',
				'POST https://api.github.com/app/installations/456789/access_tokens',
				'GET https://api.github.com/installation/repositories?per_page=100',
			],
			actual: array_column($calls, 'call')
		);
		$this->assertStringStartsWith(prefix: 'Bearer ey', string: $calls[0]['auth']);
		$this->assertSame(expected: 'Bearer ghs_fixture-token-not-real', actual: $calls[3]['auth']);
	}//end testAWorkingConnectionShowsTheAppItsPermissionsAndRepositories()

	/**
	 * Scenario "A consumer that needs more than the App may do is warned about".
	 *
	 * @return void
	 */
	public function testAConsumerThatNeedsMoreIsWarnedAbout(): void {
		$calls  = [];
		$result = $this->check(installation: 'installation-read-only.json', calls: $calls);

		$this->assertTrue(condition: $result['ok']);
		$this->assertFalse(condition: $result['webhookSecret']);
		$this->assertSame(
			expected: [
				'issue-tracker-sync' => [
					'permissions' => ['issues' => ['needed' => 'write', 'granted' => 'read']],
					'events'      => ['issue_comment', 'label'],
				],
			],
			actual: $result['warnings']
		);
	}//end testAConsumerThatNeedsMoreIsWarnedAbout()

	/**
	 * Scenario "A failing step is named and no secret is shown": a wrong installation id.
	 *
	 * @return void
	 */
	public function testAFailingStepIsNamedWithoutASecret(): void {
		$calls  = [];
		$result = $this->check(installation: null, calls: $calls);

		$this->assertSame(
			expected: ['ok' => false, 'step' => 'installation', 'message' => 'GitHub answered HTTP 404.'],
			actual: $result
		);
		$this->assertCount(expectedCount: 2, haystack: $calls);
	}//end testAFailingStepIsNamedWithoutASecret()

	/**
	 * A personal access token as the key fails at the credential step without echoing it.
	 *
	 * @return void
	 */
	public function testAPersonalTokenFailsAtTheCredentialStep(): void {
		$pat    = 'ghp_'.str_repeat('B', 36);
		$secret = json_encode(['appId' => 1, 'installationId' => 2, 'privateKeyPem' => $pat]);
		$check  = new GitHubAppConnectionCheck(credentials: new GitHubAppCredentialReader(container: $this->container(secret: $secret)));
		$result = $check->check(credentialId: 'conn-1', http: $this->createMock(originalClassName: ClientInterface::class));

		$this->assertFalse(condition: $result['ok']);
		$this->assertSame(expected: 'credential', actual: $result['step']);
		$this->assertStringNotContainsString(needle: $pat, haystack: (string) json_encode($result));
	}//end testAPersonalTokenFailsAtTheCredentialStep()

	/**
	 * A higher level covers a lower one; an absent permission is reported as not granted.
	 *
	 * @return void
	 */
	public function testPermissionLevels(): void {
		$this->assertSame(expected: [], actual: GitHubAppPermissions::missing(granted: ['issues' => 'admin'], required: ['issues' => 'write']));
		$this->assertSame(
			expected: ['metadata' => ['needed' => 'read', 'granted' => null]],
			actual: GitHubAppPermissions::missing(granted: ['issues' => 'write'], required: ['issues' => 'write', 'metadata' => 'read'])
		);
	}//end testPermissionLevels()

	/**
	 * The optional webhook secret is carried when present and left out when empty.
	 *
	 * @return void
	 */
	public function testTheWebhookSecretIsOptional(): void {
		$with = GitHubAppCredentialReader::decode(secret: '{"appId":1,"installationId":2,"privateKeyPem":"pem","webhookSecret":"s"}');
		$none = GitHubAppCredentialReader::decode(secret: '{"appId":1,"installationId":2,"privateKeyPem":"pem","webhookSecret":""}');
		$this->assertSame(expected: 's', actual: $with['webhookSecret']);
		$this->assertArrayNotHasKey(key: 'webhookSecret', array: $none);
	}//end testTheWebhookSecretIsOptional()

	/**
	 * The admin endpoint refuses a request without a credential id and answers the test otherwise.
	 *
	 * Scenario "The Connections tab names the failing step": an id that names no connection fails at step credential.
	 *
	 * @spec openspec/specs/github-app-connection/spec.md#scenario-the-connections-tab-names-the-failing-step
	 *
	 * @return void
	 */
	public function testTheEndpointNeedsACredentialId(): void {
		$reader     = new GitHubAppCredentialReader(container: $this->container(secret: new RuntimeException('detail')));
		$config     = $this->createMock(originalClassName: IConfig::class);
		$disconnect = new GitHubAppDisconnect(
			facts: new GitHubAppConnectionFacts(config: $config),
			store: new GitHubAppCredentialStore(container: $this->createMock(originalClassName: ContainerInterface::class)),
			config: $config
		);
		$connection = new GitHubAppConnection(check: new GitHubAppConnectionCheck(credentials: $reader), disconnect: $disconnect);
		$request    = $this->createMock(originalClassName: IRequest::class);
		$controller = new GitHubAppConnectionController(appName: 'integriq', request: $request, connection: $connection);

		$this->assertSame(expected: 400, actual: $controller->test(credentialId: ' ')->getStatus());
		$answer = $controller->test(credentialId: 'conn-1')->getData();
		$this->assertSame(expected: false, actual: $answer['ok']);
		$this->assertSame(expected: 'credential', actual: $answer['step']);
		$this->assertStringNotContainsString(needle: 'detail', haystack: $answer['message']);
		$this->assertSame(expected: true, actual: $controller->disconnect()->getData()['disconnected']);
	}//end testTheEndpointNeedsACredentialId()

	/**
	 * GitHub answers that are not a JSON object fail their step, and odd fields read as empty.
	 *
	 * @return void
	 */
	public function testAnswersThatAreNotAnObjectFailTheirStep(): void {
		$calls = [];
		$this->assertSame(
			expected: ['ok' => false, 'step' => 'app', 'message' => 'GitHub answered invalid JSON.'],
			actual: $this->check(installation: 'installation.json', calls: $calls, override: ['GET https://api.github.com/app' => [200, 'body:not json']])
		);
		$this->assertSame(
			expected: ['ok' => false, 'step' => 'app', 'message' => 'GitHub answered without an object.'],
			actual: $this->check(installation: 'installation.json', calls: $calls, override: ['GET https://api.github.com/app' => [200, 'body:"text"']])
		);
		$odd    = ['GET https://api.github.com/app/installations/456789' => [200, 'body:{"permissions":"all","events":7}']];
		$result = $this->check(installation: 'installation.json', calls: $calls, override: $odd);
		$this->assertSame(expected: [[], []], actual: [$result['permissions'], $result['events']]);
	}//end testAnswersThatAreNotAnObjectFailTheirStep()

	/**
	 * A key that cannot sign fails the first step without a secret in the message.
	 *
	 * @return void
	 */
	public function testAKeyThatCannotSignFailsTheAppStep(): void {
		FunctionShadow::override('openssl_sign', static fn (): bool => false);
		try {
			$calls  = [];
			$result = $this->check(installation: 'installation.json', calls: $calls);
		} finally {
			FunctionShadow::reset();
		}

		$this->assertSame(expected: ['ok' => false, 'step' => 'app', 'message' => 'Could not sign the GitHub App JWT.'], actual: $result);
		$this->assertSame(expected: [], actual: $calls);
	}//end testAKeyThatCannotSignFailsTheAppStep()

	/**
	 * Run the check against the recorded answers.
	 *
	 * @param string|null          $installation The installation fixture, or null for a 404.
	 * @param array<int, mixed>    $calls        Collects each call made.
	 * @param array<string, mixed> $secret       Extra credential fields.
	 * @param array<string, array> $override     Answers replaced by call; a `body:` value is the body itself.
	 *
	 * @return array<string, mixed>
	 */
	private function check(?string $installation, array &$calls, array $secret=[], array $override=[]): array {
		$credential = json_encode(array_merge(['appId' => 123456, 'installationId' => 456789, 'privateKeyPem' => self::$pem], $secret));
		$found      = [404, null];
		if ($installation !== null) {
			$found = [200, $installation];
		}

		$answers    = [
			'GET https://api.github.com/app'                                    => [200, 'app.json'],
			'GET https://api.github.com/app/installations/456789'               => $found,
			'POST https://api.github.com/app/installations/456789/access_tokens' => [201, 'access-token.json'],
			'GET https://api.github.com/installation/repositories?per_page=100' => [200, 'repositories.json'],
		];
		$answers    = array_merge($answers, $override);
		$http       = $this->createMock(originalClassName: ClientInterface::class);
		$http->method('request')->willReturnCallback(
			static function (string $method, string $url, array $options) use (&$calls, $answers): Response {
				$call    = $method.' '.$url;
				$calls[] = ['call' => $call, 'auth' => $options['headers']['Authorization'] ?? ''];
				[$status, $file] = $answers[$call] ?? [500, null];
				$body = '{"message":"Not Found"}';
				if ($file !== null && str_starts_with($file, 'body:') === true) {
					$body = substr($file, 5);
				} else if ($file !== null) {
					$body = (string) file_get_contents(__DIR__.'/../../../fixtures/github-app/'.$file);
				}

				return new Response($status, ['Content-Type' => 'application/json'], $body);
			}
		);
		$check = new GitHubAppConnectionCheck(credentials: new GitHubAppCredentialReader(container: $this->container(secret: $credential)));

		return $check->check(credentialId: 'conn-1', http: $http);
	}//end check()

	/**
	 * A container whose broker answers with the given secret, or throws it.
	 *
	 * @param mixed $secret The answer.
	 *
	 * @return ContainerInterface
	 */
	private function container(mixed $secret): ContainerInterface {
		$broker = new class($secret) {
			/**
			 * Constructor.
			 *
			 * @param mixed $secret The answer.
			 */
			public function __construct(private readonly mixed $secret) {
			}//end __construct()

			/**
			 * The broker's resolve call.
			 *
			 * @param string $id    The credential id.
			 * @param string $appId The calling app.
			 *
			 * @return mixed
			 */
			public function resolveInjectable(string $id, string $appId): mixed {
				if ($this->secret instanceof \Throwable) {
					throw $this->secret;
				}

				return $this->secret;
			}//end resolveInjectable()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		return $container;
	}//end container()
}//end class

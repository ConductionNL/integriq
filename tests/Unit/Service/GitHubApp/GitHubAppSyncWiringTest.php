<?php

/**
 * Tests for the cloud-ready wiring of the one-click GitHub App flow.
 *
 * @category Tests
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

use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCA\Integriq\Service\Dso\DsoConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialReader;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialStore;
use OCA\Integriq\Service\GitHubApp\GitHubAppCredentialWrite;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestNonce;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestSteps;
use OCA\Integriq\Service\GitHubApp\GitHubAppSyncWiring;
use OCA\Integriq\Service\Intake\WebhookConnection;
use OCA\Integriq\Service\Intake\WebhookProfiles;
use OCA\Integriq\Service\WebhookSignatureService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The sync and webhook wiring, the broker check before a nonce, and the start refusal.
 */
final class GitHubAppSyncWiringTest extends TestCase {
	/**
	 * In-memory app config.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * The consumer data saveConsumer received.
	 *
	 * @var array<int, array{data: array<string, mixed>, uuid: ?string}>
	 */
	private array $saved = [];

	/**
	 * The sync gets the credential when it names none, and keeps a credential already chosen.
	 *
	 * @return void
	 */
	public function testTheSyncIsPointedAtTheCredentialOnlyWhenEmpty(): void {
		$this->values['issue_tracker_sync'] = json_encode(['repositories' => ['o/r'], 'credentialId' => '']);
		$wiring = new GitHubAppSyncWiring(config: $this->config(), container: $this->createMock(ContainerInterface::class));

		$this->assertTrue(condition: $wiring->wireSync(credentialId: 'cred-1'));
		$sync = json_decode($this->values['issue_tracker_sync'], true);
		$this->assertSame(expected: ['repositories' => ['o/r'], 'credentialId' => 'cred-1'], actual: $sync);

		$this->assertTrue(condition: $wiring->wireSync(credentialId: 'cred-1'));
		$this->assertFalse(condition: $wiring->wireSync(credentialId: 'cred-2'));
		$this->assertSame(expected: 'cred-1', actual: json_decode($this->values['issue_tracker_sync'], true)['credentialId']);

		unset($this->values['issue_tracker_sync']);
		$this->assertTrue(condition: $wiring->wireSync(credentialId: 'cred-3'));
		$this->assertSame(expected: ['credentialId' => 'cred-3'], actual: json_decode($this->values['issue_tracker_sync'], true));
	}//end testTheSyncIsPointedAtTheCredentialOnlyWhenEmpty()

	/**
	 * The conversion's webhook secret lands on the github-issues-webhook consumer, and a delivery
	 * signed with it verifies against that consumer's configuration.
	 *
	 * @return void
	 */
	public function testADeliverySignedWithTheConversionSecretVerifies(): void {
		$wiring = new GitHubAppSyncWiring(config: $this->config(), container: $this->webhookContainer(existing: null), brokerVerifies: false);

		$this->assertTrue(condition: $wiring->wireWebhook(app: self::app(secret: 'whsec-fixture')));
		$this->assertCount(expectedCount: 1, haystack: $this->saved);
		$data = $this->saved[0]['data'];
		$this->assertNull(actual: $this->saved[0]['uuid']);
		$this->assertSame(expected: 'github-issues-webhook', actual: $data['authorizationType']);
		$this->assertSame(expected: 'admin', actual: $data['userId']);

		$body      = '{"action":"opened"}';
		$signature = 'sha256='.hash_hmac('sha256', $body, 'whsec-fixture');
		$verifier  = new WebhookSignatureService(logger: $this->createMock(LoggerInterface::class));
		$this->assertTrue(condition: $verifier->verify(rawBody: $body, headerValue: $signature, config: $data['authorizationConfiguration']));
		$this->assertFalse(condition: $verifier->verify(rawBody: $body, headerValue: 'sha256='.hash_hmac('sha256', $body, 'other'), config: $data['authorizationConfiguration']));
	}//end testADeliverySignedWithTheConversionSecretVerifies()

	/**
	 * An existing consumer keeps its account and uuid; only the trust is replaced.
	 *
	 * @return void
	 */
	public function testAnExistingConsumerKeepsItsAccount(): void {
		$existing = $this->createMock(ObjectEntity::class);
		$existing->method('getObject')->willReturn(['name' => 'Mine', 'userId' => 'webhook-bot', 'authorizationConfiguration' => ['secret' => 'old']]);
		$existing->method('getUuid')->willReturn('consumer-1');
		$wiring = new GitHubAppSyncWiring(config: $this->config(), container: $this->webhookContainer(existing: $existing), brokerVerifies: false);

		$this->assertTrue(condition: $wiring->wireWebhook(app: self::app(secret: 'new-secret')));
		$this->assertSame(expected: 'consumer-1', actual: $this->saved[0]['uuid']);
		$this->assertSame(expected: 'webhook-bot', actual: $this->saved[0]['data']['userId']);
		$this->assertSame(expected: 'Mine', actual: $this->saved[0]['data']['name']);
		$this->assertSame(expected: 'new-secret', actual: $this->saved[0]['data']['authorizationConfiguration']['secret']);
		$this->assertSame(expected: 'github', actual: $this->saved[0]['data']['authorizationConfiguration']['scheme']);
	}//end testAnExistingConsumerKeepsItsAccount()

	/**
	 * No secret, or services that are not there, wire nothing and do not throw.
	 *
	 * @return void
	 */
	public function testWiringWithoutASecretOrServicesIsANoOp(): void {
		$wiring = new GitHubAppSyncWiring(config: $this->config(), container: $this->webhookContainer(existing: null), brokerVerifies: false);
		$this->assertFalse(condition: $wiring->wireWebhook(app: self::app(secret: '')));

		$other = $this->createMock(ContainerInterface::class);
		$other->method('get')->willReturn(new \stdClass());
		$this->assertFalse(condition: (new GitHubAppSyncWiring(config: $this->config(), container: $other))->wireWebhook(app: self::app(secret: 's')));

		$broken = $this->createMock(ContainerInterface::class);
		$broken->method('get')->willThrowException(new RuntimeException('none'));
		$this->assertFalse(condition: (new GitHubAppSyncWiring(config: $this->config(), container: $broken))->wireWebhook(app: self::app(secret: 's')));
		$this->assertSame(expected: [], actual: $this->saved);
	}//end testWiringWithoutASecretOrServicesIsANoOp()

	/**
	 * With OpenRegister verifying signatures, the consumer names the App credential and holds no secret.
	 *
	 * @return void
	 */
	public function testTheConsumerNamesTheCredentialWhenTheBrokerVerifies(): void {
		$wiring = new GitHubAppSyncWiring(config: $this->config(), container: $this->webhookContainer(existing: null), brokerVerifies: true);

		$this->assertTrue(condition: $wiring->wireWebhook(app: self::app(secret: 'whsec-fixture')));
		$trust = $this->saved[0]['data']['authorizationConfiguration'];
		$this->assertSame(expected: 'cred-1', actual: $trust['credentialRef']);
		$this->assertSame(expected: 'github', actual: $trust['scheme']);
		$this->assertSame(expected: 'X-Hub-Signature-256', actual: $trust['header']);
		$this->assertArrayNotHasKey(key: 'secret', array: $trust);
		$this->assertStringNotContainsString(needle: 'whsec-fixture', haystack: (string) json_encode($this->saved));
	}//end testTheConsumerNamesTheCredentialWhenTheBrokerVerifies()

	/**
	 * Without a credential id nothing is wired.
	 *
	 * @return void
	 */
	public function testWiringWithoutACredentialIsANoOp(): void {
		$wiring = new GitHubAppSyncWiring(config: $this->config(), container: $this->webhookContainer(existing: null), brokerVerifies: true);
		$app    = new GitHubAppCredentialWrite(userId: 'admin', target: '', secret: ['webhookSecret' => 's']);

		$this->assertFalse(condition: $wiring->wireWebhook(app: $app));
		$this->assertSame(expected: [], actual: $this->saved);
	}//end testWiringWithoutACredentialIsANoOp()

	/**
	 * The App as the conversion stores it.
	 *
	 * @param string $secret GitHub's webhook secret.
	 *
	 * @return GitHubAppCredentialWrite
	 */
	private static function app(string $secret): GitHubAppCredentialWrite {
		return new GitHubAppCredentialWrite(userId: 'admin', target: 'cred-1', secret: ['appId' => '1', 'webhookSecret' => $secret]);
	}//end app()

	/**
	 * Start refuses before a nonce is issued when the broker cannot store an App.
	 *
	 * @return void
	 */
	public function testStartRefusesBeforeANonceWhenTheBrokerCannotMint(): void {
		$cannotMint = $this->createMock(ContainerInterface::class);
		$cannotMint->method('get')->willReturn(new \stdClass());
		try {
			(new GitHubAppCredentialStore(container: $cannotMint))->assertCanMint();
			$this->fail('A broker without mint must be refused.');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(needle: 'Update OpenRegister', haystack: $exception->getMessage());
		}

		$config = $this->config();
		$config->expects($this->never())->method('setUserValue');
		$missing = $this->createMock(ContainerInterface::class);
		$missing->method('get')->willThrowException(new RuntimeException('none'));
		$steps = new GitHubAppManifestSteps(
			urls: $this->createMock(IURLGenerator::class),
			config: $config,
			container: $missing,
			nonces: new GitHubAppManifestNonce(config: $config),
			connection: new GitHubAppConnection(check: new GitHubAppConnectionCheck(credentials: new GitHubAppCredentialReader(container: $missing))),
			owners: $this->createMock(OwnerCheck::class)
		);

		$this->expectExceptionMessage('credential broker is not available');
		$steps->start(userId: 'admin', form: ['ownerType' => 'user']);
	}//end testStartRefusesBeforeANonceWhenTheBrokerCannotMint()

	/**
	 * A container answering the real webhook profiles, a webhook connection that finds the given
	 * consumer, and a consumer store that records what it saves.
	 *
	 * @param ObjectEntity|null $existing The stored consumer.
	 *
	 * @return ContainerInterface
	 */
	private function webhookContainer(?ObjectEntity $existing): ContainerInterface {
		$webhooks = $this->createMock(WebhookConnection::class);
		$webhooks->method('findConsumer')->willReturn($existing);
		$saved     = &$this->saved;
		$consumers = $this->createMock(DsoConnection::class);
		$consumers->method('saveConsumer')->willReturnCallback(
			function (array $data, ?string $uuid) use (&$saved): ObjectEntity {
				$saved[] = ['data' => $data, 'uuid' => $uuid];

				return $this->createMock(ObjectEntity::class);
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				[WebhookProfiles::class, new WebhookProfiles()],
				[WebhookConnection::class, $webhooks],
				[DsoConnection::class, $consumers],
			]
		);

		return $container;
	}//end webhookContainer()

	/**
	 * In-memory IConfig for app values.
	 *
	 * @return IConfig&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function config(): IConfig {
		$values = &$this->values;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, mixed $default='') use (&$values): string {
				return $values[$key] ?? $default;
			}
		);
		$config->method('setAppValue')->willReturnCallback(
			static function (string $app, string $key, mixed $value) use (&$values): void {
				$values[$key] = (string) $value;
			}
		);

		return $config;
	}//end config()
}//end class

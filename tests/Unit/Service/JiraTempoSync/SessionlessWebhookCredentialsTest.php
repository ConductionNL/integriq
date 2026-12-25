<?php

/**
 * Webhook credentials used without a session, inside OpenRegister's system operation.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\JiraTempoSync\BrokerJiraWebhookSecret;
use OCA\Integriq\Service\CredentialOwner;
use OCA\Integriq\Service\SessionlessCredentials;
use OCA\Integriq\Tests\Unit\Service\JiraTempoSync\Doubles\FakeSystemOperation;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;

/**
 * REQ-JTS-020: a public receiver only learns whether a delivery is signed, and a
 * background job resolves its secret inside OpenRegister's system operation.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-credentials-are-used-without-a-session-only-inside-openregisters-system-operation-req-jts-020
 */
class SessionlessWebhookCredentialsTest extends TestCase {
	/**
	 * A synthetic delivery body.
	 */
	private const BODY = '{"webhookEvent":"jira:issue_updated","issue":{"id":"10001"}}';

	/**
	 * A signed delivery verifies through the broker contract, for integriq, as the credential's owner.
	 *
	 * @return void
	 */
	public function testTheSignatureIsCheckedByTheBrokerAsTheCredentialOwner(): void {
		$system      = new FakeSystemOperation(secrets: ['credential-1' => 'test-secret']);
		$credentials = $system->credentials();
		$signed      = ['X-Hub-Signature' => 'sha256='.hash_hmac('sha256', self::BODY, 'test-secret')];

		self::assertTrue(condition: $credentials->verifyWebhook(credentialId: 'credential-1', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $signed]));
		self::assertFalse(condition: $credentials->verifyWebhook(credentialId: 'credential-1', delivery: ['scheme' => 'jira', 'body' => self::BODY.' ', 'headers' => $signed]));
		self::assertFalse(condition: $credentials->verifyWebhook(credentialId: 'credential-2', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $signed]));
		self::assertSame(expected: ['verify', 'credential-1', 'integriq', FakeSystemOperation::OWNER, 'jsonMember:webhookSecret'], actual: $system->calls[0]);
		self::assertSame(expected: 'plain', actual: $system->calls[1][4]);
	}//end testTheSignatureIsCheckedByTheBrokerAsTheCredentialOwner()

	/**
	 * No credential configured, or an OpenRegister that fails, refuses without asking further.
	 *
	 * @return void
	 */
	public function testAMissingCredentialOrAFailingOpenRegisterRefuses(): void {
		$system = new FakeSystemOperation(secrets: ['credential-1' => 'test-secret']);
		$signed = ['X-Hub-Signature' => 'sha256='.hash_hmac('sha256', self::BODY, 'test-secret')];

		self::assertFalse(condition: $system->credentials()->verifyWebhook(credentialId: ' ', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $signed]));
		self::assertSame(expected: [], actual: $system->calls);

		$broken = $this->createMock(originalClassName: ContainerInterface::class);
		$broken->method('get')->willThrowException(new RuntimeException('no such service'));
		$credentials = new SessionlessCredentials(container: $broken, logger: new NullLogger());
		self::assertFalse(condition: $credentials->verifyWebhook(credentialId: 'credential-1', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $signed]));
	}//end testAMissingCredentialOrAFailingOpenRegisterRefuses()

	/**
	 * On an OpenRegister without the broker contracts, or with a name that is a class and not the contract, a delivery is refused and a background resolve answers null; OpenRegister is never asked.
	 *
	 * @return void
	 */
	public function testWithoutOpenRegistersSessionlessApiDeliveriesAreRefusedAndResolvesAnswerNull(): void {
		$signed = ['X-Hub-Signature' => 'sha256='.hash_hmac('sha256', self::BODY, 'test-secret')];
		foreach ([FakeSystemOperation::ABSENT_CLASS, \stdClass::class] as $absent) {
			$system      = new FakeSystemOperation(secrets: ['credential-1' => 'test-secret']);
			$logger      = new class() extends AbstractLogger {
				/**
				 * The messages logged.
				 *
				 * @var list<string>
				 */
				public array $lines = [];

				/**
				 * Keep one line.
				 *
				 * @param mixed              $level   The level.
				 * @param string|Stringable  $message The message.
				 * @param array<mixed>       $context The context.
				 *
				 * @return void
				 */
				public function log($level, string|Stringable $message, array $context=[]): void {
					$this->lines[] = (string)$message;
				}//end log()
			};
			$credentials = new SessionlessCredentials(container: $system, logger: $logger, contracts: ['hmac' => $absent, 'injection' => $absent]);

			self::assertFalse(condition: $credentials->available(), message: $absent);
			self::assertFalse(condition: $credentials->verifyWebhook(credentialId: 'credential-1', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $signed]));
			self::assertFalse(condition: $credentials->verifyGitHub(credentialId: 'credential-1', delivery: ['payload' => self::BODY, 'signature' => 'sha256=x']));
			self::assertNull(actual: $credentials->resolve(credentialId: 'credential-1', purpose: 'source-call'));
			self::assertSame(expected: [], actual: $system->calls, message: $absent);
			self::assertCount(expectedCount: 3, haystack: $logger->lines, message: $absent);
			self::assertStringContainsString(needle: 'background resolve not served', haystack: $logger->lines[2]);
		}

		self::assertTrue(condition: SessionlessCredentials::offeredBy());
		self::assertFalse(condition: SessionlessCredentials::offeredBy(contract: FakeSystemOperation::ABSENT_CLASS));
	}//end testWithoutOpenRegistersSessionlessApiDeliveriesAreRefusedAndResolvesAnswerNull()

	/**
	 * A secret document signs with its webhookSecret member; a timestamped delivery with any key of a rotated set.
	 *
	 * @return void
	 */
	public function testSecretDocumentsSignThroughTheBrokerSelectors(): void {
		$system      = new FakeSystemOperation(secrets: ['credential-1' => '{"webhookSecret":"hub-key","token":"t"}', 'credential-2' => '{"old":"k1","new":"k2"}']);
		$credentials = $system->credentials();
		$hub         = ['X-Hub-Signature' => 'sha256='.hash_hmac('sha256', self::BODY, 'hub-key')];
		$stamped     = ['Tempo-Signature' => hash_hmac('sha256', self::BODY.'1700000000', 'k2'), 'Tempo-Timestamp' => '1700000000'];

		self::assertTrue(condition: $credentials->verifyWebhook(credentialId: 'credential-1', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $hub]));
		self::assertCount(expectedCount: 1, haystack: $system->calls);
		self::assertTrue(condition: $credentials->verifyWebhook(credentialId: 'credential-2', delivery: ['scheme' => 'tempo', 'body' => self::BODY, 'headers' => $stamped]));
		self::assertFalse(condition: $credentials->verifyWebhook(credentialId: 'credential-2', delivery: ['scheme' => 'tempo', 'body' => self::BODY, 'headers' => ['Tempo-Signature' => 'ab']]));
		self::assertCount(expectedCount: 2, haystack: $system->calls);
	}//end testSecretDocumentsSignThroughTheBrokerSelectors()

	/**
	 * A credential without a usable owner is never sent to the broker.
	 *
	 * @return void
	 */
	public function testACredentialWithoutAnOwnerIsNotSentToTheBroker(): void {
		$system = new FakeSystemOperation(secrets: ['credential-1' => 'test-secret']);
		$owner  = $this->createMock(originalClassName: CredentialOwner::class);
		$owner->method('ownerOf')->willReturn(null);
		$credentials = new SessionlessCredentials(container: $system, logger: new NullLogger(), owner: $owner);
		$signed      = ['X-Hub-Signature' => 'sha256='.hash_hmac('sha256', self::BODY, 'test-secret')];

		self::assertFalse(condition: $credentials->verifyWebhook(credentialId: 'credential-1', delivery: ['scheme' => 'jira', 'body' => self::BODY, 'headers' => $signed]));
		self::assertNull(actual: $credentials->resolve(credentialId: 'credential-1', purpose: 'source-call'));
		self::assertSame(expected: [], actual: $system->calls);
	}//end testACredentialWithoutAnOwnerIsNotSentToTheBroker()

	/**
	 * The registration's secret comes from the injection contract, as the owner, when there is no session.
	 *
	 * @return void
	 */
	public function testTheRegistrationSecretIsResolvedWithoutASession(): void {
		$system    = new FakeSystemOperation(secrets: ['credential-1' => 'test-secret']);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$secrets = new BrokerJiraWebhookSecret(container: $container, sessionless: $system->credentials(), userSession: $this->session(user: null));

		self::assertSame(expected: 'test-secret', actual: $secrets->secret(credentialId: 'credential-1'));
		self::assertSame(expected: '', actual: $secrets->secret(credentialId: 'credential-9'));
		self::assertSame(expected: ['resolve', 'credential-1', 'integriq', FakeSystemOperation::OWNER], actual: $system->calls[0]);
	}//end testTheRegistrationSecretIsResolvedWithoutASession()

	/**
	 * With a session the broker's own resolve answers, as before.
	 *
	 * @return void
	 */
	public function testWithASessionTheBrokerResolves(): void {
		$system = new FakeSystemOperation(secrets: ['credential-1' => 'system-secret']);
		$broker = new class() {
			/**
			 * The broker's resolve.
			 *
			 * @param string $credentialId The credential.
			 * @param string $appId        The app.
			 *
			 * @return string
			 */
			public function resolveInjectable(string $credentialId, string $appId): string {
				return 'session-secret';
			}//end resolveInjectable()
		};
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->with(BrokeredCallService::BROKER_CLASS)->willReturn($broker);
		$secrets = new BrokerJiraWebhookSecret(
			container: $container,
			sessionless: $system->credentials(),
			userSession: $this->session(user: $this->createMock(originalClassName: IUser::class))
		);

		self::assertSame(expected: 'session-secret', actual: $secrets->secret(credentialId: 'credential-1'));
		self::assertSame(expected: [], actual: $system->calls);
	}//end testWithASessionTheBrokerResolves()

	/**
	 * A session double.
	 *
	 * @param IUser|null $user The signed-in user.
	 *
	 * @return IUserSession
	 */
	private function session(?IUser $user): IUserSession {
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return $session;
	}//end session()
}//end class

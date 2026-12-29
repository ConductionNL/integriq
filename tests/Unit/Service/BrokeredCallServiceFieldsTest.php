<?php

/**
 * Integriq BrokeredCallService multi-field credential tests (integriq#2103).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

require_once __DIR__ . '/BrokeredCallServiceTest.php';

use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Credential\CredentialAccessDeniedException;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Fake broker with the field-aware resolver of openregister#4009.
 */
class FakeFieldBroker extends FakeInjectingBroker {

	/**
	 * The fields resolveInjectableFields() answers (null simulates a proxy credential).
	 *
	 * @var array<string, array{value: string, secret: bool}>|null
	 */
	public ?array $fields = [
		'url' => ['value' => 'https://zgw.example.nl/api', 'secret' => false],
		'login' => ['value' => 'client-17', 'secret' => true],
		'key' => ['value' => 'HMAC-SECRET', 'secret' => true],
		'tenant' => ['value' => 'gemeente-x', 'secret' => false],
	];

	/**
	 * Recorded resolveInjectableFields() requests.
	 *
	 * @var array<int, object>
	 */
	public array $fieldCalls = [];

	/**
	 * Read every field of a credential.
	 *
	 * @param object $request The inject request (credential, app, acting user).
	 *
	 * @return array|null The fields, or null for a proxy credential.
	 */
	public function resolveInjectableFields(object $request): ?array {
		$this->fieldCalls[] = $request;
		if ($this->throwable !== null) {
			throw $this->throwable;
		}

		return $this->fields;
	}//end resolveInjectableFields()
}//end class

/**
 * Tests for credential placeholders outside `authentication` and for named fields.
 */
#[CoversClass(\OCA\Integriq\Service\BrokeredCallService::class)]
class BrokeredCallServiceFieldsTest extends TestCase {

	private const UUID = '11111111-1111-1111-1111-111111111111';

	/**
	 * @var TestableBrokeredCallService
	 */
	private TestableBrokeredCallService $service;

	/**
	 * @var FakeFieldBroker
	 */
	private FakeFieldBroker $broker;

	/**
	 * @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * A service with a session user who owns the credential, and a field-aware broker.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$objectService = $this->createMock(ObjectService::class);
		$appManager    = $this->createMock(IAppManager::class);
		$userSession   = $this->createMock(IUserSession::class);
		$userManager   = $this->createMock(IUserManager::class);

		$appManager->method('isEnabledForUser')->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$userSession->method('getUser')->willReturn($user);
		$userManager->method('get')->willReturn($user);

		$objectService->method('find')->willReturnCallback(
			static function () {
				$credential = new ObjectEntity();
				$credential->setUuid(self::UUID);
				$credential->setOwner('alice');
				$credential->setObject(['name' => 'zgw-gemeente-x', 'allowedApps' => ['integriq']]);

				return $credential;
			}
		);

		$this->service = new TestableBrokeredCallService(
			$objectService,
			$appManager,
			$userSession,
			$userManager,
			$this->logger = $this->createMock(LoggerInterface::class),
			$this->createMock(ContainerInterface::class),
		);
		$this->broker  = new FakeFieldBroker();
		$this->service->brokerInstance = $this->broker;
	}//end setUp()

	/**
	 * A placeholder reading one field of the test credential.
	 *
	 * @param string|null $field The field, or null for none.
	 *
	 * @return array
	 */
	private function ref(?string $field): array {
		$inner = ['credentialId' => self::UUID];
		if ($field !== null) {
			$inner['field'] = $field;
		}

		return ['credentialRef' => $inner];
	}//end ref()

	/**
	 * Placeholders are found anywhere but in the secret positions.
	 *
	 * @return void
	 */
	public function testDetectsPlaceholdersOutsideTheSecretPositions(): void {
		$this->assertTrue($this->service->hasInjectableConfiguration(['location' => $this->ref('url')]));
		$this->assertTrue($this->service->hasInjectableConfiguration(['headers' => ['X-Client' => $this->ref('login')]]));
		$this->assertFalse($this->service->hasInjectableConfiguration(['authentication' => ['secret' => $this->ref(null)]]));
		$this->assertFalse($this->service->hasInjectableConfiguration(['cert' => $this->ref(null), 'ssl_key' => $this->ref('key')]));
		$this->assertFalse($this->service->hasInjectableConfiguration(['headers' => ['Accept' => 'application/json']]));
	}//end testDetectsPlaceholdersOutsideTheSecretPositions()

	/**
	 * URL and tenant come from one credential, read once; the secret positions are left alone.
	 *
	 * @return void
	 */
	public function testResolvesReadableFieldsFromOneRead(): void {
		$config = [
			'location' => $this->ref('url'),
			'headers' => ['X-Tenant' => $this->ref('tenant'), 'Accept' => 'application/json'],
			'authentication' => ['secret' => $this->ref(null)],
		];

		$hydrated = $this->service->hydrateInjectableConfiguration($config);

		$this->assertSame('https://zgw.example.nl/api', $hydrated['location']);
		$this->assertSame('gemeente-x', $hydrated['headers']['X-Tenant']);
		$this->assertSame('application/json', $hydrated['headers']['Accept']);
		$this->assertSame($config['authentication'], $hydrated['authentication']);
		$this->assertCount(1, $this->broker->fieldCalls);
		$this->assertSame(self::UUID, $this->broker->fieldCalls[0]->credentialId);
		$this->assertSame('integriq', $this->broker->fieldCalls[0]->appId);
	}//end testResolvesReadableFieldsFromOneRead()

	/**
	 * Every hydration reads afresh, so a rotated value is used by the next call.
	 *
	 * @return void
	 */
	public function testEveryHydrationReadsAfresh(): void {
		$this->service->hydrateInjectableConfiguration(['location' => $this->ref('url')]);
		$this->broker->fields['url']['value'] = 'https://rotated.example.nl';

		$hydrated = $this->service->hydrateInjectableConfiguration(['location' => $this->ref('url')]);

		$this->assertSame('https://rotated.example.nl', $hydrated['location']);
		$this->assertCount(2, $this->broker->fieldCalls);
	}//end testEveryHydrationReadsAfresh()

	/**
	 * A secret field outside the secret positions is refused and never returned.
	 *
	 * @return void
	 */
	public function testRefusesASecretFieldOutsideTheSecretPositions(): void {
		try {
			$this->service->hydrateInjectableConfiguration(['query' => ['apiKey' => $this->ref('key')]]);
			$this->fail('A secret field in the query must be refused.');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('configuration.query.apiKey', $exception->getMessage());
			$this->assertStringContainsString('secret', $exception->getMessage());
			$this->assertStringNotContainsString('HMAC-SECRET', $exception->getMessage());
		}
	}//end testRefusesASecretFieldOutsideTheSecretPositions()

	/**
	 * A placeholder naming no field reads `key`, which is secret, so it is refused outside authentication.
	 *
	 * @return void
	 */
	public function testRefusesAPlaceholderWithoutFieldOutsideAuthentication(): void {
		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('"key"');

		$this->service->hydrateInjectableConfiguration(['headers' => ['X-Token' => $this->ref(null)]]);
	}//end testRefusesAPlaceholderWithoutFieldOutsideAuthentication()

	/**
	 * A field the credential does not hold is a configuration error that names the fields it does hold.
	 *
	 * @return void
	 */
	public function testAMissingFieldNamesTheFieldsThatExist(): void {
		try {
			$this->service->hydrateInjectableConfiguration(['location' => $this->ref('endpoint')]);
			$this->fail('A field the credential does not hold must be refused.');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('"endpoint"', $exception->getMessage());
			$this->assertStringContainsString('url, login, key, tenant', $exception->getMessage());
		}
	}//end testAMissingFieldNamesTheFieldsThatExist()

	/**
	 * A broker without the field read (OpenRegister before #4009) fails closed with an upgrade hint.
	 *
	 * @return void
	 */
	public function testABrokerWithoutFieldReadsFailsClosed(): void {
		$this->service->brokerInstance = new FakeInjectingBroker();

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('resolveInjectableFields');

		$this->service->hydrateInjectableConfiguration(['location' => $this->ref('url')]);
	}//end testABrokerWithoutFieldReadsFailsClosed()

	/**
	 * A configuration without placeholders outside the secret positions is returned as is, without a broker read.
	 *
	 * @return void
	 */
	public function testAConfigurationWithoutPlaceholdersIsReturnedUnread(): void {
		$config = ['location' => 'https://plain.example.nl', 'authentication' => ['secret' => $this->ref(null)]];

		$this->assertSame($config, $this->service->hydrateInjectableConfiguration($config));
		$this->assertSame([], $this->broker->fieldCalls);
	}//end testAConfigurationWithoutPlaceholdersIsReturnedUnread()

	/**
	 * A broker refusal is logged and becomes a configuration error naming the fix; the next read starts afresh.
	 *
	 * @return void
	 */
	public function testABrokerRefusalIsAConfigurationError(): void {
		$this->broker->throwable = new CredentialAccessDeniedException('app not allowed');
		$this->logger->expects($this->once())->method('warning')->with(
			'[BrokeredCallService] credential broker refused a field read',
			$this->callback(
				static fn (array $context): bool => $context['credentialId'] === self::UUID
					&& $context['reason'] === 'app not allowed'
					&& $context['sessionless'] === false
			)
		);

		try {
			$this->service->hydrateInjectableConfiguration(['location' => $this->ref('url')]);
			$this->fail('A broker refusal must surface as a configuration error.');
		} catch (BrokeredCallConfigurationException $exception) {
			$this->assertStringContainsString('refused to read the credential (app not allowed)', $exception->getMessage());
			$this->assertStringContainsString('Add "integriq" to the credential\'s allowedApps', $exception->getMessage());
		}

		$this->broker->throwable = null;
		$hydrated = $this->service->hydrateInjectableConfiguration(['location' => $this->ref('url')]);
		$this->assertSame('https://zgw.example.nl/api', $hydrated['location']);
		$this->assertCount(2, $this->broker->fieldCalls);
	}//end testABrokerRefusalIsAConfigurationError()

	/**
	 * A host-locked proxy credential is never read app-side.
	 *
	 * @return void
	 */
	public function testAProxyCredentialIsRefused(): void {
		$this->broker->fields = null;

		$this->expectException(BrokeredCallConfigurationException::class);
		$this->expectExceptionMessage('host-locked proxy credential');

		$this->service->hydrateInjectableConfiguration(['location' => $this->ref('url')]);
	}//end testAProxyCredentialIsRefused()

	/**
	 * Under authentication a named field may be secret: login and key come from the same credential.
	 *
	 * @return void
	 */
	public function testAuthenticationReadsNamedFields(): void {
		$sourceData = [
			'configuration' => [
				'authentication' => [
					'clientId' => $this->ref('login'),
					'secret' => $this->ref('key'),
				],
			],
		];

		$hydrated = $this->service->hydrateInjectableCredentials($sourceData);

		$this->assertSame('client-17', $hydrated['configuration']['authentication']['clientId']);
		// `key` keeps the single-secret path, so a store without field reads still answers it.
		$this->assertSame('VAULT-SECRET', $hydrated['configuration']['authentication']['secret']);
		$this->assertCount(1, $this->broker->fieldCalls);
		$this->assertCount(1, $this->broker->resolveCalls);
	}//end testAuthenticationReadsNamedFields()

	/**
	 * A field must be a non-empty string, and unknown keys stay refused.
	 *
	 * @return void
	 */
	public function testRefusesMalformedReferences(): void {
		foreach ([['credentialId' => self::UUID, 'field' => ''], ['credentialId' => self::UUID, 'field' => 3], ['credentialId' => self::UUID, 'path' => 'url']] as $inner) {
			try {
				$this->service->hydrateInjectableConfiguration(['location' => ['credentialRef' => $inner]]);
				$this->fail('Malformed reference accepted: ' . json_encode($inner));
			} catch (BrokeredCallConfigurationException $exception) {
				$this->assertStringContainsString('credentialRef', $exception->getMessage());
			}
		}

		$this->assertSame([], $this->broker->fieldCalls);
	}//end testRefusesMalformedReferences()
}//end class

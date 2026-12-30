<?php

/**
 * Identity provider registrations: one per organisation and provider, and the
 * one readiness answer the screen shows and the adapter registry acts on.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\GovernmentIdpAdapterInterface;
use OCA\Integriq\Auth\Idp\Adapter\IdpKindAdapterFactories;
use OCA\Integriq\Auth\Idp\Adapter\OidcRelyingPartyAdapter;
use OCA\Integriq\Auth\Idp\Adapter\OidcRelyingPartyAdapterFactory;
use OCA\Integriq\Auth\Idp\Adapter\SamlServiceProviderAdapter;
use OCA\Integriq\Auth\Idp\Adapter\SamlServiceProviderAdapterFactory;
use OCA\Integriq\Auth\Idp\IdpAdapterRegistry;
use OCA\Integriq\Auth\Idp\IdpBrokerConfigInterface;
use OCA\Integriq\Auth\Idp\IdpReadiness;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use OCA\Integriq\Auth\Idp\IdpRegistrationService;
use OCA\Integriq\Auth\Idp\IdpSecretSeam;
use OCA\Integriq\Auth\Idp\LogGovernmentIdpAdapter;
use OCA\Integriq\Exception\IdpAssertionException;
use OCA\Integriq\Exception\IdpRegistrationConflictException;
use OCA\Integriq\Exception\IdpSecretRefusedException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-each-organisation-has-its-own-registration-per-provider-req-idpc-002
 */
#[CoversClass(\OCA\Integriq\Auth\Idp\IdpRegistrationService::class)]
#[CoversClass(\OCA\Integriq\Auth\Idp\IdpRegistration::class)]
#[CoversClass(\OCA\Integriq\Auth\Idp\IdpReadiness::class)]
#[CoversClass(\OCA\Integriq\Auth\Idp\IdpAdapterRegistry::class)]
#[CoversClass(\OCA\Integriq\Exception\IdpRegistrationConflictException::class)]
#[UsesClass(\OCA\Integriq\Auth\Idp\LogGovernmentIdpAdapter::class)]
#[UsesClass(\OCA\Integriq\Exception\IdpSecretRefusedException::class)]
#[UsesClass(\OCA\Integriq\Exception\IdpAssertionException::class)]
class IdpRegistrationServiceTest extends TestCase {

	/**
	 * The stored idpRegistration objects.
	 *
	 * @var list<ObjectEntity>
	 */
	private array $stored = [];

	/**
	 * Every object saved.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $saved = [];

	/**
	 * Roles whose secret the seam refuses, by reason.
	 *
	 * @var array<string, string>
	 */
	private array $refused = [];

	/**
	 * Whether Keepiq is enabled.
	 *
	 * @var boolean
	 */
	private bool $keepiq = true;

	/**
	 * Whether the broker flag is on.
	 *
	 * @var boolean
	 */
	private bool $flag = true;

	/**
	 * Every role the seam was asked for.
	 *
	 * @var list<string>
	 */
	private array $read = [];


	/**
	 * A stored registration.
	 *
	 * @param string               $uuid Its uuid.
	 * @param array<string, mixed> $data Its data.
	 *
	 * @return ObjectEntity
	 */
	private function object(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);
		return $entity;
	}//end object()


	/**
	 * A ready OIDC registration's data, with overrides.
	 *
	 * @param array<string, mixed> $overrides Changes.
	 *
	 * @return array<string, mixed>
	 */
	private static function oidc(array $overrides = []): array {
		return array_merge(
			[
				'organisation' => 'gemeente-x',
				'provider' => 'digid',
				'kind' => 'oidc-rp',
				'enabled' => true,
				'label' => 'DigiD via broker',
				'issuer' => 'https://broker.example/digid',
				'clientId' => 'integriq-x',
				'clientAuth' => 'private_key_jwt',
				'credentials' => ['signing' => 'cred-sign', 'salt' => 'cred-salt'],
			],
			$overrides
		);
	}//end oidc()


	/**
	 * The service over doubles of the store, the seam, the flag and the app manager.
	 *
	 * @return IdpRegistrationService
	 */
	private function service(): IdpRegistrationService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$found = [];
				foreach ($this->stored as $object) {
					$data = $object->getObject();
					foreach (['organisation', 'provider'] as $key) {
						if (($data[$key] ?? null) !== ($config['filters'][$key] ?? null)) {
							continue 2;
						}
					}

					$found[] = $object;
				}

				return $found;
			}
		);
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options = new ObjectSaveOptions()): ObjectEntity {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->saved[] = $object;
				return $this->object((string)($uuid ?? 'new-uuid'), $object);
			}
		);

		/** @var IdpSecretSeam&MockObject $seam */
		$seam = $this->createMock(IdpSecretSeam::class);
		$seam->method('read')->willReturnCallback(
			function (string $registration, string $organisation, string $role, string $reference): string {
				$this->read[] = $role;
				if (isset($this->refused[$role]) === true) {
					throw new IdpSecretRefusedException(reason: $this->refused[$role], detail: 'refused');
				}

				return 'secret-bytes';
			}
		);

		$config = $this->createMock(IdpBrokerConfigInterface::class);
		$config->method('isEnabled')->willReturnCallback(fn (): bool => $this->flag);

		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturnCallback(fn (string $app): bool => $app === 'keepiq' && $this->keepiq);

		return new IdpRegistrationService($objects, $seam, $config, $apps);
	}//end service()


	/**
	 * Readiness for one registration's data.
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return IdpReadiness
	 */
	private function readiness(array $data): IdpReadiness {
		return $this->service()->readiness(registration: new IdpRegistration(id: 'reg-1', data: $data));
	}//end readiness()


	/**
	 * Each of the six statuses, with reasons that name properties and roles only.
	 *
	 * @return void
	 */
	public function testEachStatusWithItsReasons(): void {
		$this->assertSame(['status' => 'ready', 'reasons' => []], $this->readiness(self::oidc())->toArray());

		$this->assertSame(
			['status' => 'disabled', 'reasons' => ['The registration is not enabled.']],
			$this->readiness(self::oidc(['enabled' => false]))->toArray()
		);

		$this->assertSame(
			['status' => 'incomplete', 'reasons' => ['Missing: clientId.']],
			$this->readiness(self::oidc(['clientId' => '  ']))->toArray()
		);

		$this->refused = ['signing' => IdpSecretSeam::REASON_SECRET_MISSING];
		$missing = $this->readiness(self::oidc());
		$this->assertSame(['status' => 'secret-missing', 'reasons' => ['The signing credential cannot be read.']], $missing->toArray());
		$this->assertStringNotContainsString('cred-sign', implode(' ', $missing->reasons));

		$this->refused = [];
		$this->flag = false;
		$this->assertSame('flag-off', $this->readiness(self::oidc())->status);

		$this->keepiq = false;
		$this->assertSame(
			['status' => 'keepiq-missing', 'reasons' => ['Keepiq is not installed or not enabled.']],
			$this->readiness(self::oidc())->toArray()
		);
	}//end testEachStatusWithItsReasons()


	/**
	 * A Yivi registration is ready at any trust the mapper knows, low included
	 * (board IqManageConnections: 'Vertrouwen laag', 'Klaar'); an unknown
	 * trust is incomplete and says so (design D5).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/idp-broker-yivi/spec.md#requirement-the-assurance-floor-applies-to-the-government-providers-a-yivi-login-carries-its-registrations-trust-req-yivi-004
	 */
	public function testAYiviRegistrationIsReadyAtItsOwnTrust(): void {
		$this->assertSame('ready', $this->readiness(self::oidc(['provider' => 'yivi']))->status);
		$this->assertSame('ready', $this->readiness(self::oidc(['provider' => 'yivi', 'yiviTrust' => 'low']))->status);
		$this->assertSame('ready', $this->readiness(self::oidc(['provider' => 'yivi', 'yiviTrust' => 'substantial']))->status);
		$this->assertSame(
			['status' => 'incomplete', 'reasons' => ['Unknown value: yiviTrust.']],
			$this->readiness(self::oidc(['provider' => 'yivi', 'yiviTrust' => 'medium']))->toArray()
		);
	}//end testAYiviRegistrationIsReadyAtItsOwnTrust()


	/**
	 * Disabled and incomplete are answered before any secret is read.
	 *
	 * @return void
	 */
	public function testNoSecretIsReadForADisabledOrIncompleteRegistration(): void {
		$this->readiness(self::oidc(['enabled' => false]));
		$this->readiness(self::oidc(['issuer' => '']));
		$this->keepiq = false;
		$this->readiness(self::oidc());

		$this->assertSame([], $this->read);
	}//end testNoSecretIsReadForADisabledOrIncompleteRegistration()


	/**
	 * A seam refusal for Keepiq reads as keepiq-missing.
	 *
	 * @return void
	 */
	public function testASeamKeepiqRefusalIsKeepiqMissing(): void {
		$this->refused = ['signing' => IdpSecretSeam::REASON_KEEPIQ_MISSING];

		$this->assertSame('keepiq-missing', $this->readiness(self::oidc())->status);
	}//end testASeamKeepiqRefusalIsKeepiqMissing()


	/**
	 * The properties and credential roles each kind needs.
	 *
	 * @return void
	 */
	public function testWhatEachKindNeeds(): void {
		$saml = new IdpRegistration(id: 'r', data: ['organisation' => 'o', 'provider' => 'digid', 'kind' => 'saml-sp']);
		$this->assertSame(['idpMetadataUrl'], $saml->missingProperties());
		$this->assertSame(['signing', 'salt'], $saml->requiredCredentialRoles());

		$encrypting = new IdpRegistration(id: 'r', data: ['kind' => 'saml-sp', 'pseudonymisation' => 'polymorphic', 'credentials' => ['decryption' => 'c']]);
		$this->assertSame(['signing', 'decryption', 'pseudonymKeys'], $encrypting->requiredCredentialRoles());

		$secretBasic = new IdpRegistration(id: 'r', data: ['kind' => 'oidc-rp', 'clientAuth' => 'client_secret_basic']);
		$this->assertSame(['clientSecret', 'salt'], $secretBasic->requiredCredentialRoles());

		$unknown = new IdpRegistration(id: 'r', data: ['organisation' => 'o', 'provider' => 'digid']);
		$this->assertSame(['kind'], $unknown->missingProperties());
		$this->assertSame('incomplete', $this->readiness(['enabled' => true, 'organisation' => 'o', 'provider' => 'digid', 'kind' => 'ldap'])->status);
	}//end testWhatEachKindNeeds()


	/**
	 * The typed accessors read strings only and fall back sensibly.
	 *
	 * @return void
	 */
	public function testTheAccessors(): void {
		$registration = new IdpRegistration(id: 'reg-9', data: ['label' => ' ', 'enabled' => 'yes', 'credentials' => 'nope', 'organisation' => ['x']]);

		$this->assertSame('reg-9', $registration->name());
		$this->assertFalse($registration->isEnabled());
		$this->assertSame('', $registration->credential(role: 'signing'));
		$this->assertSame('', $registration->organisation());
	}//end testTheAccessors()


	/**
	 * A second registration for the same organisation and provider is refused, naming the first.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/idp-broker-configuration/spec.md#scenario-a-duplicate-registration-is-refused
	 */
	public function testADuplicateRegistrationIsRefused(): void {
		$this->stored = [$this->object('reg-1', self::oidc())];

		try {
			$this->service()->save(data: self::oidc(['label' => 'Tweede']));
			$this->fail('A duplicate was saved.');
		} catch (IdpRegistrationConflictException $conflict) {
			$this->assertSame('reg-1', $conflict->existing);
			$this->assertSame('Organisation gemeente-x already has a digid registration: DigiD via broker. Edit that one instead.', $conflict->getMessage());
		}

		$this->assertSame([], $this->saved);
	}//end testADuplicateRegistrationIsRefused()


	/**
	 * Editing the existing one, or saving another provider or organisation, is allowed.
	 *
	 * @return void
	 */
	public function testEditingAndOtherPairsAreSaved(): void {
		$this->stored = [$this->object('reg-1', self::oidc())];
		$service = $this->service();

		$this->assertSame('reg-1', $service->save(data: self::oidc(['label' => 'Nieuw']), uuid: 'reg-1')->id);
		$this->assertSame('new-uuid', $service->save(data: self::oidc(['provider' => 'eherkenning']))->id);
		$this->assertSame('new-uuid', $service->save(data: self::oidc(['organisation' => 'gemeente-y']))->id);
		$this->assertCount(3, $this->saved);
	}//end testEditingAndOtherPairsAreSaved()


	/**
	 * Lookups re-check the organisation and provider, and an empty one finds nothing.
	 *
	 * @return void
	 */
	public function testFindRechecksTheFilter(): void {
		$this->stored = [$this->object('reg-1', self::oidc()), $this->object('reg-2', self::oidc(['organisation' => 'gemeente-y']))];
		$service = $this->service();

		$this->assertSame('reg-2', $service->find(organisation: 'gemeente-y', provider: 'digid')?->id);
		$this->assertNull($service->find(organisation: 'gemeente-z', provider: 'digid'));
		$this->assertSame([], $service->findAll(organisation: '', provider: 'digid'));
	}//end testFindRechecksTheFilter()


	/**
	 * The settings screen reads every registration, of every organisation, from the integriq register's schema,
	 * with RBAC on and multitenancy off; an object that is not an entity is skipped.
	 *
	 * @return void
	 */
	public function testAllReadsEveryRegistrationForTheScreen(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'idpRegistration'], 'limit' => 500], true, false)
			->willReturn([$this->object('reg-1', self::oidc()), 'not an object', $this->object('reg-2', self::oidc(['organisation' => 'gemeente-y']))]);
		$service = new IdpRegistrationService(
			objectService: $objects,
			secretSeam: $this->createMock(IdpSecretSeam::class),
			brokerConfig: $this->createMock(IdpBrokerConfigInterface::class),
			appManager: $this->createMock(IAppManager::class)
		);

		$all = $service->all();

		$this->assertSame(['reg-1', 'reg-2'], array_map(static fn (IdpRegistration $registration): string => $registration->id, $all));
		$this->assertSame('gemeente-y', $all[1]->organisation());
	}//end testAllReadsEveryRegistrationForTheScreen()


	/**
	 * The registry binds a live adapter only for a ready registration of a kind it can build.
	 *
	 * @return void
	 */
	public function testTheRegistryBindsLiveOnlyWhenReady(): void {
		$this->stored = [$this->object('reg-1', self::oidc())];
		$live = $this->createMock(GovernmentIdpAdapterInterface::class);
		$built = [];
		$registry = new IdpAdapterRegistry(
			boundAdapter: new LogGovernmentIdpAdapter(logger: new NullLogger()),
			logger: new NullLogger(),
			registrations: $this->service(),
			kindAdapters: [
				'oidc-rp' => function (IdpRegistration $registration) use ($live, &$built): GovernmentIdpAdapterInterface {
					$built[] = $registration->id;
					return $live;
				},
			]
		);

		$this->assertSame($live, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame(['reg-1'], $built);

		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $registry->forRegistration(organisation: 'gemeente-y', provider: 'digid'));

		$this->flag = false;
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));

		$this->flag = true;
		$this->stored = [$this->object('reg-1', self::oidc(['kind' => 'saml-sp', 'idpMetadataUrl' => 'https://idp.example/md']))];
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame(expected: ['reg-1'], actual: $built, message: 'the saml-sp kind has no builder given here, so none is called');
	}//end testTheRegistryBindsLiveOnlyWhenReady()


	/**
	 * An enabled registration that is not ready is never bound: an oidc-rp
	 * without a client id, and a complete one on an instance without Keepiq,
	 * both get the refusing Log adapter, and the readiness says why.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/idp-broker-configuration/spec.md#scenario-an-incomplete-registration-is-not-bound
	 * @spec openspec/specs/idp-broker-configuration/spec.md#scenario-without-keepiq-nobody-logs-in
	 */
	public function testANotReadyRegistrationIsNeverBoundLive(): void {
		$built = [];
		$registry = new IdpAdapterRegistry(
			boundAdapter: new LogGovernmentIdpAdapter(logger: new NullLogger()),
			logger: new NullLogger(),
			registrations: $this->service(),
			kindAdapters: [
				'oidc-rp' => function (IdpRegistration $registration) use (&$built): GovernmentIdpAdapterInterface {
					$built[] = $registration->id;
					return $this->createMock(GovernmentIdpAdapterInterface::class);
				},
			]
		);

		$this->stored = [$this->object('reg-1', self::oidc(['clientId' => '']))];
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame(['status' => 'incomplete', 'reasons' => ['Missing: clientId.']], $this->readiness(self::oidc(['clientId' => '']))->toArray());

		$this->stored = [$this->object('reg-1', self::oidc())];
		$this->keepiq = false;
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame('keepiq-missing', $this->readiness(self::oidc())->status);

		$this->assertSame([], $built, 'no live adapter is built for a registration that is not ready');
	}//end testANotReadyRegistrationIsNeverBoundLive()


	/**
	 * A ready `oidc-rp` registration gets the OIDC Relying Party adapter this app ships,
	 * built for that registration; a kind builder given to the registry still wins.
	 *
	 * @return void
	 */
	public function testAReadyOidcRegistrationGetsTheBuiltInOidcAdapter(): void {
		$this->stored = [$this->object('reg-1', self::oidc())];
		$built = [];
		$factory = $this->createMock(OidcRelyingPartyAdapterFactory::class);
		$adapter = $this->createMock(OidcRelyingPartyAdapter::class);
		$factory->expects($this->once())->method('build')->willReturnCallback(
			function (IdpRegistration $registration) use (&$built, $adapter): OidcRelyingPartyAdapter {
				$built[] = $registration->id;
				return $adapter;
			}
		);
		$registry = new IdpAdapterRegistry(
			boundAdapter: new LogGovernmentIdpAdapter(logger: new NullLogger()),
			logger: new NullLogger(),
			registrations: $this->service(),
			builtInAdapters: new IdpKindAdapterFactories(oidc: $factory)
		);

		$this->assertSame($adapter, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame(['reg-1'], $built);

		$this->stored = [$this->object('reg-1', self::oidc(['clientId' => '']))];
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
	}//end testAReadyOidcRegistrationGetsTheBuiltInOidcAdapter()

	/**
	 * A ready `saml-sp` registration gets the SAML Service Provider adapter this app ships.
	 *
	 * @return void
	 */
	public function testAReadySamlRegistrationGetsTheBuiltInSamlAdapter(): void {
		$this->stored = [$this->object(uuid: 'reg-1', data: self::oidc(overrides: ['kind' => 'saml-sp', 'idpMetadataUrl' => 'https://idp.example/md']))];
		$built = [];
		$factory = $this->createMock(originalClassName: SamlServiceProviderAdapterFactory::class);
		$adapter = $this->createMock(originalClassName: SamlServiceProviderAdapter::class);
		$factory->expects($this->once())->method('build')->willReturnCallback(
			function (IdpRegistration $registration) use (&$built, $adapter): SamlServiceProviderAdapter {
				$built[] = $registration->id;
				return $adapter;
			}
		);
		$registry = new IdpAdapterRegistry(
			boundAdapter: new LogGovernmentIdpAdapter(logger: new NullLogger()),
			logger: new NullLogger(),
			registrations: $this->service(),
			builtInAdapters: new IdpKindAdapterFactories(saml: $factory)
		);

		$this->assertSame(expected: $adapter, actual: $registry->forRegistration(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame(expected: ['reg-1'], actual: $built);
	}//end testAReadySamlRegistrationGetsTheBuiltInSamlAdapter()

	/**
	 * Without registrations the registry refuses, and an unknown provider throws.
	 *
	 * @return void
	 */
	public function testTheRegistryWithoutRegistrations(): void {
		$registry = new IdpAdapterRegistry(boundAdapter: new LogGovernmentIdpAdapter(logger: new NullLogger()), logger: new NullLogger());

		$adapter = $registry->forRegistration(organisation: 'gemeente-x', provider: 'eherkenning');
		$this->assertInstanceOf(LogGovernmentIdpAdapter::class, $adapter);
		$this->assertSame('eherkenning', $adapter->getProviderId());

		$this->expectException(IdpAssertionException::class);
		$registry->forRegistration(organisation: 'gemeente-x', provider: 'facebook');
	}//end testTheRegistryWithoutRegistrations()
	/**
	 * A string map drops values that are not scalars and is empty for a non-object;
	 * a credentials property that is not an object reads as no credential.
	 *
	 * @return void
	 */
	public function testAStringMapKeepsScalarsOnly(): void {
		$registration = new IdpRegistration(
			id: 'reg-3',
			data: [
				'assuranceMapping' => ['urn:a' => 'substantieel', 'urn:b' => ['hoog'], 7 => 3, 'urn:c' => null, 'urn:d' => true],
				'attributes' => 'urn:a=substantieel',
				'credentials' => ['signing' => ['cred-1'], 'salt' => ' cred-salt '],
			]
		);

		$this->assertSame(['urn:a' => 'substantieel', '7' => '3', 'urn:d' => '1'], $registration->stringMap(key: 'assuranceMapping'));
		$this->assertSame([], $registration->stringMap(key: 'attributes'));
		$this->assertSame([], $registration->stringMap(key: 'absent'));
		$this->assertSame('', $registration->credential(role: 'signing'));
		$this->assertSame('cred-salt', $registration->credential(role: 'salt'));
		$this->assertSame('', (new IdpRegistration(id: 'reg-4', data: ['credentials' => 'cred-1']))->credential(role: 'salt'));
	}//end testAStringMapKeepsScalarsOnly()


	/**
	 * A search hit that is not an OpenRegister object is skipped, the real one kept.
	 *
	 * @return void
	 */
	public function testAHitThatIsNotAnObjectIsSkipped(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('findAll')->willReturn([self::oidc(), 'reg-x', $this->object('reg-1', self::oidc())]);

		$service = new IdpRegistrationService(
			$objects,
			$this->createMock(IdpSecretSeam::class),
			$this->createMock(IdpBrokerConfigInterface::class),
			$this->createMock(IAppManager::class)
		);

		$found = $service->findAll(organisation: 'gemeente-x', provider: 'digid');
		$this->assertCount(1, $found);
		$this->assertSame('reg-1', $found[0]->id);
	}//end testAHitThatIsNotAnObjectIsSkipped()

	/**
	 * A hit of another organisation or provider is dropped even when the engine ignored the filter.
	 *
	 * @return void
	 */
	public function testAHitOfAnotherOrganisationOrProviderIsDropped(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('findAll')->willReturn(
			[
				$this->object('reg-other-org', self::oidc(['organisation' => 'gemeente-y'])),
				$this->object('reg-other-provider', self::oidc(['provider' => 'eherkenning'])),
				$this->object('reg-1', self::oidc()),
			]
		);

		$service = new IdpRegistrationService(
			$objects,
			$this->createMock(IdpSecretSeam::class),
			$this->createMock(IdpBrokerConfigInterface::class),
			$this->createMock(IAppManager::class)
		);

		$found = $service->findAll(organisation: 'gemeente-x', provider: 'digid');
		$this->assertCount(1, $found);
		$this->assertSame('reg-1', $found[0]->id);
	}//end testAHitOfAnotherOrganisationOrProviderIsDropped()

}//end class

<?php

/**
 * Tests for ConnectionHandoverService: a handed-over connection fills only empty
 * fields and keeps its secrets as verified broker references.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-21-brp-connection-monitor-from-pipelinq/specs/source-credential-custody/spec.md#requirement-a-connection-handed-over-by-another-app-keeps-its-secrets-in-keepiq
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Security;

use OCA\Integriq\Service\Security\ConnectionHandoverService;
use OCA\Integriq\Service\Security\InlineSecretMigrationExecutor;
use OCA\Integriq\Service\Security\NestedValuePath;
use OCA\Integriq\Tests\Helpers\MigrationSimulatingObjectService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Credential\CredentialMint;
use OCA\OpenRegister\Service\Credential\CredentialMintOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * A broker that mints numbered credentials and resolves them, optionally wrongly.
 */
class HandoverBrokerDouble {

	/**
	 * Minted secrets by credential id.
	 *
	 * @var array<string, string>
	 */
	public array $store = [];

	/**
	 * Every mint call: name, provider, owner, apps, scope, organisation.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $mints = [];

	/**
	 * Credential ids whose resolve answers a different value.
	 *
	 * @var list<string>
	 */
	public array $corrupt = [];

	/**
	 * Whether mint throws.
	 *
	 * @var bool
	 */
	public bool $mintThrows = false;

	/**
	 * Whether resolveInjectable throws.
	 *
	 * @var bool
	 */
	public bool $resolveThrows = false;

	/**
	 * Mint a credential.
	 *
	 * @param string      $name         The name.
	 * @param string      $provider     The provider.
	 * @param string      $owner        The owner.
	 * @param array       $allowedApps  The allowed apps.
	 * @param string|null $secret       The secret.
	 * @param string      $scope        The scope.
	 * @param string|null $organisation The organisation.
	 *
	 * @return ObjectEntity
	 */
	public function mint(
		string $name,
		string $provider,
		string $owner,
		array $allowedApps = [],
		?string $secret = null,
		string $scope = 'personal',
		?string $organisation = null,
	): ObjectEntity {
		if ($this->mintThrows === true) {
			throw new RuntimeException('mint refused');
		}

		$id = 'cred-' . (count($this->store) + 1);
		$this->store[$id] = (string)$secret;
		$this->mints[] = [
			'name' => $name,
			'provider' => $provider,
			'owner' => $owner,
			'apps' => $allowedApps,
			'scope' => $scope,
			'organisation' => $organisation,
		];
		$entity = new ObjectEntity();
		$entity->setUuid($id);

		return $entity;

	}//end mint()

	/**
	 * Resolve a credential.
	 *
	 * @param string      $credentialId         The credential id.
	 * @param string      $appId                The app id.
	 * @param string|null $actingUserId         The acting user.
	 * @param string|null $actingOrganisationId The acting organisation.
	 *
	 * @return string|null
	 */
	public function resolveInjectable(
		string $credentialId,
		string $appId,
		?string $actingUserId = null,
		?string $actingOrganisationId = null,
	): ?string {
		if ($this->resolveThrows === true) {
			throw new RuntimeException('resolve refused');
		}

		if (in_array($credentialId, $this->corrupt, true) === true) {
			return 'something else';
		}

		return ($this->store[$credentialId] ?? null);

	}//end resolveInjectable()
}//end class

/**
 * A credential broker as OpenRegister main ships it: mintCredential with value objects, no mint().
 */
class HandoverValueMintBrokerDouble {

	/**
	 * Secrets by credential id.
	 *
	 * @var array<string, string>
	 */
	public array $store = [];

	/**
	 * Every mint, without its secret.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $mints = [];

	/**
	 * Mint a credential.
	 *
	 * @param CredentialMint        $mint    The credential.
	 * @param CredentialMintOptions $options The options and secret.
	 *
	 * @return ObjectEntity
	 */
	public function mintCredential(CredentialMint $mint, CredentialMintOptions $options): ObjectEntity {
		$id = 'vcred-' . (count($this->store) + 1);
		$this->store[$id] = (string)$options->secret();
		$this->mints[] = [
			'name' => $mint->name,
			'provider' => $mint->provider,
			'owner' => $mint->owner,
			'apps' => $options->allowedApps,
			'scope' => $options->scope,
			'organisation' => $options->organisation,
		];
		$entity = new ObjectEntity();
		$entity->setUuid($id);

		return $entity;

	}//end mintCredential()

	/**
	 * Resolve a credential.
	 *
	 * @param string      $credentialId         The credential id.
	 * @param string      $appId                The app id.
	 * @param string|null $actingUserId         The acting user.
	 * @param string|null $actingOrganisationId The acting organisation.
	 *
	 * @return string|null
	 */
	public function resolveInjectable(
		string $credentialId,
		string $appId,
		?string $actingUserId = null,
		?string $actingOrganisationId = null,
	): ?string {
		return ($this->store[$credentialId] ?? null);

	}//end resolveInjectable()
}//end class

/**
 * A logger that keeps every message and context.
 */
class HandoverRecordingLogger extends AbstractLogger {

	/**
	 * Every log call, serialised.
	 *
	 * @var list<string>
	 */
	public array $lines = [];

	/**
	 * Record a log call.
	 *
	 * @param mixed              $level   The level.
	 * @param string|\Stringable $message The message.
	 * @param array              $context The context.
	 *
	 * @return void
	 */
	public function log($level, string|\Stringable $message, array $context = []): void {
		$this->lines[] = $message . ' ' . json_encode($context);

	}//end log()
}//end class

/**
 * Tests for the handover of a connection onto an existing source.
 */
#[CoversClass(ConnectionHandoverService::class)]
#[UsesClass(NestedValuePath::class)]
class ConnectionHandoverServiceTest extends TestCase {

	/**
	 * The handed-over settings of the spec scenario.
	 *
	 * @var array<string, string>
	 */
	private const SETTINGS = [
		'baseUrl' => 'https://brp.example.nl/haalcentraal/api/brp',
		'clientId' => 'client-42',
		'clientSecret' => 's3cr3t-value',
		'certificate' => "-----BEGIN CERTIFICATE-----\nAAA\n-----END CERTIFICATE-----",
		'privateKey' => "-----BEGIN PRIVATE KEY-----\nBBB\n-----END PRIVATE KEY-----",
	];

	/**
	 * Object service double.
	 *
	 * @var MigrationSimulatingObjectService
	 */
	private MigrationSimulatingObjectService $objects;

	/**
	 * Broker double.
	 *
	 * @var HandoverBrokerDouble
	 */
	private HandoverBrokerDouble $broker;

	/**
	 * Logger double.
	 *
	 * @var HandoverRecordingLogger
	 */
	private HandoverRecordingLogger $logger;

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = new MigrationSimulatingObjectService();
		$this->broker = new HandoverBrokerDouble();
		$this->logger = new HandoverRecordingLogger();

	}//end setUp()

	/**
	 * The service with the broker in its container (or a container without it).
	 *
	 * @param bool        $withBroker Whether the container has the broker.
	 * @param object|null $broker     The broker to hand out instead of the default double.
	 *
	 * @return ConnectionHandoverService
	 */
	private function service(bool $withBroker = true, ?object $broker = null): ConnectionHandoverService {
		$container = $this->createMock(ContainerInterface::class);
		if ($withBroker === true) {
			$container->method('get')->with(InlineSecretMigrationExecutor::BROKER_CLASS)->willReturn($broker ?? $this->broker);
		} else {
			$container->method('get')->willThrowException(new RuntimeException('no broker'));
		}

		return new ConnectionHandoverService(objectService: $this->objects, container: $container, logger: $this->logger);

	}//end service()

	/**
	 * Seed the empty BRP source, as the register ships it.
	 *
	 * @param string|null $organisation The source's organisation.
	 *
	 * @return void
	 */
	private function seedEmptySource(?string $organisation = 'org-1'): void {
		$this->objects->seed(
			uuid: 'src-brp',
			object: [
				'name' => 'BRP HaalCentraal Personen',
				'slug' => 'brp-haalcentraal',
				'location' => '',
				'configuration' => [
					'authentication' => ['tokenUrl' => 'https://oauth.example.nl/token', 'client_id' => '', 'client_secret' => ''],
					'cert' => '',
					'ssl_key' => '',
				],
			],
			owner: 'admin',
			organisation: $organisation
		);

	}//end seedEmptySource()

	/**
	 * The stored source data.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		return $this->objects->stored['src-brp']['object'];

	}//end stored()

	/**
	 * Every part handed to an empty source is taken; the secrets become verified references.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#scenario-pipelinqs-brp-settings-arrive-in-an-empty-source
	 */
	public function testAnEmptySourceTakesEveryPartAndHoldsFourReferences(): void {
		$this->seedEmptySource();
		$settings = self::SETTINGS + ['caBundle' => "-----BEGIN CERTIFICATE-----\nCCC\n-----END CERTIFICATE-----"];

		$answer = $this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: $settings);

		self::assertSame(
			[
				'baseUrl' => 'taken',
				'clientId' => 'taken',
				'clientSecret' => 'taken',
				'certificate' => 'taken',
				'privateKey' => 'taken',
				'caBundle' => 'taken',
			],
			$answer
		);
		$data = $this->stored();
		self::assertSame('https://brp.example.nl/haalcentraal/api/brp', $data['location']);
		self::assertSame('client-42', $data['configuration']['authentication']['client_id']);
		self::assertSame('https://oauth.example.nl/token', $data['configuration']['authentication']['tokenUrl']);

		$refs = [
			$data['configuration']['authentication']['client_secret'],
			$data['configuration']['cert'],
			$data['configuration']['ssl_key'],
			$data['configuration']['authentication']['mtls']['caBundle'],
		];
		foreach ($refs as $ref) {
			self::assertSame(['credentialRef'], array_keys($ref));
		}

		// Each reference resolves to exactly the secret handed over for that part.
		self::assertSame(self::SETTINGS['clientSecret'], $this->broker->store[$refs[0]['credentialRef']['credentialId']]);
		self::assertSame(self::SETTINGS['certificate'], $this->broker->store[$refs[1]['credentialRef']['credentialId']]);
		self::assertSame(self::SETTINGS['privateKey'], $this->broker->store[$refs[2]['credentialRef']['credentialId']]);
		self::assertSame($settings['caBundle'], $this->broker->store[$refs[3]['credentialRef']['credentialId']]);

		self::assertCount(1, $this->objects->saves);
		self::assertFalse($this->objects->saves[0]['_rbac']);

	}//end testAnEmptySourceTakesEveryPartAndHoldsFourReferences()

	/**
	 * Secrets are minted at organisation scope, for the broker's app id, with the source's owner.
	 *
	 * @return void
	 */
	public function testSecretsAreMintedForTheSourcesOrganisation(): void {
		$this->seedEmptySource();

		$this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientSecret' => 'abc']);

		self::assertCount(1, $this->broker->mints);
		$mint = $this->broker->mints[0];
		self::assertSame('organisation', $mint['scope']);
		self::assertSame('org-1', $mint['organisation']);
		self::assertSame('admin', $mint['owner']);
		self::assertSame([InlineSecretMigrationExecutor::APP_ID], $mint['apps']);
		self::assertSame('generic-oauth2', $mint['provider']);
		self::assertSame('BRP HaalCentraal Personen — clientSecret', $mint['name']);

	}//end testSecretsAreMintedForTheSourcesOrganisation()

	/**
	 * A base URL already set is kept and the answer reports the conflict.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#scenario-a-value-already-set-is-kept
	 */
	public function testAValueAlreadySetIsKeptAndReportedAsAConflict(): void {
		$this->seedEmptySource();
		$this->objects->stored['src-brp']['object']['location'] = 'https://own.example.nl/brp';

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['baseUrl' => 'https://other.example.nl/brp', 'clientId' => 'client-42']
		);

		self::assertSame(['baseUrl' => 'conflict', 'clientId' => 'taken'], $answer);
		self::assertSame('https://own.example.nl/brp', $this->stored()['location']);
		self::assertSame('client-42', $this->stored()['configuration']['authentication']['client_id']);

	}//end testAValueAlreadySetIsKeptAndReportedAsAConflict()

	/**
	 * The same value already set is reported as already set, and nothing is saved.
	 *
	 * @return void
	 */
	public function testTheSameValueAlreadySetIsAlreadySetAndSavesNothing(): void {
		$this->seedEmptySource();
		$this->objects->stored['src-brp']['object']['location'] = 'https://brp.example.nl/haalcentraal/api/brp';

		$answer = $this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['baseUrl' => self::SETTINGS['baseUrl']]);

		self::assertSame(['baseUrl' => 'already-set'], $answer);
		self::assertSame([], $this->objects->saves);

	}//end testTheSameValueAlreadySetIsAlreadySetAndSavesNothing()

	/**
	 * A secret the source already holds is never replaced and never minted.
	 *
	 * @return void
	 */
	public function testASecretAlreadyHeldIsNeverReplaced(): void {
		$this->seedEmptySource();
		$own = ['credentialRef' => ['credentialId' => 'admin-cred']];
		$this->objects->stored['src-brp']['object']['configuration']['authentication']['client_secret'] = $own;

		$answer = $this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientSecret' => 'new-secret']);

		self::assertSame(['clientSecret' => 'already-set'], $answer);
		self::assertSame([], $this->broker->mints);
		self::assertSame($own, $this->stored()['configuration']['authentication']['client_secret']);

	}//end testASecretAlreadyHeldIsNeverReplaced()

	/**
	 * A reference that does not resolve to the same bytes is not written; the other parts still are.
	 *
	 * @return void
	 */
	public function testAVerifyMismatchFailsOnlyThatPart(): void {
		$this->seedEmptySource();
		$this->broker->corrupt = ['cred-1'];

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['clientSecret' => 'abc', 'certificate' => 'pem']
		);

		self::assertSame(['clientSecret' => 'failed', 'certificate' => 'taken'], $answer);
		self::assertSame('', $this->stored()['configuration']['authentication']['client_secret']);
		self::assertSame(['credentialRef' => ['credentialId' => 'cred-2']], $this->stored()['configuration']['cert']);
		self::assertSame(
			expected: [['uuid' => 'cred-1', 'register' => 'credential-broker', 'schema' => 'brokeredcredential']],
			actual: $this->objects->deletions,
			message: 'The credential that did not verify is removed again; the verified one stays.'
		);

	}//end testAVerifyMismatchFailsOnlyThatPart()

	/**
	 * A credential that cannot be resolved back after its mint is removed and the part fails.
	 *
	 * @return void
	 */
	public function testAVerifyThatThrowsRemovesTheMintedCredential(): void {
		$this->seedEmptySource();
		$this->broker->resolveThrows = true;

		$answer = $this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientSecret' => 'abc']);

		self::assertSame(expected: ['clientSecret' => 'failed'], actual: $answer);
		self::assertCount(expectedCount: 1, haystack: $this->broker->mints);
		self::assertSame(
			expected: [['uuid' => 'cred-1', 'register' => 'credential-broker', 'schema' => 'brokeredcredential']],
			actual: $this->objects->deletions
		);
		self::assertSame(expected: [], actual: $this->objects->saves);

	}//end testAVerifyThatThrowsRemovesTheMintedCredential()

	/**
	 * A mint the broker refuses fails the part.
	 *
	 * @return void
	 */
	public function testARefusedMintFailsThePart(): void {
		$this->seedEmptySource();
		$this->broker->mintThrows = true;

		$answer = $this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['privateKey' => 'pem']);

		self::assertSame(['privateKey' => 'failed'], $answer);
		self::assertSame([], $this->objects->saves);
		self::assertSame(expected: [], actual: $this->objects->deletions, message: 'Nothing was minted, so nothing is removed.');

	}//end testARefusedMintFailsThePart()

	/**
	 * A source without an organisation takes plain parts but never mints a personal secret.
	 *
	 * @return void
	 */
	public function testASourceWithoutOrganisationNeverMints(): void {
		$this->seedEmptySource(organisation: null);

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['clientId' => 'client-42', 'clientSecret' => 'abc']
		);

		self::assertSame(['clientId' => 'taken', 'clientSecret' => 'failed'], $answer);
		self::assertSame([], $this->broker->mints);

	}//end testASourceWithoutOrganisationNeverMints()

	/**
	 * Without a broker, secret parts fail and plain parts are still taken.
	 *
	 * @return void
	 */
	public function testWithoutABrokerSecretsFail(): void {
		$this->seedEmptySource();

		$answer = $this->service(withBroker: false)->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['baseUrl' => 'https://brp.example.nl', 'clientSecret' => 'abc']
		);

		self::assertSame(['baseUrl' => 'taken', 'clientSecret' => 'failed'], $answer);
		self::assertSame('https://brp.example.nl', $this->stored()['location']);

	}//end testWithoutABrokerSecretsFail()

	/**
	 * A failed save fails every part that would have been taken.
	 *
	 * @return void
	 */
	public function testAFailedSaveFailsEveryPendingPart(): void {
		$this->seedEmptySource();
		$this->objects->stored['src-brp']['object']['location'] = 'https://own.example.nl';
		$this->objects->failSaveForUuid = 'src-brp';

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['baseUrl' => 'https://other.example.nl', 'clientId' => 'c', 'clientSecret' => 'abc']
		);

		self::assertSame(['baseUrl' => 'conflict', 'clientId' => 'failed', 'clientSecret' => 'failed'], $answer);
		self::assertCount(1, $this->broker->mints);
		self::assertSame(
			[['uuid' => 'cred-1', 'register' => 'credential-broker', 'schema' => 'brokeredcredential']],
			$this->objects->deletions,
			'The credential minted for the failed save is removed again.'
		);

	}//end testAFailedSaveFailsEveryPendingPart()

	/**
	 * A save that succeeds removes no credential.
	 *
	 * @return void
	 */
	public function testASuccessfulSaveRemovesNoCredential(): void {
		$this->seedEmptySource();

		$answer = $this->service()->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientSecret' => 'abc']);

		self::assertSame(['clientSecret' => 'taken'], $answer);
		self::assertSame([], $this->objects->deletions);

	}//end testASuccessfulSaveRemovesNoCredential()

	/**
	 * When the source cannot be read raw nothing is taken, minted or saved:
	 * the rendered source hides the secrets it holds.
	 *
	 * @return void
	 */
	public function testWithoutARawReadNothingIsTaken(): void {
		$this->seedEmptySource();
		$this->objects->stored['src-brp']['object']['configuration']['authentication']['client_secret'] = ['credentialRef' => ['credentialId' => 'held']];
		$this->objects->failRawRead = true;

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['clientId' => 'c', 'clientSecret' => 'abc']
		);

		self::assertSame(['clientId' => 'failed', 'clientSecret' => 'failed'], $answer);
		self::assertSame([], $this->broker->mints);
		self::assertSame([], $this->objects->saves);
		self::assertSame(['credentialRef' => ['credentialId' => 'held']], $this->stored()['configuration']['authentication']['client_secret']);

	}//end testWithoutARawReadNothingIsTaken()

	/**
	 * A broker with OpenRegister main's mintCredential mints through value objects.
	 *
	 * @return void
	 */
	public function testABrokerWithTheValueMintIsUsed(): void {
		$this->seedEmptySource();
		$broker = new HandoverValueMintBrokerDouble();

		$answer = $this->service(broker: $broker)->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientSecret' => 'abc']);

		self::assertSame(['clientSecret' => 'taken'], $answer);
		self::assertSame(
			[['name' => 'BRP HaalCentraal Personen — clientSecret', 'provider' => $broker->mints[0]['provider'], 'owner' => 'admin', 'apps' => [InlineSecretMigrationExecutor::APP_ID], 'scope' => InlineSecretMigrationExecutor::SCOPE_ORGANISATION, 'organisation' => 'org-1']],
			$broker->mints
		);
		self::assertSame(['credentialRef' => ['credentialId' => 'vcred-1']], $this->stored()['configuration']['authentication']['client_secret']);

	}//end testABrokerWithTheValueMintIsUsed()

	/**
	 * An unknown source fails every given part; empty and unknown parts are not answered.
	 *
	 * @return void
	 */
	public function testAnUnknownSourceFailsEveryGivenPart(): void {
		$this->seedEmptySource();

		$answer = $this->service()->takeOver(
			sourceSlug: 'no-such-source',
			settings: ['baseUrl' => 'https://x.example.nl', 'clientId' => '', 'shoeSize' => '42']
		);

		self::assertSame(['baseUrl' => 'failed'], $answer);
		self::assertSame([], $this->objects->saves);

	}//end testAnUnknownSourceFailsEveryGivenPart()

	/**
	 * No secret appears in any log line, whatever fails.
	 *
	 * @return void
	 */
	public function testNoSecretIsEverLogged(): void {
		$this->seedEmptySource();
		$this->broker->corrupt = ['cred-1'];
		$this->objects->failSaveForUuid = 'src-brp';

		$this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['clientSecret' => 'very-secret-1', 'certificate' => 'very-secret-2']
		);

		self::assertNotSame([], $this->logger->lines);
		foreach ($this->logger->lines as $line) {
			self::assertStringNotContainsString('very-secret', $line);
		}

	}//end testNoSecretIsEverLogged()

	/**
	 * The service over the given object service, with the default broker.
	 *
	 * @param MigrationSimulatingObjectService $objects The object service double.
	 *
	 * @return ConnectionHandoverService
	 */
	private function serviceOver(MigrationSimulatingObjectService $objects): ConnectionHandoverService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->broker);

		return new ConnectionHandoverService(objectService: $objects, container: $container, logger: $this->logger);

	}//end serviceOver()

	/**
	 * Settings with no usable part are not answered and nothing is looked up.
	 *
	 * @return void
	 */
	public function testSettingsWithoutAUsablePartAnswerNothing(): void {
		$this->seedEmptySource();

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['baseUrl' => '   ', 'clientSecret' => 42, 'shoeSize' => '42']
		);

		self::assertSame([], $answer);
		self::assertSame([], $this->objects->reads, 'No source may be read for an empty handover.');
		self::assertSame([], $this->objects->saves);

	}//end testSettingsWithoutAUsablePartAnswerNothing()

	/**
	 * An empty slug finds no source, not even one that carries no slug: every
	 * given part fails without a lookup.
	 *
	 * @return void
	 */
	public function testAnEmptySlugFailsEveryGivenPart(): void {
		$this->seedEmptySource();
		$this->objects->seed(
			uuid: 'src-noslug',
			object: ['name' => 'No slug', 'configuration' => ['authentication' => ['client_id' => '']]],
			owner: 'admin',
			organisation: 'org-1'
		);

		$answer = $this->service()->takeOver(sourceSlug: '', settings: ['clientId' => 'c', 'clientSecret' => 'abc']);

		self::assertSame(['clientId' => 'failed', 'clientSecret' => 'failed'], $answer);
		self::assertSame([], $this->objects->reads);
		self::assertSame([], $this->broker->mints);
		self::assertSame([], $this->objects->saves, 'A source without a slug must never be filled.');

	}//end testAnEmptySlugFailsEveryGivenPart()

	/**
	 * A failing source lookup fails every given part and is logged secret-free.
	 *
	 * @return void
	 */
	public function testAFailingLookupFailsEveryGivenPart(): void {
		$objects = new class extends MigrationSimulatingObjectService {

			/**
			 * Always fail the listing.
			 *
			 * @param array $config        Unused.
			 * @param bool  $_rbac         Unused.
			 * @param bool  $_multitenancy Unused.
			 *
			 * @return array
			 */
			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				throw new RuntimeException('listing down');
			}
		};

		$answer = $this->serviceOver($objects)->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientSecret' => 'abc']);

		self::assertSame(['clientSecret' => 'failed'], $answer);
		self::assertSame([], $this->broker->mints);
		self::assertSame([], $objects->saves);
		self::assertNotSame([], $this->logger->lines, 'The failed lookup must be logged.');
		foreach ($this->logger->lines as $line) {
			self::assertStringNotContainsString('abc', $line);
		}

	}//end testAFailingLookupFailsEveryGivenPart()

	/**
	 * A listed source whose raw read finds nothing is treated as not found.
	 *
	 * @return void
	 */
	public function testAListedSourceThatIsGoneOnTheRawReadFails(): void {
		$objects = new class extends MigrationSimulatingObjectService {

			/**
			 * List one source that is not stored.
			 *
			 * @param array $config        Unused.
			 * @param bool  $_rbac         Unused.
			 * @param bool  $_multitenancy Unused.
			 *
			 * @return array
			 */
			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				$entity = new ObjectEntity();
				$entity->setUuid('ghost');
				$entity->setObject(['slug' => 'brp-haalcentraal']);
				return ['results' => [$entity]];
			}
		};

		$answer = $this->serviceOver($objects)->takeOver(sourceSlug: 'brp-haalcentraal', settings: ['clientId' => 'c']);

		self::assertSame(['clientId' => 'failed'], $answer);
		self::assertSame('ghost', $objects->reads[0]['uuid']);
		self::assertFalse($objects->reads[0]['_render'], 'The listed source must be re-read raw.');
		self::assertSame([], $objects->saves);

	}//end testAListedSourceThatIsGoneOnTheRawReadFails()

	/**
	 * A failed save revokes only the minted secret; a taken plain part has nothing to revoke.
	 *
	 * @return void
	 */
	public function testAFailedSaveRevokesOnlyMintedSecrets(): void {
		$this->seedEmptySource();
		$this->objects->failSaveForUuid = 'src-brp';

		$answer = $this->service()->takeOver(
			sourceSlug: 'brp-haalcentraal',
			settings: ['clientId' => 'c', 'clientSecret' => 'abc']
		);

		self::assertSame(['clientId' => 'failed', 'clientSecret' => 'failed'], $answer);
		self::assertSame(
			[['uuid' => 'cred-1', 'register' => 'credential-broker', 'schema' => 'brokeredcredential']],
			$this->objects->deletions
		);
		self::assertSame('', $this->stored()['configuration']['authentication']['client_id']);

	}//end testAFailedSaveRevokesOnlyMintedSecrets()
}//end class

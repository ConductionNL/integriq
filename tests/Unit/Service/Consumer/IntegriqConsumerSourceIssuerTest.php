<?php

/**
 * Unit tests for IntegriqConsumerSource::findByIssuer: a token from
 * Integriq's own issuer resolves its client-credentials consumer by subject,
 * a stored consumer without an authorization type resolves with none, and a
 * key-set consumer refuses when no token was presented to choose its key.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-access-oauth-and-token-validation/specs/authorization-jwt/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use OCA\Integriq\Exception\AuthenticationException;
use OCA\Integriq\Service\Consumer\ClientCredentialsConsumerLookup;
use OCA\Integriq\Service\Consumer\ConsumerKeySourceResolver;
use OCA\Integriq\Service\Consumer\IntegriqConsumerSource;
use OCA\Integriq\Service\Consumer\IntegriqResolvedConsumer;
use OCA\Integriq\Service\OAuth\IssuerKeyService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Finding a consumer by token issuer.
 */
#[CoversClass(IntegriqConsumerSource::class)]
#[UsesClass(ClientCredentialsConsumerLookup::class)]
#[UsesClass(IntegriqResolvedConsumer::class)]
#[UsesClass(ConsumerKeySourceResolver::class)]
#[UsesClass(AuthenticationException::class)]
final class IntegriqConsumerSourceIssuerTest extends TestCase {

	private const OWN_ISSUER = 'https://nc.example.nl/apps/integriq';

	private const OWN_PEM = "-----BEGIN PUBLIC KEY-----\nown\n-----END PUBLIC KEY-----\n";

	/**
	 * The consumers findAll answers.
	 *
	 * @var array<int, ObjectEntity>
	 */
	private array $listed = [];

	/**
	 * The ids find was asked for, with whether it rendered.
	 *
	 * @var array<int, array{0: mixed, 1: bool}>
	 */
	private array $finds = [];

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->listed = [];
		$this->finds = [];
	}//end setUp()

	/**
	 * A consumer entity.
	 *
	 * @param string               $uuid Its uuid ('' for none).
	 * @param array<string, mixed> $data Its data.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end entity()

	/**
	 * An object service: findAll filters the listed consumers by name, find answers `$byId` or throws.
	 *
	 * @param array<string, ObjectEntity> $byId What find answers, by id.
	 *
	 * @return ObjectService
	 */
	private function objects(array $byId = []): ObjectService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$wanted = ($config['filters']['name'] ?? null);
				return ['results' => array_values(array_filter($this->listed, static fn (ObjectEntity $c): bool => $wanted === null || ($c->getObject()['name'] ?? null) === $wanted))];
			}
		);
		$objects->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null) use ($byId): ObjectEntity {
				$this->finds[] = [$id, ($options?->render ?? true)];
				if (isset($byId[$id]) === false) {
					throw new RuntimeException('no such object');
				}

				return $byId[$id];
			}
		);

		return $objects;
	}//end objects()

	/**
	 * Integriq's own issuer, with a public key or none.
	 *
	 * @param string $pem The public key PEM.
	 *
	 * @return IssuerKeyService
	 */
	private function ownIssuer(string $pem = self::OWN_PEM): IssuerKeyService {
		$issuer = $this->createMock(IssuerKeyService::class);
		$issuer->method('issuerUrl')->willReturn(self::OWN_ISSUER);
		$issuer->method('publicPem')->willReturn($pem);

		return $issuer;
	}//end ownIssuer()

	/**
	 * A token from the own issuer resolves the client-credentials consumer its subject names, verified on the own key.
	 *
	 * @return void
	 */
	public function testAnOwnTokenResolvesItsClientCredentialsConsumer(): void {
		$record = self::entity(uuid: 'cc-1', data: ['name' => 'Zaaksysteem', 'authorizationType' => 'client_credentials', 'userId' => 'svc']);
		$source = new IntegriqConsumerSource(objectService: $this->objects(byId: ['cc-1' => $record]), ownIssuer: $this->ownIssuer());
		$source->presentToken(header: ['alg' => 'RS256'], payload: ['sub' => 'cc-1']);

		$resolved = $source->findByIssuer(issuer: self::OWN_ISSUER . '/');

		$this->assertNotNull($resolved);
		$this->assertSame('cc-1', $resolved->uuid);
		$this->assertSame('Zaaksysteem', $resolved->name);
		$this->assertSame('svc', $resolved->userId);
		$this->assertSame('client_credentials', $resolved->authorizationType);
		$this->assertSame(['algorithm' => IssuerKeyService::ALGORITHM, 'publicKey' => self::OWN_PEM], $resolved->configuration);
		$this->assertSame($record, $resolved->record);
		$this->assertSame([['cc-1', true]], $this->finds);
	}//end testAnOwnTokenResolvesItsClientCredentialsConsumer()

	/**
	 * An own token whose subject is no client-credentials consumer falls through to the name lookup.
	 *
	 * @return void
	 */
	public function testAnOwnTokenWithAnUnknownSubjectFallsThroughToTheName(): void {
		$this->listed = [self::entity(uuid: 'n-1', data: ['name' => self::OWN_ISSUER, 'authorizationType' => 'jwt'])];
		$apiKeyConsumer = self::entity(uuid: 'k-1', data: ['name' => 'k', 'authorizationType' => 'apiKey']);
		$source = new IntegriqConsumerSource(objectService: $this->objects(byId: ['k-1' => $apiKeyConsumer, 'n-1' => $this->listed[0]]), ownIssuer: $this->ownIssuer());

		$source->presentToken(header: [], payload: ['sub' => 'missing']);
		$this->assertSame('n-1', $source->findByIssuer(issuer: self::OWN_ISSUER)?->uuid);

		$source->presentToken(header: [], payload: ['sub' => 'k-1']);
		$this->assertSame('jwt', $source->findByIssuer(issuer: self::OWN_ISSUER)?->authorizationType);
		$this->assertSame([['missing', true], ['n-1', false], ['k-1', true], ['n-1', false]], $this->finds);
	}//end testAnOwnTokenWithAnUnknownSubjectFallsThroughToTheName()

	/**
	 * Another issuer, or an own issuer without a key, never looks up the subject.
	 *
	 * @return void
	 */
	public function testTheOwnIssuerNeedsTheUrlAndAKey(): void {
		$record = self::entity(uuid: 'cc-1', data: ['name' => 'Zaaksysteem', 'authorizationType' => 'client_credentials']);

		$withoutKey = new IntegriqConsumerSource(objectService: $this->objects(byId: ['cc-1' => $record]), ownIssuer: $this->ownIssuer(pem: ''));
		$withoutKey->presentToken(header: [], payload: ['sub' => 'cc-1']);
		$this->assertNull($withoutKey->findByIssuer(issuer: self::OWN_ISSUER));

		$other = new IntegriqConsumerSource(objectService: $this->objects(byId: ['cc-1' => $record]), ownIssuer: $this->ownIssuer());
		$other->presentToken(header: [], payload: ['sub' => 'cc-1']);
		$this->assertNull($other->findByIssuer(issuer: 'https://elsewhere.example'));

		$this->assertSame([], $this->finds);
	}//end testTheOwnIssuerNeedsTheUrlAndAKey()

	/**
	 * Without key sources, the first consumer by name resolves; one without an authorization type resolves with none, its uuid from its data.
	 *
	 * @return void
	 */
	public function testWithoutKeySourcesTheFirstNamedConsumerResolves(): void {
		$this->listed = [self::entity(uuid: '', data: ['name' => 'iss', 'uuid' => 'from-data', 'authorizationConfiguration' => 'not an array', 'userId' => 7])];
		$source = new IntegriqConsumerSource(objectService: $this->objects());

		$resolved = $source->findByIssuer(issuer: 'iss');

		$this->assertNotNull($resolved);
		$this->assertSame('from-data', $resolved->uuid);
		$this->assertNull($resolved->authorizationType);
		$this->assertNull($resolved->userId);
		$this->assertSame([], $resolved->configuration);
		$this->assertNull($source->findByIssuer(issuer: 'unknown'));
	}//end testWithoutKeySourcesTheFirstNamedConsumerResolves()

	/**
	 * A key-set consumer found by its configured issuer refuses when no token header was presented.
	 *
	 * @return void
	 */
	public function testAKeySetConsumerNeedsAPresentedToken(): void {
		$this->listed = [self::entity(uuid: 'j-1', data: ['name' => 'Keycloak', 'authorizationType' => 'jwt', 'authorizationConfiguration' => ['keySource' => 'jwks', 'issuer' => 'https://kc.example/realm']])];
		$keySources = $this->createMock(ConsumerKeySourceResolver::class);
		$keySources->expects($this->never())->method('configurationFor');
		$source = new IntegriqConsumerSource(objectService: $this->objects(byId: ['j-1' => $this->listed[0]]), keySources: $keySources);

		try {
			$source->findByIssuer(issuer: 'https://kc.example/realm/');
			$this->fail('A key-set consumer resolved without a token.');
		} catch (AuthenticationException $exception) {
			$this->assertSame('The token could not be validated', $exception->getMessage());
			$this->assertSame('The consumer\'s key comes from a key set, and no token was presented to choose it', $exception->getDetails()['reason']);
		}
	}//end testAKeySetConsumerNeedsAPresentedToken()
}//end class

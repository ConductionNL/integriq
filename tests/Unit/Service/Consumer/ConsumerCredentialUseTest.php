<?php

/**
 * Unit tests for ConsumerCredentialUse: an API key or client certificate
 * matched against a consumer's listed credentials, and the throttled,
 * best-effort `lastUsedAt` write on the raw object.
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
 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/consumer-management/spec.md#requirement-a-consumer-holds-several-credentials-and-no-plaintext-key-req-cred-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use DateTimeImmutable;
use OCA\Integriq\Service\Auth\ClientCertificate;
use OCA\Integriq\Service\Auth\PemCertificateParser;
use OCA\Integriq\Service\Consumer\CertificatePinMatcher;
use OCA\Integriq\Service\Consumer\ConsumerCredentials;
use OCA\Integriq\Service\Consumer\ConsumerCredentialUse;
use OCA\Integriq\Service\Helper\QuietCall;
use OCA\Integriq\Tests\Unit\Service\Auth\ClientCertificateFixtures;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Using a listed credential.
 */
#[CoversClass(ConsumerCredentialUse::class)]
#[UsesClass(ConsumerCredentials::class)]
#[UsesClass(CertificatePinMatcher::class)]
#[UsesClass(ClientCertificate::class)]
#[UsesClass(PemCertificateParser::class)]
#[UsesClass(QuietCall::class)]
final class ConsumerCredentialUseTest extends TestCase {

	/**
	 * A use long enough ago to be written again.
	 */
	private const LONG_AGO = '2026-01-01T00:00:00+00:00';

	/**
	 * The credential rules, over a fixed pepper.
	 *
	 * @var ConsumerCredentials
	 */
	private ConsumerCredentials $credentials;

	/**
	 * Raw reads made, as [id, register, schema, render, rbac, multitenancy].
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $reads = [];

	/**
	 * Saves made, as [data, uuid, register, schema, silent, rbac, multitenancy].
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $saves = [];

	/**
	 * Set up the credential rules.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn(str_repeat('p', 64));
		$this->credentials = new ConsumerCredentials($appConfig, $this->createMock(ISecureRandom::class));
		$this->reads = [];
		$this->saves = [];
	}//end setUp()

	/**
	 * A consumer entity.
	 *
	 * @param string               $uuid Its uuid.
	 * @param array<string, mixed> $data Its data.
	 *
	 * @return ObjectEntity
	 */
	private static function consumer(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end consumer()

	/**
	 * A stored API key credential.
	 *
	 * @param string      $key        The key.
	 * @param string      $id         Its id.
	 * @param string|null $lastUsedAt When it was last used.
	 *
	 * @return array<string, mixed>
	 */
	private function apiKey(string $key, string $id, ?string $lastUsedAt = self::LONG_AGO): array {
		return ['id' => $id, 'lastUsedAt' => $lastUsedAt] + $this->credentials->apiKeyEntry(key: $key, label: $id);
	}//end apiKey()

	/**
	 * The use over an object service whose raw read answers `$raw` (or throws) and whose save records.
	 *
	 * @param array<string, mixed>|null $raw   What the raw re-read holds; null answers no object.
	 * @param bool                      $throw Whether the raw read throws.
	 *
	 * @return ConsumerCredentialUse
	 */
	private function use(?array $raw, bool $throw = false): ConsumerCredentialUse {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true) use ($raw, $throw): ?ObjectEntity {
				$this->reads[] = [$id, $options?->register, $options?->schema, $options?->render, $_rbac, $_multitenancy];
				if ($throw === true) {
					throw new RuntimeException('database down');
				}

				return ($raw === null ? null : self::consumer(uuid: (string) $id, data: $raw));
			}
		);
		$objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options, bool $_rbac = true, bool $_multitenancy = true): ObjectEntity {
				$this->saves[] = [$object, $options->uuid, $options->target->register, $options->target->schema, $options->policy->silent, $_rbac, $_multitenancy];
				return new ObjectEntity();
			}
		);

		return new ConsumerCredentialUse(objectService: $objects, credentials: $this->credentials);
	}//end use()

	/**
	 * A matching key is true and its `lastUsedAt` is written on the raw object, silently and in system context, keeping the rest.
	 *
	 * @return void
	 */
	public function testAMatchingKeyRecordsItsUseOnTheRawObject(): void {
		$data = ['name' => 'partner', ConsumerCredentials::FIELD => [$this->apiKey(key: 'other', id: 'a'), $this->apiKey(key: 'secret', id: 'b')]];
		$before = time();

		$this->assertTrue($this->use(raw: $data)->matchesApiKey(consumer: self::consumer(uuid: 'c-1', data: $data), uuid: 'c-1', apiKey: 'secret'));

		$this->assertSame([['c-1', 'integriq', 'consumer', false, false, false]], $this->reads);
		$this->assertCount(1, $this->saves);
		[$saved, $uuid, $register, $schema, $silent, $rbac, $multitenancy] = $this->saves[0];
		$this->assertSame(['c-1', 'integriq', 'consumer', true, false, false], [$uuid, $register, $schema, $silent, $rbac, $multitenancy]);
		$this->assertSame($data[ConsumerCredentials::FIELD][0], $saved[ConsumerCredentials::FIELD][0]);
		$this->assertSame($data[ConsumerCredentials::FIELD][1]['keyHash'], $saved[ConsumerCredentials::FIELD][1]['keyHash']);
		$this->assertGreaterThanOrEqual($before, strtotime($saved[ConsumerCredentials::FIELD][1]['lastUsedAt']));
		$this->assertSame('partner', $saved['name']);
	}//end testAMatchingKeyRecordsItsUseOnTheRawObject()

	/**
	 * An unknown key is false and touches nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownKeyIsFalse(): void {
		$data = [ConsumerCredentials::FIELD => [$this->apiKey(key: 'secret', id: 'a')]];

		$this->assertFalse($this->use(raw: $data)->matchesApiKey(consumer: self::consumer(uuid: 'c-1', data: $data), uuid: 'c-1', apiKey: 'wrong'));
		$this->assertSame([], $this->reads);
		$this->assertSame([], $this->saves);
	}//end testAnUnknownKeyIsFalse()

	/**
	 * A key used within the minute, or a consumer without uuid, is true without any write.
	 *
	 * @return void
	 */
	public function testNothingIsWrittenWithinTheMinuteOrWithoutUuid(): void {
		$recent = [ConsumerCredentials::FIELD => [$this->apiKey(key: 'secret', id: 'a', lastUsedAt: (new DateTimeImmutable())->format(DATE_ATOM))]];
		$this->assertTrue($this->use(raw: $recent)->matchesApiKey(consumer: self::consumer(uuid: 'c-1', data: $recent), uuid: 'c-1', apiKey: 'secret'));

		$old = [ConsumerCredentials::FIELD => [$this->apiKey(key: 'secret', id: 'a')]];
		$this->assertTrue($this->use(raw: $old)->matchesApiKey(consumer: self::consumer(uuid: '', data: $old), uuid: '', apiKey: 'secret'));

		$this->assertSame([], $this->reads);
		$this->assertSame([], $this->saves);
	}//end testNothingIsWrittenWithinTheMinuteOrWithoutUuid()

	/**
	 * A list changed since the match, a vanished consumer or a failing read writes nothing and still lets the key through.
	 *
	 * @return void
	 */
	public function testTheWriteIsSkippedWhenTheRawObjectNoLongerFits(): void {
		$data = [ConsumerCredentials::FIELD => [$this->apiKey(key: 'secret', id: 'a')]];
		$consumer = self::consumer(uuid: 'c-1', data: $data);

		$this->assertTrue($this->use(raw: [ConsumerCredentials::FIELD => [['id' => 'replaced']]])->matchesApiKey(consumer: $consumer, uuid: 'c-1', apiKey: 'secret'));
		$this->assertTrue($this->use(raw: null)->matchesApiKey(consumer: $consumer, uuid: 'c-1', apiKey: 'secret'));
		$this->assertTrue($this->use(raw: $data, throw: true)->matchesApiKey(consumer: $consumer, uuid: 'c-1', apiKey: 'secret'));

		$this->assertCount(3, $this->reads);
		$this->assertSame([], $this->saves);
	}//end testTheWriteIsSkippedWhenTheRawObjectNoLongerFits()

	/**
	 * When the matched entry is no longer an object on the second read of the consumer, nothing is written.
	 *
	 * @return void
	 */
	public function testAnEntryThatIsNoLongerAnObjectIsNotWritten(): void {
		$data = [ConsumerCredentials::FIELD => [$this->apiKey(key: 'secret', id: 'a')]];
		$consumer = $this->createMock(ObjectEntity::class);
		$consumer->method('getObject')->willReturnOnConsecutiveCalls($data, [ConsumerCredentials::FIELD => ['gone']]);

		$this->assertTrue($this->use(raw: $data)->matchesApiKey(consumer: $consumer, uuid: 'c-1', apiKey: 'secret'));
		$this->assertSame([], $this->reads);
	}//end testAnEntryThatIsNoLongerAnObjectIsNotWritten()

	/**
	 * The first consumer whose live certificate credential pins the certificate holds it, and its use is recorded under its uuid.
	 *
	 * @return void
	 */
	public function testTheCertificateHolderIsTheFirstPinningConsumer(): void {
		$pkio = (new PemCertificateParser())->parse(pem: ClientCertificateFixtures::pems()['pkio']);
		$this->assertNotNull($pkio);
		$pin = ['id' => 'pin', 'type' => ConsumerCredentials::TYPE_CLIENT_CERTIFICATE, 'fingerprint' => $pkio->fingerprint, 'lastUsedAt' => self::LONG_AGO];
		$other = self::consumer(uuid: 'c-other', data: [ConsumerCredentials::FIELD => [$this->apiKey(key: 'k', id: 'x')]]);
		$holder = self::consumer(uuid: 'c-holder', data: [ConsumerCredentials::FIELD => [$pin]]);
		$later = self::consumer(uuid: 'c-later', data: [ConsumerCredentials::FIELD => [$pin]]);
		$use = $this->use(raw: [ConsumerCredentials::FIELD => [$pin]]);

		$this->assertSame($holder, $use->certificateHolder(consumers: [$other, $holder, $later], certificate: $pkio));
		$this->assertSame('c-holder', $this->reads[0][0]);
		$this->assertCount(1, $this->saves);
		$this->assertSame('c-holder', $this->saves[0][1]);

		$this->assertNull($use->certificateHolder(consumers: [$other], certificate: $pkio));
		$this->assertNull($use->certificateHolder(consumers: [], certificate: $pkio));
	}//end testTheCertificateHolderIsTheFirstPinningConsumer()
}//end class

<?php

/**
 * The host-key store finds a source, reads its pinned fingerprint and pins a new one.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-sources-sftp-adapter/specs/data-infra-connectors/spec.md#requirement-a-partners-sftp-or-ftps-server-is-a-source-req-sftp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\RemoteFiles;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\HostKeyPin;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\SourceHostKeyStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers SourceHostKeyStore.
 */
#[CoversClass(SourceHostKeyStore::class)]
#[UsesClass(HostKeyPin::class)]
final class SourceHostKeyStoreTest extends TestCase {

	/**
	 * The object service.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The store under test.
	 *
	 * @var SourceHostKeyStore
	 */
	private SourceHostKeyStore $store;

	/**
	 * Build the store.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->store = new SourceHostKeyStore(orObjectService: $this->objects, logger: $this->logger);
	}//end setUp()

	/**
	 * A source object with the given data.
	 *
	 * @param array<string,mixed> $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private static function sourceWith(array $data): ObjectEntity {
		$source = new ObjectEntity();
		$source->setObject($data);
		$source->setUuid('source-1');

		return $source;
	}//end sourceWith()

	/**
	 * A source is looked up in the integriq register, without RBAC.
	 *
	 * @return void
	 */
	public function testASourceIsFoundInTheIntegriqRegister(): void {
		$source = self::sourceWith(data: ['type' => 'sftp']);
		$this->objects->expects($this->once())->method('find')
			->with(
				'source-1',
				$this->callback(static fn (ObjectFindOptions $options): bool => $options->register === 'integriq' && $options->schema === 'source'),
				false
			)
			->willReturn($source);

		self::assertSame($source, $this->store->source(id: 'source-1'));
	}//end testASourceIsFoundInTheIntegriqRegister()

	/**
	 * An unknown source, or an answer that is no object, is null.
	 *
	 * @return void
	 */
	public function testAMissingSourceIsNull(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('gone')),
			null
		);

		self::assertNull($this->store->source(id: 'gone'));
		self::assertNull($this->store->source(id: 'empty'));
	}//end testAMissingSourceIsNull()

	/**
	 * The pinned fingerprint is read normalised, and none pinned reads as empty.
	 *
	 * @return void
	 */
	public function testThePinnedFingerprintIsReadNormalised(): void {
		self::assertSame('SHA256:abcd', $this->store->pinnedOf(source: self::sourceWith(data: ['configuration' => ['hostKeyFingerprint' => ' abcd== ']])));
		self::assertSame('', $this->store->pinnedOf(source: self::sourceWith(data: ['configuration' => []])));
		self::assertSame('', $this->store->pinnedOf(source: self::sourceWith(data: [])));
		self::assertSame('SHA256:xyz', $this->store->normalised(fingerprint: 'sha256:xyz='));
	}//end testThePinnedFingerprintIsReadNormalised()

	/**
	 * Pinning saves the fingerprint into the source's configuration, keeping the rest.
	 *
	 * @return void
	 */
	public function testPinningSavesTheFingerprintIntoTheConfiguration(): void {
		$this->objects->expects($this->once())->method('saveObject')
			->with(
				['type' => 'sftp', 'configuration' => ['username' => 'partner', 'hostKeyFingerprint' => 'SHA256:new']],
				$this->callback(static fn (ObjectSaveOptions $options): bool => $options->target->register === 'integriq' && $options->target->schema === 'source' && $options->uuid === 'source-1')
			);
		$this->logger->expects($this->never())->method('error');

		self::assertNull($this->store->pin(source: self::sourceWith(data: ['type' => 'sftp', 'configuration' => ['username' => 'partner']]), fingerprint: 'SHA256:new'));
	}//end testPinningSavesTheFingerprintIntoTheConfiguration()

	/**
	 * A source without configuration gets one; a refused save is logged and its reason returned.
	 *
	 * @return void
	 */
	public function testARefusedPinIsLoggedAndReturned(): void {
		$this->objects->expects($this->once())->method('saveObject')
			->with(['type' => 'sftp', 'configuration' => ['hostKeyFingerprint' => 'SHA256:new']])
			->willThrowException(new RuntimeException('validation failed'));
		$this->logger->expects($this->once())->method('error')
			->with('[SourceHostKeyController] the host key was not pinned', ['exception' => 'validation failed']);

		self::assertSame('validation failed', $this->store->pin(source: self::sourceWith(data: ['type' => 'sftp']), fingerprint: 'SHA256:new'));
	}//end testARefusedPinIsLoggedAndReturned()
}//end class

<?php

/**
 * Unit tests for StreamConnectionRecords: stream endpoint lookup and the connection call log.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Gateway
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-30-gateway-graphql-and-streaming-protocols/specs/endpoint-runtime/spec.md#requirement-a-web-server-or-broker-asks-integriq-who-may-connect-req-gqlp-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Gateway;

use OCA\Integriq\Service\Gateway\StreamConnectionRecords;
use OCA\Integriq\Service\Gateway\StreamRouteMatcher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Which stream endpoint covers a connection, and what is logged about it.
 */
#[CoversClass(StreamConnectionRecords::class)]
#[UsesClass(StreamRouteMatcher::class)]
class StreamConnectionRecordsTest extends TestCase {

	private ObjectService&MockObject $objects;

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A stored endpoint.
	 *
	 * @param array<string,mixed> $data The endpoint's object.
	 * @param string              $uuid Its uuid.
	 *
	 * @return ObjectEntity
	 */
	private static function endpoint(array $data, string $uuid = ''): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($data);
		$entity->setUuid($uuid);
		return $entity;
	}//end endpoint()

	/**
	 * The records over the doubles.
	 *
	 * @return StreamConnectionRecords
	 */
	private function records(): StreamConnectionRecords {
		return new StreamConnectionRecords($this->objects, $this->logger);
	}//end records()

	public function testOnlyStreamEndpointsOfTheProtocolAreReturnedUnscoped(): void {
		$ws = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'websocket', 'streamRoute' => '/ws/*']);
		$mqtt = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'mqtt']);
		$api = self::endpoint(['targetType' => 'api', 'streamProtocol' => 'websocket']);
		$this->objects->expects(self::once())->method('findAll')
			->with(
				[
					'filters' => ['register' => 'integriq', 'schema' => 'endpoint', 'targetType' => 'stream', 'streamProtocol' => 'websocket'],
					'limit' => 500,
				],
				false,
				false
			)
			->willReturn(['results' => [$ws, $mqtt, 'not an entity', $api], 'total' => 4]);

		self::assertSame([$ws], $this->records()->streamEndpoints('websocket'));
	}//end testOnlyStreamEndpointsOfTheProtocolAreReturnedUnscoped()

	public function testAPlainListAnswerIsReadToo(): void {
		$grpc = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'grpc']);
		$this->objects->method('findAll')->willReturn([$grpc]);

		self::assertSame([$grpc], $this->records()->streamEndpoints('grpc'));
	}//end testAPlainListAnswerIsReadToo()

	public function testAReadFailureGivesNoEndpointsAndIsLogged(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects(self::once())->method('warning')
			->with('integriq: stream endpoints could not be read', ['exception' => 'db down']);

		self::assertSame([], $this->records()->streamEndpoints('websocket'));
	}//end testAReadFailureGivesNoEndpointsAndIsLogged()

	public function testTheFirstEndpointWhoseRouteCoversTheTargetIsChosen(): void {
		$noRoute = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'websocket']);
		$other = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'websocket', 'streamRoute' => '/chat/*']);
		$covering = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'websocket', 'streamRoute' => '/ws/*']);
		$later = self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'websocket', 'streamRoute' => '/ws/*']);
		$this->objects->method('findAll')->willReturn(['results' => [$noRoute, $other, $covering, $later]]);

		self::assertSame($covering, $this->records()->streamEndpoint('websocket', 'wss://gw.example/ws/room-1'));
	}//end testTheFirstEndpointWhoseRouteCoversTheTargetIsChosen()

	public function testNoCoveringRouteGivesNoEndpoint(): void {
		$this->objects->method('findAll')->willReturn(['results' => [self::endpoint(['targetType' => 'stream', 'streamProtocol' => 'mqtt', 'streamRoute' => 'sensors/+'])]]);

		self::assertNull($this->records()->streamEndpoint('mqtt', 'other/topic'));
	}//end testNoCoveringRouteGivesNoEndpoint()

	public function testAnAllowedConnectionIsLoggedWithEndpointConsumerAndConnection(): void {
		$saved = [];
		$this->objects->expects(self::once())->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options, bool $rbac, bool $multitenancy) use (&$saved): ObjectEntity {
				$saved = [$object, $options, $rbac, $multitenancy];
				return new ObjectEntity();
			}
		);
		$this->logger->expects(self::never())->method('warning');

		$this->records()->log(
			['protocol' => 'websocket', 'connectionId' => '  ' . str_repeat('c', 300) . ' '],
			self::endpoint([], 'ep-uuid'),
			self::endpoint(['uuid' => 'ignored'], 'consumer-uuid'),
			['status' => 200, 'reason' => 'ignored']
		);

		[$row, $options, $rbac, $multitenancy] = $saved;
		self::assertSame(200, $row['statusCode']);
		self::assertSame('Connection allowed', $row['statusMessage']);
		self::assertSame(['inbound', 'websocket'], [$row['direction'], $row['protocol']]);
		self::assertSame(str_repeat('c', 255), $row['connectionId']);
		self::assertSame(['ep-uuid', 'consumer-uuid'], [$row['endpoint'], $row['consumer']]);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $row['created']);
		self::assertSame(['integriq', 'call_log'], [$options->target->register, $options->target->schema]);
		self::assertSame([false, false], [$rbac, $multitenancy]);
	}//end testAnAllowedConnectionIsLoggedWithEndpointConsumerAndConnection()

	public function testARefusedConnectionIsLoggedWithItsReasonAndNoOptionalFields(): void {
		$saved = null;
		$this->objects->method('saveObject')->willReturnCallback(
			function ($object, ...$rest) use (&$saved): ObjectEntity {
				$saved = $object;
				return new ObjectEntity();
			}
		);

		$this->records()->log(['protocol' => 'mqtt', 'connectionId' => '   '], null, null, ['status' => 403, 'reason' => 'no consumer']);

		self::assertSame(403, $saved['statusCode']);
		self::assertSame('Connection refused: no consumer', $saved['statusMessage']);
		self::assertArrayNotHasKey('connectionId', $saved);
		self::assertArrayNotHasKey('endpoint', $saved);
		self::assertArrayNotHasKey('consumer', $saved);
	}//end testARefusedConnectionIsLoggedWithItsReasonAndNoOptionalFields()

	public function testAFailedLogWriteIsOnlyLogged(): void {
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('schema missing'));
		$this->logger->expects(self::once())->method('warning')
			->with('integriq: failed to record a stream connection call_log: schema missing');

		$this->records()->log(['protocol' => 'grpc'], null, null, ['status' => 401, 'reason' => 'x']);
	}//end testAFailedLogWriteIsOnlyLogged()

	public function testUuidOfReadsTheEntityUuid(): void {
		self::assertSame('u-1', $this->records()->uuidOf(self::endpoint(['uuid' => 'other'], 'u-1')));
	}//end testUuidOfReadsTheEntityUuid()
}//end class

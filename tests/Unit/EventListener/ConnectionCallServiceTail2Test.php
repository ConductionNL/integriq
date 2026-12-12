<?php

/**
 * Tail unit tests for ConnectionCallService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An empty app id, a raw POST body, and call logs whose response is not a map or whose body is not text.
 */
#[CoversClass(ConnectionCallService::class)]
class ConnectionCallServiceTail2Test extends TestCase {

	/**
	 * A linked source entity.
	 *
	 * @return ObjectEntity
	 */
	private static function source(): ObjectEntity {
		$source = new ObjectEntity();
		$source->setObject(['slug' => 'planner']);

		return $source;

	}//end source()

	/**
	 * A store declaring connection `route` of app `myapp`, linked to a source.
	 *
	 * @return ConnectionStoreInterface
	 */
	private function store(): ConnectionStoreInterface {
		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->method('findRows')->willReturn([['data' => ['app' => 'myapp', 'key' => 'route', 'source' => 'src-1']]]);
		$store->method('findSource')->willReturn(self::source());

		return $store;

	}//end store()

	/**
	 * A call log carrying the given payload.
	 *
	 * @param array<string, mixed> $data The payload.
	 *
	 * @return ObjectEntity
	 */
	private static function callLog(array $data): ObjectEntity {
		$log = new ObjectEntity();
		$log->setObject($data);

		return $log;

	}//end callLog()

	/**
	 * An empty app id declares nothing; the store is not asked.
	 *
	 * @return void
	 */
	public function testEmptyAppDeclaresNothing(): void {
		$store = $this->createMock(ConnectionStoreInterface::class);
		$store->expects($this->never())->method('findRows');

		$service = new ConnectionCallService(
			store: $store,
			callService: $this->createMock(CallServiceInterface::class),
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame(
			['refusal' => ['code' => ConnectionCallService::NOT_DECLARED, 'reason' => 'The app "" declares no connection "route".']],
			$service->linkedSource(app: '', connectionKey: 'route')
		);

	}//end testEmptyAppDeclaresNothing()

	/**
	 * A POST with a text body sends it as is; a response that is not a map yields status 0 and no body.
	 *
	 * @return void
	 */
	public function testRawPostBodyAndNonMapResponse(): void {
		$callService = $this->createMock(CallServiceInterface::class);
		$callService->expects($this->once())->method('call')
			->with($this->anything(), '/route', 'POST', ['query' => ['a' => '1'], 'body' => 'raw=1'])
			->willReturn(self::callLog(data: ['response' => 'opaque']));

		$service = new ConnectionCallService(
			store: $this->store(),
			callService: $callService,
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame(
			['status' => 0, 'body' => null, 'sourceSlug' => 'planner'],
			$service->call(app: 'myapp', connectionKey: 'route', method: 'post', path: '/route', query: ['a' => '1'], body: 'raw=1')
		);

	}//end testRawPostBodyAndNonMapResponse()

	/**
	 * A body the call log already holds decoded is passed through.
	 *
	 * @return void
	 */
	public function testDecodedBodyIsPassedThrough(): void {
		$callService = $this->createMock(CallServiceInterface::class);
		$callService->method('call')->willReturn(
			self::callLog(data: ['response' => ['statusCode' => 200, 'body' => ['distance' => 12]]])
		);

		$service = new ConnectionCallService(
			store: $this->store(),
			callService: $callService,
			logger: $this->createMock(LoggerInterface::class)
		);

		$this->assertSame(
			['status' => 200, 'body' => ['distance' => 12], 'sourceSlug' => 'planner'],
			$service->call(app: 'myapp', connectionKey: 'route')
		);

	}//end testDecodedBodyIsPassedThrough()
}//end class

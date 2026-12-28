<?php

/**
 * A connection call honours its declaration: passHeaders and withholdBodies (REQ-CONN-010).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Event\ConnectionCallRequestedEvent;
use OCA\Integriq\EventListener\ConnectionCallRequestedListener;
use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Keepiq's Passwork connection: only the listed header reaches the source, and no body is kept.
 *
 *
 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#requirement-a-connection-call-honours-its-declaration-req-conn-010
 */
#[CoversClass(\OCA\Integriq\EventListener\ConnectionCallService::class)]
#[CoversClass(\OCA\Integriq\Service\PassHeaderRules::class)]
class ConnectionCallDeclarationTest extends TestCase {

	/**
	 * The connection rows and sources.
	 *
	 * @var ConnectionStoreInterface&MockObject
	 */
	private $store;

	/**
	 * The call engine.
	 *
	 * @var CallServiceInterface&MockObject
	 */
	private $callService;

	/**
	 * What the call engine was asked: config and withholdBodies.
	 *
	 * @var array<string,mixed>
	 */
	private array $asked = [];

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->store       = $this->createMock(originalClassName: ConnectionStoreInterface::class);
		$this->callService = $this->createMock(originalClassName: CallServiceInterface::class);

		$source = new ObjectEntity();
		$source->setUuid('src-passwork');
		$source->setObject(['slug' => 'passwork', 'location' => 'https://passwork.example.org/api/v1']);
		$this->store->method('findSource')->willReturn($source);

		$answer = new ObjectEntity();
		$answer->setObject(['statusCode' => 200, 'response' => ['statusCode' => 200, 'body' => '{"items":[{"id":"p1"}]}']]);
		$this->callService->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint, string $method, array $config, ...$rest) use ($answer): ObjectEntity {
				// $rest holds the engine's later parameters in order; withholdBodies is the ninth of them.
				$this->asked = ['config' => $config, 'withholdBodies' => ($rest[8] ?? null)];
				return $answer;
			}
		);
	}//end setUp()

	/**
	 * Keepiq's declared Passwork connection.
	 *
	 * @param array<string,mixed> $declared The declaration fields beyond key and title.
	 *
	 * @return void
	 */
	private function declarePasswork(array $declared): void {
		$declaration = array_merge(['key' => 'passwork', 'title' => 'Passwork'], $declared);
		$this->store->method('findRows')->with('keepiq')->willReturn(
			[
				[
					'uuid' => 'row-1',
					'data' => ['app' => 'keepiq', 'key' => 'passwork', 'title' => 'Passwork', 'source' => 'src-passwork', 'declaration' => $declaration],
				],
			]
		);
	}//end declarePasswork()

	/**
	 * Send keepiq's call through the listener.
	 *
	 * @param array<string,string> $headers The headers keepiq sends.
	 *
	 * @return ConnectionCallRequestedEvent The handled event.
	 */
	private function send(array $headers): ConnectionCallRequestedEvent {
		$event = new ConnectionCallRequestedEvent(
			sourceApp: 'keepiq',
			connectionKey: 'passwork',
			method: 'GET',
			path: '/vaults',
			headers: $headers
		);
		$service = new ConnectionCallService(store: $this->store, callService: $this->callService, logger: new NullLogger());
		(new ConnectionCallRequestedListener(service: $service, logger: new NullLogger()))->handle($event);

		return $event;
	}//end send()

	/**
	 * Only the listed header reaches the source; the caller's Authorization is dropped, the call still runs.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#scenario-only-the-listed-header-reaches-the-source
	 */
	public function testOnlyTheListedHeaderReachesTheSource(): void {
		$this->declarePasswork(declared: ['passHeaders' => ['X-Master-Key-Hash']]);

		$event = $this->send(headers: ['x-master-key-hash' => 'h4sh', 'Authorization' => 'Bearer keepiq-own', 'X-Other' => 'x']);

		$this->assertNull(actual: $event->getRefusal());
		$this->assertSame(expected: ['x-master-key-hash' => 'h4sh'], actual: $this->asked['config']['headers']);
		$this->assertFalse(condition: $this->asked['withholdBodies']);
	}//end testOnlyTheListedHeaderReachesTheSource()

	/**
	 * A connection without passHeaders sends none of the caller's headers.
	 *
	 * @return void
	 */
	public function testAnUndeclaredConnectionPassesNoHeaders(): void {
		$this->declarePasswork(declared: []);

		$this->send(headers: ['X-Master-Key-Hash' => 'h4sh']);

		$this->assertArrayNotHasKey(key: 'headers', array: $this->asked['config']);
	}//end testAnUndeclaredConnectionPassesNoHeaders()

	/**
	 * A withheld connection runs the call with withholdBodies although the caller did not ask; the caller gets the full answer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#scenario-a-withheld-connection-keeps-no-body
	 */
	public function testAWithheldConnectionKeepsNoBody(): void {
		$this->declarePasswork(declared: ['withholdBodies' => true, 'passHeaders' => ['X-Master-Key-Hash']]);

		$event = $this->send(headers: []);

		$this->assertTrue(condition: $this->asked['withholdBodies']);
		$this->assertArrayNotHasKey(key: 'withholdBodies', array: $this->asked['config']);
		$this->assertSame(expected: ['items' => [['id' => 'p1']]], actual: $event->getResult()['body']);
	}//end testAWithheldConnectionKeepsNoBody()
}//end class

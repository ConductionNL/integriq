<?php

/**
 * Unit tests for the `integriq.source` entity reader and its listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 * @license  EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\FlowEntityReaderListener;
use OCA\Integriq\Flow\SourceEntityReader;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowEntityReadRequest;
use OCA\OpenRegister\Service\Flow\RegisterFlowEntityReadersEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @spec openspec/changes/source-entity-reader/specs/source-webhooks/spec.md#requirement-a-flow-reads-a-sources-state-through-the-entity-reader-req-swh-002
 */
class SourceEntityReaderTest extends TestCase {

	/** @var ConnectionStoreInterface&MockObject */
	private ConnectionStoreInterface $store;

	private SourceEntityReader $reader;

	protected function setUp(): void {
		$this->store = $this->createMock(ConnectionStoreInterface::class);
		$this->reader = new SourceEntityReader(store: $this->store);
	}

	private function source(): ObjectEntity {
		$source = new ObjectEntity();
		$source->setUuid('source-uuid');
		$source->setObject([
			'slug' => 'jira-cloud',
			'name' => 'Jira',
			'type' => 'json',
			'isEnabled' => true,
			'status' => 'ok',
			'location' => 'https://user:hunter2@example.atlassian.net',
			'apikey' => 'API-KEY-SECRET',
			'password' => 'PASSWORD-SECRET',
			'secret' => 'CLIENT-SECRET',
			'jwt' => 'JWT-SECRET',
			'headers' => ['Authorization' => 'Bearer HEADER-SECRET'],
			'circuitBreakerState' => 'closed',
			'configuration' => [
				'authentication' => ['credentialRef' => 'CREDENTIAL-REF'],
				'webhook' => [
					'flow' => 'jira-webhook',
					'secret' => ['credentialRef' => 'WEBHOOK-CREDENTIAL-REF'],
					'registration' => ['create' => ['endpoint' => '/rest/webhooks/1.0/webhook']],
					'state' => ['ids' => ['single' => '42'], 'fingerprint' => 'FINGERPRINT-HASH'],
				],
			],
		]);

		return $source;
	}

	private function read(string $reference): ?array {
		return ($this->reader)(new FlowEntityReadRequest(entityType: 'integriq.source', reference: $reference, actor: 'admin'));
	}

	public function testARegisteredWebhookReadsAsRegistered(): void {
		$this->store->method('findSource')->willThrowException(new RuntimeException('not a uuid'));
		$this->store->method('findSourceBySlug')->with('jira-cloud')->willReturn($this->source());

		$state = $this->read(reference: ' jira-cloud ');

		$this->assertSame('source-uuid', $state['uuid']);
		$this->assertSame('jira-cloud', $state['slug']);
		$this->assertTrue($state['isEnabled']);
		$this->assertSame(['state' => 'closed', 'openedAt' => null], $state['circuitBreaker']);
		$this->assertSame(['configured' => true, 'registered' => true, 'ids' => ['single' => '42'], 'flow' => 'jira-webhook'], $state['webhook']);
	}

	public function testNoSecretLeavesTheReader(): void {
		$this->store->method('findSource')->with('source-uuid')->willReturn($this->source());

		$encoded = (string) json_encode($this->read(reference: 'source-uuid'));

		foreach (['SECRET', 'CREDENTIAL-REF', 'FINGERPRINT', 'hunter2', 'location', 'headers', 'configuration'] as $needle) {
			$this->assertStringNotContainsString($needle, $encoded);
		}
	}

	public function testAWebhookWithoutIdsIsNotRegistered(): void {
		$this->assertSame(
			['configured' => false, 'registered' => false, 'ids' => [], 'flow' => null],
			SourceEntityReader::stateOf(data: ['configuration' => ['webhook' => ['state' => ['ids' => ['', null]]]]], uuid: 'u')['webhook']
		);
		$this->assertFalse(SourceEntityReader::stateOf(data: ['isEnabled' => false], uuid: 'u')['isEnabled']);
	}

	public function testAnUnknownOrEmptyReferenceIsNull(): void {
		$this->store->method('findSource')->willReturn(null);
		$this->store->method('findSourceBySlug')->willReturn(null);

		$this->assertNull($this->read(reference: 'nothing'));
		$this->assertNull($this->read(reference: '  '));
	}

	public function testTheListenerRegistersTheSourceReaderOnlyOnItsEvent(): void {
		$listener = new FlowEntityReaderListener(sourceReader: $this->reader);
		$listener->handle(new Event());

		$event = new RegisterFlowEntityReadersEvent();
		$listener->handle($event);

		$this->assertSame(['integriq.source' => $this->reader], $event->getReaders());
	}
}

<?php

/**
 * The typed document search and fetch commands, answered through the listeners
 * with the real event classes, as a sibling app (dossiq) dispatches them.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/document-cms-connectors/spec.md#requirement-a-sibling-app-searches-and-fetches-through-typed-commands-req-dcc-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\Event\DocumentFetchRequestedEvent;
use OCA\Integriq\Event\DocumentSearchRequestedEvent;
use OCA\Integriq\EventListener\DocumentFetchRequestedListener;
use OCA\Integriq\EventListener\DocumentSearchRequestedListener;
use OCA\Integriq\Service\Adapter\Saas\DocumentConnectionGuard;
use OCA\Integriq\Service\Adapter\Saas\Microsoft365Adapter;
use OCA\Integriq\Service\Chat\TalkMessageSource;
use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\EventDispatcher\Event;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Container\ContainerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Integriq\EventListener\DocumentSearchRequestedListener::class)]
#[CoversClass(\OCA\Integriq\EventListener\DocumentFetchRequestedListener::class)]
#[CoversClass(\OCA\Integriq\Event\DocumentSearchRequestedEvent::class)]
#[CoversClass(\OCA\Integriq\Event\DocumentFetchRequestedEvent::class)]
#[UsesClass(\OCA\Integriq\Service\Chat\TalkMessageSource::class)]
#[UsesClass(\OCA\Integriq\Service\Chat\ThreadTranscript::class)]
#[UsesClass(\OCA\Integriq\Service\Chat\TalkThreadReader::class)]
class DocumentSearchAndFetchListenerTest extends TestCase {

	/**
	 * A guard that answers whether the asking app has a linked connection.
	 *
	 * @param bool $linked The answer.
	 *
	 * @return DocumentConnectionGuard
	 */
	private function linked(bool $linked): DocumentConnectionGuard {
		$guard = $this->createMock(DocumentConnectionGuard::class);
		$guard->method('isLinked')->willReturn($linked);

		return $guard;
	}//end linked()

	/**
	 * The Talk source as it is where Talk is not installed.
	 *
	 * @return TalkMessageSource
	 */
	private function talkAbsent(): TalkMessageSource {
		return new TalkMessageSource(
			$this->createMock(IAppManager::class),
			$this->createMock(ContainerInterface::class),
			$this->createMock(IUserManager::class),
			$this->createMock(ICommentsManager::class)
		);
	}//end talkAbsent()

	public function testASearchFromAnUnlinkedAppIsRefusedWithoutAGraphCall(): void {
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->method('isConnected')->willReturn(true);
		$adapter->expects(self::never())->method('search');

		$event = new DocumentSearchRequestedEvent('rogue-app', '', 'pjansen', 'Stationsplein');
		(new DocumentSearchRequestedListener($adapter, $this->linked(false), $this->createMock(LoggerInterface::class), $this->talkAbsent()))->handle($event);

		self::assertSame(['hits' => [], 'moreCount' => 0, 'notices' => ['not-linked']], $event->getResult());
	}//end testASearchFromAnUnlinkedAppIsRefusedWithoutAGraphCall()

	public function testAFetchFromAnUnlinkedAppIsRefusedWithoutAGraphCall(): void {
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->expects(self::never())->method('fetch');

		$event = new DocumentFetchRequestedEvent('rogue-app', '', 'pjansen', 'driveItem:d1:i1');
		(new DocumentFetchRequestedListener($adapter, $this->linked(false), $this->createMock(LoggerInterface::class), $this->talkAbsent()))->handle($event);

		self::assertFalse($event->isHandled());
		self::assertNull($event->getResult());
	}//end testAFetchFromAnUnlinkedAppIsRefusedWithoutAGraphCall()

	public function testTheGuardResolvesTheConnectionFromAppAndKey(): void {
		$store = $this->createMock(ConnectionStore::class);
		$store->method('findRows')->willReturnCallback(
			static fn (?string $app = null): array => ($app === 'dossiq')
				? [
					['uuid' => 'r1', 'data' => ['app' => 'dossiq', 'key' => 'documents', 'source' => 's-1']],
					['uuid' => 'r2', 'data' => ['app' => 'dossiq', 'key' => 'unlinked']],
					['uuid' => 'r3', 'data' => ['app' => 'dossiq', 'key' => 'gone', 'source' => 's-gone']],
				]
				: []
		);
		$store->method('findSource')->willReturnCallback(
			fn (string $uuid) => ($uuid === 's-1') ? ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'any-source'], 's-1') : null
		);
		$guard = new DocumentConnectionGuard($store);

		self::assertTrue($guard->isLinked('dossiq', 'documents'));
		self::assertFalse($guard->isLinked('dossiq', 'unlinked'), 'a declared connection without a source is not linked');
		self::assertFalse($guard->isLinked('dossiq', 'gone'), 'a link to a deleted source is not linked');
		self::assertFalse($guard->isLinked('dossiq', 'other'), 'an unknown key is refused');
		self::assertFalse($guard->isLinked('dossiq', ''), 'an empty key is ambiguous when the app declares several');
		self::assertFalse($guard->isLinked('rogue-app', 'documents'), 'an app with no connection is refused');
		self::assertFalse($guard->isLinked('', 'documents'));
	}//end testTheGuardResolvesTheConnectionFromAppAndKey()

	public function testTheGuardAcceptsAnEmptyKeyForAnAppWithOneLinkedConnection(): void {
		$store = $this->createMock(ConnectionStore::class);
		$store->method('findRows')->willReturn([['uuid' => 'r1', 'data' => ['app' => 'dossiq', 'key' => 'documents', 'source' => 's-1']]]);
		$store->method('findSource')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'any-source'], 's-1'));

		self::assertTrue((new DocumentConnectionGuard($store))->isLinked('dossiq', ''));
	}//end testTheGuardAcceptsAnEmptyKeyForAnAppWithOneLinkedConnection()

	public function testTheGuardFailsClosedWhenTheRowsCannotBeRead(): void {
		$store = $this->createMock(ConnectionStore::class);
		$store->method('findRows')->willThrowException(new \RuntimeException('register down'));

		self::assertFalse((new DocumentConnectionGuard($store))->isLinked('dossiq', 'documents'));
	}//end testTheGuardFailsClosedWhenTheRowsCannotBeRead()

	public function testASearchIsAnsweredWithTheAdaptersHits(): void {
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->method('isConnected')->willReturn(true);
		$adapter->expects(self::once())->method('search')
			->with('Stationsplein', '2025-01-01', '2026-06-30', [], 50, 'pjansen')
			->willReturn(['hits' => [['remoteId' => 'driveItem:d1:i1']], 'moreCount' => 0, 'notices' => []]);

		$event = new DocumentSearchRequestedEvent('dossiq', '', 'pjansen', 'Stationsplein', '2025-01-01', '2026-06-30');
		(new DocumentSearchRequestedListener($adapter, $this->linked(true), $this->createMock(LoggerInterface::class), $this->talkAbsent()))->handle($event);

		self::assertTrue($event->isHandled());
		self::assertSame('driveItem:d1:i1', $event->getResult()['hits'][0]['remoteId']);
		self::assertSame('dossiq', $event->getSourceApp());
		self::assertSame('', $event->getConnectionKey());
	}//end testASearchIsAnsweredWithTheAdaptersHits()

	public function testWithoutAConnectionTheSearchSaysSo(): void {
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->method('isConnected')->willReturn(false);
		$adapter->expects(self::never())->method('search');

		$event = new DocumentSearchRequestedEvent('dossiq', '', 'pjansen', 'x');
		(new DocumentSearchRequestedListener($adapter, $this->linked(true), $this->createMock(LoggerInterface::class), $this->talkAbsent()))->handle($event);

		// Talk is not installed in the unit container, so the Talk part answers its notice beside it.
		self::assertSame(['hits' => [], 'moreCount' => 0, 'notices' => ['not-connected', 'talk-not-installed']], $event->getResult());
	}//end testWithoutAConnectionTheSearchSaysSo()

	public function testAFetchHandsOverTheFileAndLeavesAnUnknownHandleUnhandled(): void {
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->method('fetch')->willReturnCallback(
			static fn (string $handle, string $userId): ?array => ($handle === 'driveItem:d1:i1') ? ['fileName' => 'a.docx', 'mimeType' => 'application/msword', 'content' => 'BYTES'] : null
		);
		$listener = new DocumentFetchRequestedListener($adapter, $this->linked(true), $this->createMock(LoggerInterface::class), $this->talkAbsent());

		$found = new DocumentFetchRequestedEvent('dossiq', '', 'pjansen', 'driveItem:d1:i1');
		$listener->handle($found);
		self::assertTrue($found->isHandled());
		self::assertSame('BYTES', $found->getResult()['content']);
		self::assertSame('driveItem:d1:i1', $found->getHandle());

		$missing = new DocumentFetchRequestedEvent('dossiq', '', 'pjansen', 'message:m1');
		$listener->handle($missing);
		self::assertFalse($missing->isHandled());
		self::assertNull($missing->getResult());
	}//end testAFetchHandsOverTheFileAndLeavesAnUnknownHandleUnhandled()

	public function testAnotherEventIsIgnoredAndAFailureLeavesTheEventUnhandled(): void {
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->method('isConnected')->willReturn(true);
		$adapter->method('search')->willThrowException(new \RuntimeException('graph down'));
		$listener = new DocumentSearchRequestedListener($adapter, $this->linked(true), $this->createMock(LoggerInterface::class), $this->talkAbsent());

		$listener->handle(new Event());
		$event = new DocumentSearchRequestedEvent('dossiq', '', 'pjansen', 'x');
		$listener->handle($event);

		self::assertFalse($event->isHandled());
	}//end testAnotherEventIsIgnoredAndAFailureLeavesTheEventUnhandled()

	/**
	 * The guard is asked for the app and key, and each outcome is logged
	 * with the search's audit: refused, answered and failed.
	 *
	 * @return void
	 */
	public function testEverySearchOutcomeIsAudited(): void {
		$guard = $this->createMock(DocumentConnectionGuard::class);
		$guard->expects(self::exactly(3))->method('isLinked')->with('dossiq', 'conn-1')->willReturnOnConsecutiveCalls(false, true, true);
		$adapter = $this->createMock(Microsoft365Adapter::class);
		$adapter->method('isConnected')->willReturn(true);
		$adapter->method('search')->willReturnOnConsecutiveCalls(['hits' => [], 'moreCount' => 0, 'notices' => []], $this->throwException(new \RuntimeException('graph down')));
		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['info', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(function (string $message, array $context) use (&$logged, $level): void {
				$logged[] = [$level, $message, $context];
			});
		}
		$listener = new DocumentSearchRequestedListener($adapter, $guard, $logger, $this->talkAbsent());

		$refused = new DocumentSearchRequestedEvent('dossiq', 'conn-1', 'pjansen', 'x');
		$listener->handle($refused);
		$listener->handle(new DocumentSearchRequestedEvent('dossiq', 'conn-1', 'pjansen', 'x'));
		$listener->handle(new DocumentSearchRequestedEvent('dossiq', 'conn-1', 'pjansen', 'x'));

		$audit = ['sourceApp' => 'dossiq', 'connectionKey' => 'conn-1', 'userId' => 'pjansen', 'terms' => 'x'];
		self::assertSame(['hits' => [], 'moreCount' => 0, 'notices' => ['not-linked']], $refused->getResult());
		self::assertSame(
			[
				['warning', 'Integriq: a document search was refused, the app has no linked connection', $audit],
				['info', 'Integriq: a document search was answered', $audit],
				['warning', 'Integriq: a document search failed', $audit + ['error' => 'graph down']],
			],
			$logged
		);

	}//end testEverySearchOutcomeIsAudited()
}//end class

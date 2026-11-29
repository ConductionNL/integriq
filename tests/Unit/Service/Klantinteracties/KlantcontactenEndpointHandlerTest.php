<?php

/**
 * KlantcontactenEndpointHandler unit tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Klantinteracties
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Klantinteracties;

use OCA\Integriq\Event\KlantcontactenQueryEvent;
use OCA\Integriq\Service\Klantinteracties\KlantcontactenEndpointHandler;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The klantcontacten come from the apps that answer the query event.
 */
#[CoversClass(KlantcontactenEndpointHandler::class)]
#[CoversClass(KlantcontactenQueryEvent::class)]
class KlantcontactenEndpointHandlerTest extends TestCase {

	private const BASE = 'https://nc.example/index.php/apps/integriq/klantinteracties/api/v1';

	/**
	 * The events the handler dispatched.
	 *
	 * @var array<int, KlantcontactenQueryEvent>
	 */
	private array $asked = [];

	/**
	 * A handler whose dispatcher lets one listener answer.
	 *
	 * @param callable(KlantcontactenQueryEvent): void $listener The answering app.
	 *
	 * @return KlantcontactenEndpointHandler
	 */
	private function handler(callable $listener): KlantcontactenEndpointHandler {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (Event $event) use ($listener): void {
				if ($event instanceof KlantcontactenQueryEvent) {
					$this->asked[] = $event;
					$listener($event);
				}
			}
		);

		return new KlantcontactenEndpointHandler(dispatcher: $dispatcher);

	}//end handler()

	/**
	 * A listed klantcontact carries its self url, in the VNG envelope.
	 *
	 * @return void
	 */
	public function testAListedKlantcontactCarriesItsSelfUrl(): void {
		$handler = $this->handler(
			static function (KlantcontactenQueryEvent $event): void {
				$event->answer(appId: 'pipelinq', results: [['uuid' => 'abc', 'onderwerp' => 'Vraag over afval']], count: 1);
			}
		);

		$answer = $handler->index(baseUrl: self::BASE);

		self::assertSame(200, $answer['status']);
		self::assertSame(1, $answer['body']['count']);
		self::assertNull($answer['body']['next']);
		self::assertNull($answer['body']['previous']);
		self::assertSame(self::BASE.'/klantcontacten/abc', $answer['body']['results'][0]['url']);
		self::assertSame('Vraag over afval', $answer['body']['results'][0]['onderwerp']);
		self::assertSame(1, $this->asked[0]->getPage());
		self::assertSame(KlantcontactenEndpointHandler::PAGE_SIZE, $this->asked[0]->getPageSize());
		self::assertNull($this->asked[0]->getUuid());

	}//end testAListedKlantcontactCarriesItsSelfUrl()

	/**
	 * Paging follows the total the apps report.
	 *
	 * @return void
	 */
	public function testPagingFollowsTheTotal(): void {
		$handler = $this->handler(
			static function (KlantcontactenQueryEvent $event): void {
				$event->answer(appId: 'pipelinq', results: [], count: 250);
			}
		);

		$answer = $handler->index(baseUrl: self::BASE, page: 2);

		self::assertSame(250, $answer['body']['count']);
		self::assertSame(self::BASE.'/klantcontacten?page=3', $answer['body']['next']);
		self::assertSame(self::BASE.'/klantcontacten?page=1', $answer['body']['previous']);
		self::assertSame(2, $this->asked[0]->getPage());

	}//end testPagingFollowsTheTotal()

	/**
	 * No answering app is an empty list, not an error.
	 *
	 * @return void
	 */
	public function testNoAnsweringAppIsAnEmptyList(): void {
		$answer = $this->handler(static function (): void {
		})->index(baseUrl: self::BASE, page: 0);

		self::assertSame(['count' => 0, 'next' => null, 'previous' => null, 'results' => []], $answer['body']);
		self::assertSame(1, $this->asked[0]->getPage());

	}//end testNoAnsweringAppIsAnEmptyList()

	/**
	 * One klantcontact is shown by uuid.
	 *
	 * @return void
	 */
	public function testOneKlantcontactIsShownByUuid(): void {
		$handler = $this->handler(
			static function (KlantcontactenQueryEvent $event): void {
				if ($event->getUuid() === 'abc') {
					$event->answer(appId: 'pipelinq', results: [['uuid' => 'abc', 'kanaal' => 'phone']], count: 1);
				}
			}
		);

		$answer = $handler->show(baseUrl: self::BASE, uuid: 'abc');

		self::assertSame(200, $answer['status']);
		self::assertSame('phone', $answer['body']['kanaal']);
		self::assertSame(self::BASE.'/klantcontacten/abc', $answer['body']['url']);

	}//end testOneKlantcontactIsShownByUuid()

	/**
	 * A uuid no app answers for is a 404; an answer for another uuid does not count.
	 *
	 * @return void
	 */
	public function testAnUnknownKlantcontactIsA404(): void {
		$handler = $this->handler(
			static function (KlantcontactenQueryEvent $event): void {
				$event->answer(appId: 'pipelinq', results: [['uuid' => 'other']], count: 1);
			}
		);

		self::assertSame(404, $handler->show(baseUrl: self::BASE, uuid: 'missing')['status']);
		self::assertSame(404, $handler->show(baseUrl: self::BASE, uuid: ' ')['status']);
		self::assertCount(1, $this->asked);

	}//end testAnUnknownKlantcontactIsA404()

	/**
	 * A negative total from an app counts as zero.
	 *
	 * @return void
	 */
	public function testANegativeTotalCountsAsZero(): void {
		$event = new KlantcontactenQueryEvent(page: 1, pageSize: 10);
		$event->answer(appId: 'pipelinq', results: ['x' => ['uuid' => 'a']], count: -3);

		self::assertSame(['pipelinq' => ['results' => [['uuid' => 'a']], 'count' => 0]], $event->getAnswers());

	}//end testANegativeTotalCountsAsZero()
}//end class

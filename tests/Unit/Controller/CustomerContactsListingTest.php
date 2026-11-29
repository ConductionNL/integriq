<?php

/**
 * CustomerContactsListing unit tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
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

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\CustomerContactsListing;
use OCA\Integriq\Event\CustomerContactsQueryEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The klantcontacten come from the apps that answer the query event.
 */
#[CoversClass(CustomerContactsListing::class)]
#[CoversClass(CustomerContactsQueryEvent::class)]
class CustomerContactsListingTest extends TestCase {

	private const BASE = 'https://nc.example/index.php/apps/integriq/klantinteracties/api/v1';

	/**
	 * The events the handler dispatched.
	 *
	 * @var array<int, CustomerContactsQueryEvent>
	 */
	private array $asked = [];

	/**
	 * A handler whose dispatcher lets one listener answer.
	 *
	 * @param callable(CustomerContactsQueryEvent): void $listener The answering app.
	 *
	 * @return CustomerContactsListing
	 */
	private function handler(callable $listener): CustomerContactsListing {
		$dispatcher = $this->createMock(originalClassName: IEventDispatcher::class);
		// phpcs:ignore CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- a mock's method() takes no named argument.
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			callback: function (Event $event) use ($listener): void {
				if ($event instanceof CustomerContactsQueryEvent) {
					$this->asked[] = $event;
					$listener($event);
				}
			}
		);

		return new CustomerContactsListing(dispatcher: $dispatcher);

	}//end handler()

	/**
	 * A listed klantcontact carries its self url, in the VNG envelope.
	 *
	 * @return void
	 */
	public function testAListedKlantcontactCarriesItsSelfUrl(): void {
		$handler = $this->handler(
			listener: static function (CustomerContactsQueryEvent $event): void {
				$event->answer(appId: 'pipelinq', results: [['uuid' => 'abc', 'onderwerp' => 'Vraag over afval']], count: 1);
			}
		);

		$answer = $handler->index(userId: 'anna', baseUrl: self::BASE);

		self::assertSame(expected: 200, actual: $answer['status']);
		self::assertSame(expected: 1, actual: $answer['body']['count']);
		self::assertNull(actual: $answer['body']['next']);
		self::assertNull(actual: $answer['body']['previous']);
		self::assertSame(expected: self::BASE.'/klantcontacten/abc', actual: $answer['body']['results'][0]['url']);
		self::assertSame(expected: 'Vraag over afval', actual: $answer['body']['results'][0]['onderwerp']);
		self::assertSame(expected: 1, actual: $this->asked[0]->getPage());
		self::assertSame(expected: CustomerContactsListing::PAGE_SIZE, actual: $this->asked[0]->getPageSize());
		self::assertNull(actual: $this->asked[0]->getUuid());
		self::assertSame(expected: 'anna', actual: $this->asked[0]->getUserId());

	}//end testAListedKlantcontactCarriesItsSelfUrl()

	/**
	 * Paging follows the total the apps report.
	 *
	 * @return void
	 */
	public function testPagingFollowsTheTotal(): void {
		$handler = $this->handler(
			listener: static function (CustomerContactsQueryEvent $event): void {
				$event->answer(appId: 'pipelinq', results: [], count: 250);
			}
		);

		$answer = $handler->index(userId: 'anna', baseUrl: self::BASE, page: 2);

		self::assertSame(expected: 250, actual: $answer['body']['count']);
		self::assertSame(expected: self::BASE.'/klantcontacten?page=3', actual: $answer['body']['next']);
		self::assertSame(expected: self::BASE.'/klantcontacten?page=1', actual: $answer['body']['previous']);
		self::assertSame(expected: 2, actual: $this->asked[0]->getPage());

	}//end testPagingFollowsTheTotal()

	/**
	 * No answering app is an empty list, not an error.
	 *
	 * @return void
	 */
	public function testNoAnsweringAppIsAnEmptyList(): void {
		$answer = $this->handler(listener: static function (): void {
		})->index(userId: 'anna', baseUrl: self::BASE, page: 0);

		self::assertSame(expected: ['count' => 0, 'next' => null, 'previous' => null, 'results' => []], actual: $answer['body']);
		self::assertSame(expected: 1, actual: $this->asked[0]->getPage());

	}//end testNoAnsweringAppIsAnEmptyList()

	/**
	 * One klantcontact is shown by uuid.
	 *
	 * @return void
	 */
	public function testOneKlantcontactIsShownByUuid(): void {
		$handler = $this->handler(
			listener: static function (CustomerContactsQueryEvent $event): void {
				if ($event->getUuid() === 'abc') {
					$event->answer(appId: 'pipelinq', results: [['uuid' => 'abc', 'kanaal' => 'phone']], count: 1);
				}
			}
		);

		$answer = $handler->show(userId: 'anna', baseUrl: self::BASE, uuid: 'abc');

		self::assertSame(expected: 200, actual: $answer['status']);
		self::assertSame(expected: 'phone', actual: $answer['body']['kanaal']);
		self::assertSame(expected: self::BASE.'/klantcontacten/abc', actual: $answer['body']['url']);

	}//end testOneKlantcontactIsShownByUuid()

	/**
	 * A uuid no app answers for is a 404; an answer for another uuid does not count.
	 *
	 * @return void
	 */
	public function testAnUnknownKlantcontactIsA404(): void {
		$handler = $this->handler(
			listener: static function (CustomerContactsQueryEvent $event): void {
				$event->answer(appId: 'pipelinq', results: [['uuid' => 'other']], count: 1);
			}
		);

		self::assertSame(expected: 404, actual: $handler->show(userId: 'anna', baseUrl: self::BASE, uuid: 'missing')['status']);
		self::assertSame(expected: 404, actual: $handler->show(userId: 'anna', baseUrl: self::BASE, uuid: ' ')['status']);
		self::assertCount(expectedCount: 1, haystack: $this->asked);

	}//end testAnUnknownKlantcontactIsA404()

	/**
	 * A negative total from an app counts as zero.
	 *
	 * @return void
	 */
	public function testANegativeTotalCountsAsZero(): void {
		$event = new CustomerContactsQueryEvent(userId: 'anna', page: 1, pageSize: 10);
		$event->answer(appId: 'pipelinq', results: ['x' => ['uuid' => 'a']], count: -3);

		self::assertSame(expected: ['pipelinq' => ['results' => [['uuid' => 'a']], 'count' => 0]], actual: $event->getAnswers());

	}//end testANegativeTotalCountsAsZero()
}//end class

<?php

/**
 * Every list read of EventsController hands OpenRegister a bounded page.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/events-cloudevents/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\EventsController;
use OCA\Integriq\Controller\PageWindow;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\EventServiceInterface;
use OCA\Integriq\Service\Security\EgressGuardInterface;
use OCA\Integriq\Service\Subscriptions\SubscriptionSigningPolicyInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * OpenRegister reads a limit of 0 or less as "no limit": `?limit=0` returned
 * every row the caller may see, and `?offset=-5` reached the query (#2634).
 */
#[CoversClass(\OCA\Integriq\Controller\EventsController::class)]
#[CoversClass(\OCA\Integriq\Controller\PageWindow::class)]
final class EventsControllerPageWindowTest extends TestCase {

	/** @var OrObjectService&MockObject */
	private OrObjectService $objects;

	/** @var EventServiceInterface&MockObject */
	private EventServiceInterface $events;

	/**
	 * Fresh collaborators per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(originalClassName: OrObjectService::class);
		$this->events  = $this->createMock(originalClassName: EventServiceInterface::class);
	}//end setUp()

	/**
	 * Caller paging parameters and the window OpenRegister must get.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: int, 2: int}>
	 */
	public static function windows(): array {
		return [
			'zero limit'      => [['limit' => '0'], 1, 0],
			'negative limit'  => [['limit' => '-1'], 1, 0],
			'huge limit'      => [['limit' => '100000'], PageWindow::MAX_LIMIT, 0],
			'negative offset' => [['offset' => '-5'], 50, 0],
			'in range'        => [['limit' => '20', 'offset' => '40'], 20, 40],
			'defaults'        => [[], 50, 0],
		];
	}//end windows()

	/**
	 * The list endpoints, each called on a fresh controller.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function endpoints(): array {
		return [
			'subscriptions'        => ['subscriptions'],
			'messages'             => ['messages'],
			'subscriptionMessages' => ['subscriptionMessages'],
			'deadLetterIndex'      => ['deadLetterIndex'],
		];
	}//end endpoints()

	/**
	 * Every endpoint times every window.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: int}>
	 */
	public static function cases(): array {
		$cases = [];
		foreach (self::endpoints() as $endpointName => [$endpoint]) {
			foreach (self::windows() as $windowName => [$params, $limit, $offset]) {
				$cases[$endpointName.', '.$windowName] = [$endpoint, $params, $limit, $offset];
			}
		}

		return $cases;
	}//end cases()

	/**
	 * The page handed to findAll is limit 1..MAX_PAGE_LIMIT and offset >= 0.
	 *
	 * @param string               $endpoint The controller method.
	 * @param array<string, mixed> $params   The query parameters.
	 * @param int                  $limit    The expected limit.
	 * @param int                  $offset   The expected offset.
	 *
	 *
	 * @return void
	 */
	#[DataProvider('cases')]
	public function testListReadsAreBounded(string $endpoint, array $params, int $limit, int $offset): void {
		$this->objects->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['style' => 'push'], 'sub-1'));

		$config = null;
		$this->objects->expects($this->once())
			->method('findAll')
			->willReturnCallback(
				function (array $given) use (&$config): array {
					$config = $given;
					return ['results' => []];
				}
			);

		$controller = $this->controller(params: $params);
		match ($endpoint) {
			'messages' => $controller->messages(7),
			'subscriptionMessages' => $controller->subscriptionMessages('sub-1'),
			default => $controller->$endpoint(),
		};

		$this->assertSame(expected: $limit, actual: $config['limit']);
		$this->assertSame(expected: $offset, actual: $config['offset']);
	}//end testListReadsAreBounded()

	/**
	 * A pull asks for at most MAX_PAGE_LIMIT events and at least one.
	 *
	 * @return void
	 */
	public function testPullIsBounded(): void {
		$this->objects->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['style' => 'pull'], 'sub-1'));
		$this->events->expects($this->exactly(count: 2))
			->method('pullEvents')
			->willReturnCallback(
				static function ($subscription, ?int $limit): array {
					return ['limit' => $limit];
				}
			);

		$this->assertSame(expected: ['limit' => 1], actual: $this->controller(params: ['limit' => '-3'])->pull('sub-1')->getData());
		$this->assertSame(
			expected: ['limit' => PageWindow::MAX_LIMIT],
			actual: $this->controller(params: ['limit' => '9999'])->pull('sub-1')->getData()
		);
	}//end testPullIsBounded()

	/**
	 * The controller for one request.
	 *
	 * @param array<string, mixed> $params The request parameters.
	 *
	 * @return EventsController
	 */
	private function controller(array $params): EventsController {
		$request = $this->createMock(originalClassName: IRequest::class);
		$request->method('getParams')->willReturn($params);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => ($params[$key] ?? $default)
		);
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$l = $this->createMock(originalClassName: IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new EventsController(
			appName: 'integriq',
			request: $request,
			orObjectService: $this->objects,
			eventService: $this->events,
			l: $l,
			userSession: $session,
			actionAuth: $this->createMock(originalClassName: ActionAuthServiceInterface::class),
			signingPolicy: $this->createMock(originalClassName: SubscriptionSigningPolicyInterface::class),
			egressGuard: $this->createMock(originalClassName: EgressGuardInterface::class)
		);
	}//end controller()
}//end class

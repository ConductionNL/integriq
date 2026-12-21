<?php

/**
 * Tests for SetupStatusInitialStateListener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-the-page-carries-the-setup-status-for-an-administrator
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\Controller\SetupController;
use OCA\Integriq\EventListener\SetupStatusInitialStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for SetupStatusInitialStateListener.
 */
final class SetupStatusInitialStateListenerTest extends TestCase {

	/**
	 * The document the status endpoint answers in these tests.
	 *
	 * @var array<string, mixed>
	 */
	private const STATUS = [
		'version'   => 1,
		'completed' => true,
		'datasets'  => [],
		'steps'     => ['welcome' => ['done' => true], 'demo-data' => ['done' => false], 'done' => ['done' => true]],
	];

	/**
	 * Run the listener for one page render and collect the state it provided.
	 *
	 * @param string          $app      The app whose page renders.
	 * @param bool            $loggedIn Whether the page is a logged-in one.
	 * @param bool|null       $admin    Whether the signed-in user is an admin; null for nobody signed in.
	 * @param \Throwable|null $failure  What reading the status throws, if anything.
	 *
	 * @return array<string, mixed> The provided state.
	 */
	private function provided(string $app, bool $loggedIn, ?bool $admin, ?\Throwable $failure=null): array {
		$provided     = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, mixed $data) use (&$provided): void {
				$provided[$key] = $data;
			}
		);
		$initialState->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $data) use (&$provided): void {
				$provided[$key] = $data();
			}
		);

		$response = $this->createMock(TemplateResponse::class);
		$response->method('getApp')->willReturn($app);
		$response->method('getTemplateName')->willReturn('index');
		$event = $this->createMock(BeforeTemplateRenderedEvent::class);
		$event->method('isLoggedIn')->willReturn($loggedIn);
		$event->method('getResponse')->willReturn($response);

		$session = $this->createMock(IUserSession::class);
		$user    = null;
		if ($admin !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('beheerder');
		}

		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $uid): bool => $uid === 'beheerder' && $admin === true);

		$controller = $this->createMock(SetupController::class);
		if ($failure !== null) {
			$controller->method('status')->willThrowException($failure);
		} else {
			$controller->method('status')->willReturn(new JSONResponse(self::STATUS));
		}

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				SetupController::class => $controller,
				LoggerInterface::class => $this->createMock(LoggerInterface::class),
			}
		);

		(new SetupStatusInitialStateListener($session, $groups, $initialState, $container))->handle($event);
		return $provided;
	}//end provided()

	/**
	 * An administrator's integriq page carries exactly the status document.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-an-administrators-page-carries-the-status
	 */
	public function testAnAdministratorsPageCarriesTheStatus(): void {
		$this->assertSame(
			['setup_status' => self::STATUS],
			$this->provided(app: 'integriq', loggedIn: true, admin: true)
		);
	}//end testAnAdministratorsPageCarriesTheStatus()

	/**
	 * A user who is not an administrator gets nothing, so the endpoint's own check applies.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-a-users-page-carries-no-status
	 */
	public function testAUsersPageCarriesNoStatus(): void {
		$this->assertSame([], $this->provided(app: 'integriq', loggedIn: true, admin: false));
		$this->assertSame([], $this->provided(app: 'integriq', loggedIn: true, admin: null));
	}//end testAUsersPageCarriesNoStatus()

	/**
	 * Another app's page, a public page and an unrelated event get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$this->assertSame([], $this->provided(app: 'files', loggedIn: true, admin: true));
		$this->assertSame([], $this->provided(app: 'integriq', loggedIn: false, admin: true));

		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideInitialState');
		(new SetupStatusInitialStateListener(
			$this->createMock(IUserSession::class),
			$this->createMock(IGroupManager::class),
			$initialState,
			$this->createMock(ContainerInterface::class)
		))->handle(new Event());
	}//end testOtherPagesGetNothing()

	/**
	 * A status that cannot be read carries nothing, so the shell asks the endpoint.
	 *
	 * @return void
	 */
	public function testAFailedReadCarriesNothing(): void {
		$this->assertSame([], $this->provided(app: 'integriq', loggedIn: true, admin: true, failure: new \RuntimeException('down')));
	}//end testAFailedReadCarriesNothing()
}//end class

<?php

/**
 * Integriq Setup Status Initial State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Hands an administrator's integriq SPA page the setup status the shell
 * reads on every page, so that page's boot burst loses one request.
 *
 * @category Listener
 * @package  OCA\Integriq\EventListener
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

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Controller\SetupController;
use OCA\Integriq\Kernel\AppIdentity;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Puts SetupController::status() into integriq's page as `setup_status`, for an administrator only.
 *
 * The shell (nextcloud-vue's useSetupStatus) reads `setup_status` before it asks
 * `GET /api/setup/status`; carried here, an administrator's page load no
 * longer waits on that request (humaniq's SetupStatusInitialStateListener
 * is the same pattern).
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/first-time-setup/spec.md#requirement-the-page-carries-the-setup-status-for-an-administrator
 */
class SetupStatusInitialStateListener implements IEventListener {

	/**
	 * The initial state key nextcloud-vue's useSetupStatus reads.
	 *
	 * @var string
	 */
	public const STATE_KEY = 'setup_status';

	/**
	 * Constructor.
	 *
	 * The event fires for every app's pages, so SetupController (which reaches
	 * the demo data service) is resolved from the container only for an
	 * administrator's integriq page.
	 *
	 * @param IUserSession       $userSession  The caller.
	 * @param IGroupManager      $groupManager Tells whether the caller is an administrator.
	 * @param IInitialState      $initialState integriq's initial state.
	 * @param ContainerInterface $container    Resolves SetupController and the logger only when needed.
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly IInitialState $initialState,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()

	/**
	 * Carry the setup status in integriq's page for an administrator.
	 *
	 * The document is exactly the one SetupController::status() answers, so
	 * nobody reads more than the endpoint gives them. Everyone else gets
	 * nothing carried and the shell asks the endpoint as before, which applies
	 * its own access check. A failure carries nothing.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#requirement-the-page-carries-the-setup-status-for-an-administrator
	 */
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== 'index') {
			return;
		}

		$user = $this->userSession->getUser();
		if ($user === null || $this->groupManager->isAdmin($user->getUID()) === false) {
			return;
		}

		$status = $this->status();
		if ($status !== null) {
			$this->initialState->provideInitialState(self::STATE_KEY, $status);
		}
	}//end handle()

	/**
	 * The document SetupController::status() answers, or null when it cannot be read.
	 *
	 * @return array<string, mixed>|null The status document, or null.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#requirement-the-page-carries-the-setup-status-for-an-administrator
	 */
	private function status(): ?array {
		try {
			$status = $this->container->get(SetupController::class)->status()->getData();
		} catch (\Throwable $e) {
			// Not an authorization decision: the shell asks the endpoint itself.
			$this->container->get(LoggerInterface::class)->debug(
				'integriq: setup status not carried; the shell asks the endpoint.',
				['exceptionClass' => $e::class]
			);
			return null;
		}

		if (is_array($status) === false) {
			return null;
		}

		return $status;
	}//end status()
}//end class

<?php

/**
 * Integriq ScriptRuntimeStateListener
 *
 * Tells the rule editor whether OpenRegister's `flow-code-runner` app is there
 * to run a `script` rule, as the lazy initial state `script_runtime`. Without
 * it the editor does not offer the type (sandboxed-tenant-scripts, REQ-GTP-006).
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/sandboxed-tenant-scripts/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\Script\ScriptRule;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Provides `script_runtime` to integriq's own page.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/sandboxed-tenant-scripts/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 */
class ScriptRuntimeStateListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param IInitialState $initialState The page's initial state.
	 * @param ScriptRule    $scriptRule   Knows whether the runner is there.
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly ScriptRule $scriptRule,
	) {
	}//end __construct()

	/**
	 * Provide `script_runtime` on integriq's index page for a signed-in user.
	 *
	 * @param Event $event The before-template-rendered event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sandboxed-tenant-scripts/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
	 */
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== 'index') {
			return;
		}

		$this->initialState->provideLazyInitialState('script_runtime', fn (): bool => $this->scriptRule->isAvailable());
	}//end handle()
}//end class

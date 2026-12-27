<?php

/**
 * Integriq SignedInIndexPage
 *
 * Whether a page render is Integriq's own index page for a signed-in user,
 * the one page whose initial state the SPA reads.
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
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;

/**
 * Recognises Integriq's index page rendered for a signed-in user.
 */
final class SignedInIndexPage {

	/**
	 * Whether the event renders Integriq's index template for a signed-in user.
	 *
	 * @param Event $event The event.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
	 */
	public static function matches(Event $event): bool {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return false;
		}

		$response = $event->getResponse();
		return ($response->getApp() === AppIdentity::APP_ID && $response->getTemplateName() === 'index');
	}//end matches()
}//end class

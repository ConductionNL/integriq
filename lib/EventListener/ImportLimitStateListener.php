<?php

/**
 * Integriq ImportLimitStateListener
 *
 * Tells the import screen how large a request this server accepts, as the
 * lazy initial state `import_post_limit` in bytes (0 when PHP names no limit),
 * so a joined package folder too large to post is refused before it is sent.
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
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Provides the request size limit to Integriq's index page.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
 * @template-implements IEventListener<Event>
 */
class ImportLimitStateListener implements IEventListener {

	/**
	 * Bytes per unit of a php.ini size suffix.
	 */
	private const UNITS = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];

	/**
	 * Constructor.
	 *
	 * @param IInitialState $initialState The page's initial state.
	 */
	public function __construct(
		private readonly IInitialState $initialState,
	) {
	}//end __construct()

	/**
	 * Provide `import_post_limit` on Integriq's index page for a signed-in user.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
	 */
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== 'index') {
			return;
		}

		$this->initialState->provideLazyInitialState('import_post_limit', static fn (): int => self::bytes(value: (string) ini_get('post_max_size')));
	}//end handle()

	/**
	 * A php.ini size ("8M", "512K", "1G", "1048576") in bytes; 0 for no limit or an unreadable value.
	 *
	 * @param string $value The ini value.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
	 */
	public static function bytes(string $value): int {
		$value = strtolower(trim($value));
		if (preg_match('/^(\d+)([kmg]?)$/', $value, $match) !== 1) {
			return 0;
		}

		return ((int) $match[1] * (self::UNITS[$match[2]] ?? 1));
	}//end bytes()
}//end class

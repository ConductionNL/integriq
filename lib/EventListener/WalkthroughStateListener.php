<?php

/**
 * Integriq Walkthrough State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Hands the integriq SPA page the two walkthrough preferences the shell
 * reads on every page, so that page's boot burst loses two requests.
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
 * @spec openspec/specs/preferences-api/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Provides `walkthrough_preferences` when the integriq SPA page renders for a signed-in user.
 *
 * The CnAppRoot of nextcloud-vue reads `walkthrough_preferences` (`{seen,
 * progress}`, each the stored value or null) before it asks `GET
 * /api/preferences/{key}` for them; carried here, those two requests leave
 * every page's boot burst (filinq#2644, learniq#3047). That endpoint is
 * OpenRegister's AppHost GenericPreferencesController: it keeps a preference
 * as the user value `pref_` plus the key in lower case with only a-z, 0-9
 * and `-` kept, and this listener reads that same value.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/preferences-api/spec.md
 */
class WalkthroughStateListener implements IEventListener {

	/**
	 * The walkthrough's `completionConfigKey` in `src/manifest.json`; its progress is this key plus `-progress`.
	 *
	 * @var string
	 */
	public const WALKTHROUGH_KEY = 'walkthrough_seen_version';

	/**
	 * Constructor.
	 *
	 * @param IInitialState $initialState The initial state of the page.
	 * @param IConfig       $config       Holds the per-user preferences.
	 * @param IUserSession  $userSession  Names the caller.
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IConfig $config,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Provide the preferences, lazily, on the integriq SPA page of a signed-in user only.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/preferences-api/spec.md
	 */
	public function handle(Event $event): void {
		if (($event instanceof BeforeTemplateRenderedEvent) === false || $event->isLoggedIn() === false) {
			return;
		}

		$response = $event->getResponse();
		if ($response->getApp() !== AppIdentity::APP_ID || $response->getTemplateName() !== 'index') {
			return;
		}

		$this->initialState->provideLazyInitialState('walkthrough_preferences', fn (): ?array => $this->preferences());
		$this->initialState->provideLazyInitialState('user_preferences', fn (): ?array => $this->userPreferences());
	}//end handle()

	/**
	 * Every preference the signed-in user stored, in the shape nextcloud-vue reads from the page, or null.
	 *
	 * `{values: {<stored key>: <value>}}`, each key as `GET /api/preferences/{key}`
	 * stores it (`pref_` stripped); a key never set is absent, which reads as
	 * `{value: null}`. `values` is always a JSON object, an empty one too, since
	 * the library answers only from a carried object (saved views, list columns).
	 *
	 * @return array{values: object}|null The carried preferences, or null with no user.
	 *
	 * @spec openspec/specs/preferences-api/spec.md
	 */
	public function userPreferences(): ?array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		$values = [];
		foreach ($this->config->getUserKeys(userId: $user->getUID(), appName: AppIdentity::APP_ID) as $stored) {
			if (str_starts_with($stored, 'pref_') === false) {
				continue;
			}

			$key   = substr($stored, offset: 5);
			$value = $this->config->getUserValue(
				userId: $user->getUID(),
				appName: AppIdentity::APP_ID,
				key: $stored,
				default: ''
			);
			if ($key !== '' && $value !== '') {
				$values[$key] = $value;
			}
		}

		return ['values' => (object) $values];
	}//end userPreferences()

	/**
	 * The two stored walkthrough preferences, `{seen, progress}`, or null with no user.
	 *
	 * @return array{seen: string|null, progress: string|null}|null The preferences, or null.
	 *
	 * @spec openspec/specs/preferences-api/spec.md
	 */
	public function preferences(): ?array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		$read = function (string $key) use ($user): ?string {
			$stored = substr((string) preg_replace(pattern: '/[^a-z0-9-]/', replacement: '', subject: strtolower($key)), offset: 0, length: 64);
			$value  = $this->config->getUserValue(
				userId: $user->getUID(),
				appName: AppIdentity::APP_ID,
				key: 'pref_'.$stored,
				default: ''
			);
			if ($value === '') {
				return null;
			}

			return $value;
		};

		return [
			'seen'     => $read(self::WALKTHROUGH_KEY),
			'progress' => $read(self::WALKTHROUGH_KEY.'-progress'),
		];
	}//end preferences()
}//end class

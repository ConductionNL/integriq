<?php

/**
 * Tests for WalkthroughStateListener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\WalkthroughStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Tests for WalkthroughStateListener.
 */
final class WalkthroughStateListenerTest extends TestCase {

	/**
	 * A config holding these stored values, keyed as the AppHost preferences endpoint stores them.
	 *
	 * @param array<string, string> $stored Stored value per key.
	 *
	 * @return IConfig The config.
	 */
	private function config(array $stored): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key, mixed $default=''): string => ($app === 'integriq' && $uid === 'redacteur') ? ($stored[$key] ?? '') : ''
		);
		$config->method('getUserKeys')->willReturnCallback(
			static fn (string $uid, string $app): array => ($app === 'integriq' && $uid === 'redacteur') ? array_keys($stored) : []
		);
		return $config;
	}//end config()

	/**
	 * A session for this user, or none.
	 *
	 * @param bool $signedIn Whether someone is signed in.
	 *
	 * @return IUserSession The session.
	 */
	private function session(bool $signedIn): IUserSession {
		$session = $this->createMock(IUserSession::class);
		if ($signedIn === false) {
			$session->method('getUser')->willReturn(null);
			return $session;
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('redacteur');
		$session->method('getUser')->willReturn($user);
		return $session;
	}//end session()

	/**
	 * Run the listener for one page render and collect the lazy state it provided, resolved.
	 *
	 * @param string $app      The app whose page renders.
	 * @param bool   $loggedIn Whether the page is a logged-in one.
	 * @param array<string, string> $stored Stored preference values.
	 *
	 * @return array<string, mixed> The provided state.
	 */
	private function provided(string $app, bool $loggedIn, array $stored): array {
		$provided     = [];
		$initialState = $this->createMock(IInitialState::class);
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

		(new WalkthroughStateListener($initialState, $this->config($stored), $this->session(signedIn: true)))->handle($event);
		return $provided;
	}//end provided()

	/**
	 * integriq's page carries both preferences; unset is null.
	 *
	 * @return void
	 */
	public function testTheSpaPageCarriesThePreferences(): void {
		$this->assertEquals(
			[
				'walkthrough_preferences' => ['seen' => '2', 'progress' => null],
				'user_preferences'        => ['values' => (object) ['walkthroughseenversion' => '2']],
			],
			$this->provided(app: 'integriq', loggedIn: true, stored: ['pref_walkthroughseenversion' => '2'])
		);
	}//end testTheSpaPageCarriesThePreferences()

	/**
	 * Another app's page and a public page get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$this->assertSame([], $this->provided(app: 'files', loggedIn: true, stored: []));
		$this->assertSame([], $this->provided(app: 'integriq', loggedIn: false, stored: []));
	}//end testOtherPagesGetNothing()

	/**
	 * An unrelated event is ignored.
	 *
	 * @return void
	 */
	public function testAnotherEventIsIgnored(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideLazyInitialState');
		(new WalkthroughStateListener($initialState, $this->config([]), $this->session(signedIn: true)))->handle(new Event());
	}//end testAnotherEventIsIgnored()

	/**
	 * With nobody signed in the page carries nothing, so the shell asks as before.
	 *
	 * @return void
	 */
	public function testNoUserCarriesNothing(): void {
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config([]), $this->session(signedIn: false));
		$this->assertNull($listener->preferences());
	}//end testNoUserCarriesNothing()

	/**
	 * The values are read under the AppHost preferences endpoint's stored key spelling.
	 *
	 * @return void
	 */
	public function testTheValuesAreReadUnderTheEndpointsStoredKeys(): void {
		$stored   = ['pref_walkthroughseenversion' => '1', 'pref_walkthroughseenversion-progress' => '{"tour":"main","step":4}'];
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config($stored), $this->session(signedIn: true));
		$this->assertSame(['seen' => '1', 'progress' => '{"tour":"main","step":4}'], $listener->preferences());
	}//end testTheValuesAreReadUnderTheEndpointsStoredKeys()

	/**
	 * Every stored preference travels as user_preferences, the saved-view menu and list columns included.
	 *
	 * @spec openspec/specs/preferences-api/spec.md#scenario-stored-preferences-travel-with-the-page
	 *
	 * @return void
	 */
	public function testEveryStoredPreferenceTravelsAsUserPreferences(): void {
		$stored   = [
			'pref_cnsavedviewmenu' => '{"views":[]}',
			'pref_columnscontacts' => '["name"]',
			'pref_emptyone'        => '',
			'unrelated'            => 'x',
		];
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config($stored), $this->session(signedIn: true));
		$this->assertEquals(
			['values' => (object) ['cnsavedviewmenu' => '{"views":[]}', 'columnscontacts' => '["name"]']],
			$listener->userPreferences()
		);
	}//end testEveryStoredPreferenceTravelsAsUserPreferences()

	/**
	 * A user with nothing stored still carries a JSON object, since the library answers only from an object.
	 *
	 * @return void
	 */
	public function testNothingStoredCarriesAnEmptyObject(): void {
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config([]), $this->session(signedIn: true));
		$this->assertSame('{}', json_encode($listener->userPreferences()['values']));
	}//end testNothingStoredCarriesAnEmptyObject()

	/**
	 * With nobody signed in no preferences are carried.
	 *
	 * @spec openspec/specs/preferences-api/spec.md#scenario-nobody-signed-in
	 *
	 * @return void
	 */
	public function testNoUserCarriesNoUserPreferences(): void {
		$listener = new WalkthroughStateListener($this->createMock(IInitialState::class), $this->config([]), $this->session(signedIn: false));
		$this->assertNull($listener->userPreferences());
	}//end testNoUserCarriesNoUserPreferences()

	/**
	 * Only the SPA index render carries them.
	 *
	 * @return void
	 */
	public function testAnotherTemplateGetsNothing(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideLazyInitialState');
		$response = $this->createMock(TemplateResponse::class);
		$response->method('getApp')->willReturn('integriq');
		$response->method('getTemplateName')->willReturn('public');
		$event = $this->createMock(BeforeTemplateRenderedEvent::class);
		$event->method('isLoggedIn')->willReturn(true);
		$event->method('getResponse')->willReturn($response);
		(new WalkthroughStateListener($initialState, $this->config([]), $this->session(signedIn: true)))->handle($event);
	}//end testAnotherTemplateGetsNothing()

	/**
	 * The key is the manifest's walkthrough completion key.
	 *
	 * @return void
	 */
	public function testTheKeyIsTheManifestsCompletionKey(): void {
		$manifest = json_decode((string)file_get_contents(__DIR__.'/../../../src/manifest.json'), true);
		$this->assertSame($manifest['walkthrough']['completionConfigKey'], WalkthroughStateListener::WALKTHROUGH_KEY);
	}//end testTheKeyIsTheManifestsCompletionKey()
}//end class

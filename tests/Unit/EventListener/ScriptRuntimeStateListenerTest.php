<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ScriptRuntimeStateListener;
use OCA\Integriq\Service\Script\ScriptRule;
use OCA\Integriq\Service\Script\ScriptRunnerInterface;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The index page learns whether the script runner is there.
 */
#[CoversClass(\OCA\Integriq\EventListener\ScriptRuntimeStateListener::class)]
class ScriptRuntimeStateListenerTest extends TestCase {

	/**
	 * The listener over a runner that answers $available.
	 *
	 * @param IInitialState $state     The initial state double.
	 * @param bool          $available Whether the runner answers.
	 *
	 * @return ScriptRuntimeStateListener
	 */
	private function listener(IInitialState $state, bool $available=true): ScriptRuntimeStateListener {
		$runner = $this->createMock(ScriptRunnerInterface::class);
		$runner->method('isAvailable')->willReturn($available);
		return new ScriptRuntimeStateListener(initialState: $state, scriptRule: new ScriptRule($runner));
	}//end listener()

	/**
	 * Integriq's index page for a signed-in user gets a lazy script_runtime flag from the runner.
	 *
	 * @return void
	 */
	public function testTheIndexPageGetsTheRunnerState(): void {
		$provided = [];
		$state = $this->createMock(IInitialState::class);
		$state->expects($this->once())->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $value) use (&$provided): void {
				$provided[$key] = $value;
			}
		);

		$this->listener($state, false)->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('integriq', 'index')));

		$this->assertSame(['script_runtime'], array_keys($provided));
		$this->assertFalse($provided['script_runtime']());
	}//end testTheIndexPageGetsTheRunnerState()

	/**
	 * Anonymous pages, other apps, other templates and other events get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$state = $this->createMock(IInitialState::class);
		$state->expects($this->never())->method('provideLazyInitialState');
		$listener = $this->listener($state);

		$listener->handle(new BeforeTemplateRenderedEvent(false, new TemplateResponse('integriq', 'index')));
		$listener->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('files', 'index')));
		$listener->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('integriq', 'public')));
		$listener->handle(new Event());
	}//end testOtherPagesGetNothing()
}//end class

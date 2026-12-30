<?php

/**
 * Tests for ImportLimitStateListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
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

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ImportLimitStateListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\EventListener\ImportLimitStateListener::class)]
class ImportLimitStateListenerTest extends TestCase {

	/**
	 * Integriq's index page for a signed-in user gets the request limit in bytes.
	 *
	 * @return void
	 */
	public function testTheIndexPageGetsTheRequestLimit(): void {
		$provided = [];
		$state    = $this->createMock(originalClassName: IInitialState::class);
		$state->expects($this->once())->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $value) use (&$provided): void {
				$provided[$key] = $value;
			}
		);

		(new ImportLimitStateListener(initialState: $state))->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('integriq', 'index')));

		$this->assertSame(expected: ['import_post_limit'], actual: array_keys($provided));
		$this->assertSame(expected: ImportLimitStateListener::bytes(value: (string) ini_get('post_max_size')), actual: $provided['import_post_limit']());
	}//end testTheIndexPageGetsTheRequestLimit()

	/**
	 * Anonymous pages and other apps' pages get nothing.
	 *
	 * @return void
	 */
	public function testOtherPagesGetNothing(): void {
		$state = $this->createMock(originalClassName: IInitialState::class);
		$state->expects($this->never())->method('provideLazyInitialState');
		$listener = new ImportLimitStateListener(initialState: $state);

		$listener->handle(new BeforeTemplateRenderedEvent(false, new TemplateResponse('integriq', 'index')));
		$listener->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('files', 'index')));
		$listener->handle(new BeforeTemplateRenderedEvent(true, new TemplateResponse('integriq', 'other')));
	}//end testOtherPagesGetNothing()

	/**
	 * A php.ini size reads in bytes; no limit or an unreadable value reads as 0.
	 *
	 * @return void
	 */
	public function testIniSizesReadInBytes(): void {
		$this->assertSame(expected: 8388608, actual: ImportLimitStateListener::bytes(value: '8M'));
		$this->assertSame(expected: 524288, actual: ImportLimitStateListener::bytes(value: '512k'));
		$this->assertSame(expected: 1073741824, actual: ImportLimitStateListener::bytes(value: ' 1G '));
		$this->assertSame(expected: 1048576, actual: ImportLimitStateListener::bytes(value: '1048576'));
		$this->assertSame(expected: 0, actual: ImportLimitStateListener::bytes(value: '0'));
		$this->assertSame(expected: 0, actual: ImportLimitStateListener::bytes(value: ''));
		$this->assertSame(expected: 0, actual: ImportLimitStateListener::bytes(value: '-1'));
		$this->assertSame(expected: 0, actual: ImportLimitStateListener::bytes(value: '8 MB'));
	}//end testIniSizesReadInBytes()
}//end class

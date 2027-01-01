<?php

/**
 * Tests for SignedInIndexPage.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\SignedInIndexPage;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\EventListener\SignedInIndexPage::class)]
class SignedInIndexPageTest extends TestCase {

	/**
	 * Only Integriq's index template for a signed-in user matches.
	 *
	 * @return void
	 */
	public function testOnlyIntegriqsSignedInIndexPageMatches(): void {
		$page = new SignedInIndexPage();
		$this->assertTrue(condition: $page->matches(event: new BeforeTemplateRenderedEvent(true, new TemplateResponse('integriq', 'index'))));
		$this->assertFalse(condition: $page->matches(event: new BeforeTemplateRenderedEvent(false, new TemplateResponse('integriq', 'index'))));
		$this->assertFalse(condition: $page->matches(event: new BeforeTemplateRenderedEvent(true, new TemplateResponse('files', 'index'))));
		$this->assertFalse(condition: $page->matches(event: new BeforeTemplateRenderedEvent(true, new TemplateResponse('integriq', 'other'))));
		$this->assertFalse(condition: $page->matches(event: new Event()));
	}//end testOnlyIntegriqsSignedInIndexPageMatches()
}//end class

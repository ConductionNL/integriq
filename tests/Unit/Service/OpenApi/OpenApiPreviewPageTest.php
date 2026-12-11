<?php

/**
 * Unit tests for OpenApiPreviewPage.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenApi
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenApi;

use OCA\Integriq\Service\OpenApi\OpenApiPreviewPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The preview page defaults to everything from the start.
 */
#[CoversClass(OpenApiPreviewPage::class)]
final class OpenApiPreviewPageTest extends TestCase {

	/**
	 * Defaults and explicit values.
	 *
	 * @return void
	 */
	public function testDefaultsAndValues(): void {
		$page = new OpenApiPreviewPage();
		$this->assertSame(0, $page->offset);
		$this->assertNull($page->limit);

		$page = new OpenApiPreviewPage(offset: 20, limit: 10);
		$this->assertSame(20, $page->offset);
		$this->assertSame(10, $page->limit);
	}//end testDefaultsAndValues()
}//end class

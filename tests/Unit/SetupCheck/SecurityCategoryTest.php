<?php

/**
 * Unit tests for SecurityCategory
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\SetupCheck
 *
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\SetupCheck;

use OCA\Integriq\SetupCheck\SecurityCategory;
use PHPUnit\Framework\TestCase;

/**
 * The category every integriq setup check reports under.
 */
class SecurityCategoryTest extends TestCase {

	public function testACheckUsingTheTraitReportsTheSecurityCategory(): void {
		$check = new class {
			use SecurityCategory;
		};

		$this->assertSame('security', $check->getCategory());
	}
}

<?php

/**
 * The effective promotion_audit schema is protected exactly like call_log.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#scenario-promotion_audit-objects-cannot-be-edited-or-deleted-after-creation
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Tests\Helpers\RegisterSchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * OpenRegister refuses an update or delete of an appendOnly/immutable schema's
 * objects; promotion_audit must carry the same flags as call_log and job_log.
 */
class PromotionAuditIsAppendOnlyTest extends TestCase {

	/**
	 * After every register.d fragment is merged, promotion_audit is appendOnly
	 * and immutable, as call_log and job_log are.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/environments-and-promotion/spec.md#scenario-promotion-audit-objects-cannot-be-edited-or-deleted-after-creation
	 */
	public function testThePromotionAuditIsProtectedLikeTheCallLog(): void {
		$schemas = RegisterSchemaValidator::descriptor()['components']['schemas'];

		foreach (['promotion_audit', 'call_log', 'job_log'] as $slug) {
			$this->assertArrayHasKey($slug, $schemas);
			$this->assertTrue(($schemas[$slug]['appendOnly'] ?? false), $slug . ' must be appendOnly');
			$this->assertTrue(($schemas[$slug]['immutable'] ?? false), $slug . ' must be immutable');
		}

	}//end testThePromotionAuditIsProtectedLikeTheCallLog()
}//end class

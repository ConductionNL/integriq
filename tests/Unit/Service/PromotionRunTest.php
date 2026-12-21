<?php

/**
 * Unit tests for PromotionRun: the state of one configuration promotion.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTime;
use OCA\Integriq\Service\PromotionRun;
use PHPUnit\Framework\TestCase;

/**
 * Identity, defaults and the start time.
 */
class PromotionRunTest extends TestCase {

	public function testARunStartsNowFromLocalWithNothingRebound(): void {
		$before = new DateTime();
		$run = new PromotionRun(configurationId: 'cfg-1', targetEnvironmentSlug: 'production');
		$after = new DateTime();
		$this->assertSame('cfg-1', $run->configurationId);
		$this->assertSame('production', $run->targetEnvironmentSlug);
		$this->assertSame('local', $run->fromEnvironmentSlug);
		$this->assertSame([], $run->credentialBindings);
		$this->assertSame(0, $run->rebindCount);
		$this->assertFalse($run->overrideFailingTests);
		$this->assertSame(0, $run->failedTestCount);
		$this->assertNull($run->callLogId);
		$this->assertGreaterThanOrEqual($before->getTimestamp(), $run->startedAt->getTimestamp());
		$this->assertLessThanOrEqual($after->getTimestamp(), $run->startedAt->getTimestamp());

	}//end testARunStartsNowFromLocalWithNothingRebound()
}//end class

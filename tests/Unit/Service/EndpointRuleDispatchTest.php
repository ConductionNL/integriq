<?php

/**
 * Unit tests for EndpointRuleDispatch's required accessors.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\EndpointRuleDispatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TypeError;

/**
 * A rule type that needs an object id or a flow token refuses a dispatch without one.
 */
#[CoversClass(EndpointRuleDispatch::class)]
final class EndpointRuleDispatchTest extends TestCase {

	public function testAnObjectIdIsAnsweredWhenSet(): void {
		$dispatch = new EndpointRuleDispatch();
		$dispatch->objectId = 'obj-1';

		self::assertSame('obj-1', $dispatch->requiredObjectId());
	}//end testAnObjectIdIsAnsweredWhenSet()

	public function testAMissingObjectIdIsRefused(): void {
		$this->expectException(TypeError::class);
		$this->expectExceptionMessage('needs an object id');

		(new EndpointRuleDispatch())->requiredObjectId();
	}//end testAMissingObjectIdIsRefused()

	public function testAMissingFlowTokenIsRefused(): void {
		$this->expectException(TypeError::class);
		$this->expectExceptionMessage('needs a flow token');

		(new EndpointRuleDispatch())->requiredFlowToken();
	}//end testAMissingFlowTokenIsRefused()

	public function testAFlowTokenIsAnsweredWhenSet(): void {
		$token = (new \ReflectionClass(FlowToken::class))->newInstanceWithoutConstructor();
		$dispatch = new EndpointRuleDispatch();
		$dispatch->flowToken = $token;

		self::assertSame($token, $dispatch->requiredFlowToken());
	}//end testAFlowTokenIsAnsweredWhenSet()
}//end class

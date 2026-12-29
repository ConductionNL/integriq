<?php

/**
 * Tail coverage tests for LtiKeyService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Lti
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Lti;

use OCA\Integriq\Service\Lti\LtiKeyService;
use OCA\Integriq\Tests\Unit\Service\Lti\Support\AesTestCrypto;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;

/**
 * Covers the unknown-status guard of the status transition.
 */
#[CoversClass(\OCA\Integriq\Service\Lti\LtiKeyService::class)]
final class LtiKeyServiceTail2Test extends TestCase {

	/**
	 * An unknown status is refused before any registration lookup.
	 *
	 * @return void
	 */
	public function testUnknownStatusIsRefusedBeforeLookup(): void {
		$objectService = $this->createMock(ObjectService::class);
		$objectService->expects($this->never())->method('find');
		$objectService->expects($this->never())->method('findAll');
		$objectService->expects($this->never())->method('saveObject');
		$service = new LtiKeyService($objectService, new NullLogger(), new AesTestCrypto());

		$this->expectException(BadRequestException::class);
		$this->expectExceptionMessage('Unknown LTI registration status: retired');

		(new ReflectionMethod(LtiKeyService::class, 'transitionStatus'))->invoke($service, 'lti_tool', 'tool-1', 'retired');
	}//end testUnknownStatusIsRefusedBeforeLookup()
}//end class

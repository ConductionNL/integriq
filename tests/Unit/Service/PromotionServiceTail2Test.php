<?php

/**
 * Tail coverage tests for PromotionService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/environments-and-promotion/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ConfigurationService;
use OCA\Integriq\Service\EnvironmentService;
use OCA\Integriq\Service\PromotionService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers the missing-sourceRef rejection, a non-array sources component and
 * a CallLog whose response body is already decoded.
 */
#[CoversClass(\OCA\Integriq\Service\PromotionService::class)]
class PromotionServiceTail2Test extends TestCase {

	/**
	 * @var EnvironmentService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $environmentService;

	/**
	 * @var ConfigurationService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $configurationService;

	/**
	 * @var CallService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $callService;

	private PromotionService $service;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->configurationService = $this->createMock(ConfigurationService::class);
		$this->environmentService = $this->createMock(EnvironmentService::class);
		$this->callService = $this->createMock(CallService::class);

		$this->service = new PromotionService(
			$this->configurationService,
			$this->environmentService,
			$this->callService,
			ObjectServiceMockBuilder::make($this),
		);
	}//end setUp()

	/**
	 * An environment without a sourceRef is rejected before resolveSource runs.
	 *
	 * @return void
	 */
	public function testResolveTargetSourceThrowsWhenSourceRefMissing(): void {
		$environment = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'acceptance', 'sourceRef' => ''], 'env-uuid');
		$this->environmentService->method('findBySlug')->willReturn($environment);
		$this->environmentService->expects($this->never())->method('resolveSource');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Environment 'acceptance' has no sourceRef configured.");

		$this->service->resolveTargetSource('acceptance');
	}//end testResolveTargetSourceThrowsWhenSourceRefMissing()

	/**
	 * A sources component that is not an array yields no placeholders.
	 *
	 * @return void
	 */
	public function testScanCredentialRefsIgnoresNonArraySourcesComponent(): void {
		$this->assertSame([], $this->service->scanCredentialRefs(['components' => ['sources' => 'not-an-array']]));
	}//end testScanCredentialRefsIgnoresNonArraySourcesComponent()

	/**
	 * A CallLog whose response body is already an array is used as-is.
	 *
	 * @return void
	 */
	public function testPreviewAcceptsAlreadyDecodedResponseBody(): void {
		$environment = ObjectServiceMockBuilder::objectEntity($this, ['slug' => 'acceptance', 'sourceRef' => 'source-uuid'], 'env-uuid');
		$source = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'Acceptance API'], 'source-uuid');
		$this->environmentService->method('findBySlug')->willReturn($environment);
		$this->environmentService->method('resolveSource')->willReturn($source);
		$this->configurationService->method('exportConfiguration')->willReturn(['components' => []]);

		$body = ['creates' => [['type' => 'source', 'slug' => 'x']], 'updates' => []];
		$callLog = ObjectServiceMockBuilder::objectEntity($this, ['statusCode' => 201, 'response' => ['body' => $body]], 'calllog-1');
		$this->callService->method('call')->willReturn($callLog);

		$preview = $this->service->preview('cfg-1', 'acceptance', []);

		$this->assertSame($body['creates'], $preview['creates']);
		$this->assertSame([], $preview['updates']);
		$this->assertSame([], $preview['credentialRefsNeedingRebind']);
	}//end testPreviewAcceptsAlreadyDecodedResponseBody()
}//end class

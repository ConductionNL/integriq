<?php

/**
 * The call sandbox allows every authentication function a source may call.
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
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Twig\Loader\ArrayLoader;

/**
 * A source's configuration is rendered in the call sandbox, so every token
 * function AuthenticationExtension registers must be allowed there.
 */
class CallServiceAuthenticationFunctionsTest extends TestCase {

	/**
	 * A header calling signedJwtExchangeToken renders with the exchanged token.
	 *
	 * @return void
	 */
	public function testASignedJwtExchangeTokenHeaderRenders(): void {
		$authentication = ['method' => 'signed_jwt_exchange'];
		$authService    = $this->createMock(AuthenticationService::class);
		$authService->expects($this->once())
			->method('fetchSignedJwtExchangeToken')
			->with($authentication)
			->willReturn('synthetic-installation-token');

		$rendered = $this->renderConfiguration(
			authService: $authService,
			sourceData: ['configuration' => ['authentication' => $authentication]]
		);

		$this->assertSame(
			expected: ['headers' => ['Authorization' => 'Bearer synthetic-installation-token']],
			actual: $rendered
		);

	}//end testASignedJwtExchangeTokenHeaderRenders()

	/**
	 * Render the github-app header shape through CallService's private renderer.
	 *
	 * @param AuthenticationService $authService The authentication service behind the runtime.
	 * @param array                 $sourceData  The source the template sees.
	 *
	 * @return array The rendered configuration.
	 */
	private function renderConfiguration(AuthenticationService $authService, array $sourceData): array {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$service = new CallService(
			ObjectServiceMockBuilder::make($this),
			new ArrayLoader([]),
			$authService,
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$this->createMock(BrokeredCallService::class),
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);

		$method = new ReflectionMethod(CallService::class, 'renderConfiguration');

		return $method->invoke(
			$service,
			['headers' => ['Authorization' => 'Bearer {{ signedJwtExchangeToken(source) }}']],
			$sourceData
		);

	}//end renderConfiguration()
}//end class

<?php

/**
 * A proxying endpoint passes its path placeholders on to the upstream path.
 *
 * A real CallService renders the template, so the path asserted is the one
 * the source would receive.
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
 *
 * @spec openspec/specs/endpoint-runtime/spec.md#requirement-path-placeholders-reach-the-upstream-path-req-scb-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Outbound\Call\BodyCapturePolicy;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\EndpointService;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Twig\Loader\ArrayLoader;

/**
 * The upstream path of `/labels/{owner}/{repo}`.
 */
class EndpointUpstreamPathPassOnTest extends TestCase {

	/**
	 * A real call service, for its path renderer.
	 *
	 * @return CallService
	 */
	private function callService(): CallService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);
		$brokered = $this->createMock(BrokeredCallService::class);
		$brokered->method('hasCredentialRef')->willReturn(false);

		return new CallService(
			ObjectServiceMockBuilder::make($this),
			new ArrayLoader([]),
			$this->createMock(AuthenticationService::class),
			$appConfig,
			$this->createMock(LoggerInterface::class),
			$brokered,
			new SensitiveFieldRegistry(),
			new BodyCapturePolicy(appConfig: $appConfig),
		);

	}//end callService()

	/**
	 * An endpoint service with every other collaborator a double.
	 *
	 * @return EndpointService
	 */
	private function endpointService(): EndpointService {
		$args = [];
		foreach ((new ReflectionMethod(EndpointService::class, '__construct'))->getParameters() as $parameter) {
			if ($parameter->getName() === 'callService') {
				$args['callService'] = $this->callService();
				continue;
			}

			if ($parameter->isOptional() === true) {
				continue;
			}

			$args[$parameter->getName()] = $this->createMock((string)$parameter->getType());
		}

		return new EndpointService(...$args);

	}//end endpointService()

	/**
	 * A consumer calling /labels/conduction/integriq reaches the source on
	 * /hydra/label/conduction/integriq.
	 *
	 * @spec openspec/specs/endpoint-runtime/spec.md#scenario-a-repository-path-is-passed-on
	 *
	 * @return void
	 */
	public function testARepositoryPathIsPassedOn(): void {
		$endpoint = ObjectServiceMockBuilder::objectEntity(
			$this,
			[
				'endpoint' => 'labels/{{owner}}/{{repo}}',
				'endpointArray' => ['labels', '{{owner}}', '{{repo}}'],
				'upstreamPath' => '/hydra/label/{owner}/{repo}',
				'targetType' => 'api',
				'method' => 'GET',
			],
			'endpoint-labels'
		);
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);

		$path = (new ReflectionMethod(EndpointService::class, 'renderUpstreamPath'))->invokeArgs(
			$this->endpointService(),
			[$endpoint, $request, 'labels/conduction/integriq', '']
		);

		$this->assertSame('/hydra/label/conduction/integriq', $path);

	}//end testARepositoryPathIsPassedOn()
}

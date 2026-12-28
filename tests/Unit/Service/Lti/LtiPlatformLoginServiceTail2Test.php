<?php

/**
 * Tail coverage tests for LtiPlatformLoginService.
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

use OCA\Integriq\Exception\LtiValidationException;
use OCA\Integriq\Service\Lti\LtiCustomParameterReader;
use OCA\Integriq\Service\Lti\LtiLaunchService;
use OCA\Integriq\Service\Lti\LtiPlatformHint;
use OCA\Integriq\Service\Lti\LtiPlatformLoginService;
use OCA\Integriq\Service\Lti\LtiRegistrationResolverService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers the missing-hint refusal and the guard branches of the private
 * tool, redirect-URI and AGS-claim helpers.
 */
#[CoversClass(\OCA\Integriq\Service\Lti\LtiPlatformLoginService::class)]
final class LtiPlatformLoginServiceTail2Test extends TestCase {

	private LtiRegistrationResolverService&MockObject $resolver;

	private LtiPlatformLoginService $service;

	/**
	 * Set up shared fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->resolver = $this->createMock(LtiRegistrationResolverService::class);
		$this->service = new LtiPlatformLoginService(
			$this->resolver,
			$this->createMock(LtiLaunchService::class),
			$this->createMock(LtiPlatformHint::class),
			$this->createMock(IUserSession::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(LtiCustomParameterReader::class),
		);
	}//end setUp()

	/**
	 * Invoke a private method of the service.
	 *
	 * @param string $name The method name.
	 * @param array $args Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $name, array $args): mixed {
		return (new ReflectionMethod(LtiPlatformLoginService::class, $name))->invokeArgs($this->service, $args);
	}//end call()

	/**
	 * An authorization request without any hint is refused with check "hint".
	 *
	 * @return void
	 */
	public function testAuthorizeWithoutHintIsRefused(): void {
		try {
			$this->service->authorizeLaunch(['nonce' => 'n', 'state' => 's'], 'learner-1');
			$this->fail('Expected an LtiValidationException.');
		} catch (LtiValidationException $e) {
			$this->assertSame(['check' => 'hint'], $e->getDetails());
			$this->assertSame(400, $e->getHttpStatus());
		}
	}//end testAuthorizeWithoutHintIsRefused()

	/**
	 * A deployment that names no tool yields no tool data, and no tool lookup.
	 *
	 * @return void
	 */
	public function testDeploymentWithoutToolYieldsNoToolData(): void {
		$deployment = new ObjectEntity();
		$deployment->setObject(['name' => 'no tool']);
		$this->resolver->method('findDeploymentByUuid')->willReturn($deployment);
		$this->resolver->expects($this->never())->method('findRegistrationByUuid');

		$this->assertNull($this->call('approvedToolData', ['deploymentUuid' => 'dep-1']));
	}//end testDeploymentWithoutToolYieldsNoToolData()

	/**
	 * An empty redirect URI is never registered, even when it matches an empty launchUrl.
	 *
	 * @return void
	 */
	public function testEmptyRedirectUriIsNotRegistered(): void {
		$this->assertFalse($this->call('isRegisteredRedirectUri', ['toolData' => [], 'redirectUri' => '']));
	}//end testEmptyRedirectUriIsNotRegistered()

	/**
	 * Without a placement there is no AGS endpoint claim.
	 *
	 * @return void
	 */
	public function testNoPlacementMeansNoAgsClaim(): void {
		$this->assertNull($this->call('agsEndpointClaim', ['context' => ['deploymentUuid' => 'dep-1']]));
		$this->assertNull($this->call('agsEndpointClaim', ['context' => ['placementId' => 'p-1']]));
	}//end testNoPlacementMeansNoAgsClaim()
}//end class

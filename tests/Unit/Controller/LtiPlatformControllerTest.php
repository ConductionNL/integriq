<?php

/**
 * LtiPlatformController's error status floor and form-action origin.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\LtiPlatformController;
use OCA\Integriq\Exception\LtiValidationException;
use OCA\Integriq\Service\Lti\LtiPlatformLoginServiceInterface;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A refusal is never answered with a success status, and the tool's port is
 * kept in the policy that lets the browser post to it.
 */
#[CoversClass(LtiPlatformController::class)]
final class LtiPlatformControllerTest extends TestCase {

	/**
	 * The controller over a login service double.
	 *
	 * @param LtiPlatformLoginServiceInterface $loginService The login service.
	 *
	 * @return LtiPlatformController
	 */
	private function controller(LtiPlatformLoginServiceInterface $loginService): LtiPlatformController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn([]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, $parameters = []): string => vsprintf($text, (array)$parameters));

		return new LtiPlatformController('integriq', $request, $loginService, $this->createMock(IUserSession::class), $l10n, new NullLogger());
	}//end controller()

	/**
	 * A refusal carrying a non-error status is answered with 400.
	 *
	 * @return void
	 */
	public function testARefusalWithASuccessStatusBecomesABadRequest(): void {
		$loginService = $this->createMock(LtiPlatformLoginServiceInterface::class);
		$loginService->method('authorizeLaunch')->willThrowException(new LtiValidationException('odd', ['check' => 'state'], 200));

		$response = $this->controller(loginService: $loginService)->authorize();

		$this->assertSame('lti-error', $response->getTemplateName());
		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Failed check: state', $response->getParams()['checkLabel']);
	}//end testARefusalWithASuccessStatusBecomesABadRequest()

	/**
	 * A tool on a non-default port is allowed as a form action with that port.
	 *
	 * @return void
	 */
	public function testTheToolsPortIsPartOfTheFormActionOrigin(): void {
		$loginService = $this->createMock(LtiPlatformLoginServiceInterface::class);
		$loginService->method('authorizeLaunch')->willReturn(['redirectUri' => 'https://tool.example:8443/lti/launch', 'idToken' => 'jws', 'state' => 's1']);

		$response = $this->controller(loginService: $loginService)->authorize();

		$this->assertSame('lti-autopost', $response->getTemplateName());
		$this->assertStringContainsString("form-action 'self' https://tool.example:8443", $response->getContentSecurityPolicy()->buildPolicy());
	}//end testTheToolsPortIsPartOfTheFormActionOrigin()
}//end class

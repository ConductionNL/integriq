<?php

/**
 * LtiController: rejections on the AGS line-item, NRPS and JWKS routes.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/lti-platform/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\LtiController;
use OCA\Integriq\Exception\LtiValidationException;
use OCA\Integriq\Service\Lti\LtiAgsService;
use OCA\Integriq\Service\Lti\LtiAgsServiceInterface;
use OCA\Integriq\Service\Lti\LtiKeyService;
use OCA\Integriq\Service\Lti\LtiLaunchService;
use OCA\Integriq\Service\Lti\LtiNrpsService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A validation rejection keeps its own status; an admitted roster read is answered as-is.
 *
 * @spec openspec/specs/lti-platform/spec.md
 */
#[CoversClass(LtiController::class)]
class LtiControllerTail2Test extends TestCase {

	/** @var IRequest&MockObject */
	private IRequest $request;

	/** @var LtiAgsService&MockObject */
	private LtiAgsService $ags;

	/** @var LtiNrpsService&MockObject */
	private LtiNrpsService $nrps;

	/** @var LtiKeyService&MockObject */
	private LtiKeyService $keys;

	private LtiController $controller;

	/**
	 * A controller with a bearer token on the request.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturnMap([['Authorization', 'Bearer tok-1']]);
		$this->ags = $this->createMock(LtiAgsService::class);
		$this->nrps = $this->createMock(LtiNrpsService::class);
		$this->keys = $this->createMock(LtiKeyService::class);
		$this->controller = new LtiController(
			'integriq',
			$this->request,
			$this->createMock(LtiLaunchService::class),
			$this->ags,
			$this->nrps,
			$this->keys,
			$this->createMock(LoggerInterface::class)
		);
	}//end setUp()

	/**
	 * A token not scoped to the deployment is rejected with the exception's status.
	 *
	 * @return void
	 */
	public function testALineItemReadOutOfScopeIsRejected(): void {
		$this->ags->expects($this->once())
			->method('assertScopedToDeployment')
			->with('tok-1', 'dep-1', [LtiAgsServiceInterface::SCOPE_LINEITEM, LtiAgsServiceInterface::SCOPE_LINEITEM_READONLY])
			->willThrowException(new LtiValidationException(message: 'Scope missing', details: ['scope' => 'lineitem'], httpStatus: 403));

		$response = $this->controller->agsLineItem('dep-1', 'li-1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['error' => 'Scope missing', 'details' => ['scope' => 'lineitem']], $response->getData());
	}//end testALineItemReadOutOfScopeIsRejected()

	/**
	 * An admitted roster read answers the membership container unchanged.
	 *
	 * @return void
	 */
	public function testAnAdmittedRosterReadAnswersTheContainer(): void {
		$container = ['id' => 'https://nc.example/nrps/dep-1', 'members' => [['user_id' => 'u1', 'roles' => ['Learner']]]];
		$this->nrps->expects($this->once())
			->method('readRoster')
			->with('tok-1', 'dep-1')
			->willReturn($container);

		$response = $this->controller->nrpsMembership('dep-1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($container, $response->getData());
	}//end testAnAdmittedRosterReadAnswersTheContainer()

	/**
	 * A JWKS validation rejection keeps its own status, not the generic 400.
	 *
	 * @return void
	 */
	public function testAJwksValidationRejectionKeepsItsStatus(): void {
		$this->keys->method('getPublishableJwks')
			->willThrowException(new LtiValidationException(message: 'Registration not found', details: ['uuid' => 'uuid-1'], httpStatus: 404));

		$response = $this->controller->jwks('lti_platform', 'uuid-1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(['error' => 'Registration not found', 'details' => ['uuid' => 'uuid-1']], $response->getData());
	}//end testAJwksValidationRejectionKeepsItsStatus()
}//end class

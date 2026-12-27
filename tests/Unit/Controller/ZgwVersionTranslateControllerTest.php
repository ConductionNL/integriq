<?php

/**
 * Unit tests for ZgwVersionTranslateController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-15-zgw-version-translation/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\ZgwVersionTranslateController;
use OCA\Integriq\Exception\ZgwLiteralLeakException;
use OCA\Integriq\Exception\ZgwUnknownResourceException;
use OCA\Integriq\Exception\ZgwUnknownVersionException;
use OCA\Integriq\Exception\ZgwVersionNotImplementedException;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\ZgwVersionNegotiationService;
use OCA\Integriq\Service\ZgwVersionTranslationService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for `POST /api/zgw-translate` — the orphaned-capability rule
 * (route wired AND test-proven invocation of ZgwVersionTranslationService).
 *
 * @spec openspec/changes/archive/2026-07-15-zgw-version-translation/specs/zgw-version-translation/spec.md#requirement-rest-surface-for-sibling-apps-and-external-consumers-req-003
 */
class ZgwVersionTranslateControllerTest extends TestCase {

	/**
	 * @var IRequest|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;

	/**
	 * @var ZgwVersionTranslationService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $translationService;

	/**
	 * @var IUserSession|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $userSession;

	/**
	 * @var ActionAuthService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $actionAuth;

	/**
	 * @var IL10N|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $l;

	/**
	 * @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * @var ZgwVersionTranslateController
	 */
	private ZgwVersionTranslateController $controller;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturn('');
		$this->translationService = $this->createMock(ZgwVersionTranslationService::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->actionAuth = $this->createMock(ActionAuthService::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);

		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);

		$this->controller = $this->buildController();

	}//end setUp()

	/**
	 * Build a controller instance wired to the current mocks.
	 *
	 * @return ZgwVersionTranslateController
	 */
	private function buildController(): ZgwVersionTranslateController {
		return new ZgwVersionTranslateController(
			'integriq',
			$this->request,
			$this->translationService,
			new ZgwVersionNegotiationService(),
			$this->userSession,
			$this->actionAuth,
			$this->l,
			$this->logger
		);

	}//end buildController()

	/**
	 * @return void
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#scenario-an-unauthenticated-request-is-rejected
	 */
	public function testTranslateRequiresAuthentication(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$this->controller = $this->buildController();

		$this->translationService->expects($this->never())->method('translate');

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $response->getStatus());
	}//end testTranslateRequiresAuthentication()

	/**
	 * @return void
	 */
	public function testTranslateRequiresResourceAndPayload(): void {
		$this->request->method('getParams')->willReturn(['resource' => 'zaak']);

		$this->translationService->expects($this->never())->method('translate');

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: 'missing_fields', actual: $response->getData()['error']);
	}//end testTranslateRequiresResourceAndPayload()

	/**
	 * A valid request returns the translation service's result verbatim,
	 * proving the route actually invokes it (orphaned-capability rule).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-07-15-zgw-version-translation/specs/zgw-version-translation/spec.md#scenario-a-valid-translate-request-returns-the-translated-payload
	 * @spec openspec/specs/zgw-version-translation/spec.md#scenario-a-valid-translate-request-returns-the-translated-payload
	 */
	public function testTranslateReturnsTranslatedPayload(): void {
		$this->request->method('getParams')->willReturn(
			[
				'resource' => 'status',
				'fromVersion' => '1.0',
				'toVersion' => '1.6',
				'payload' => ['zaak' => 'https://host/zaken/abc'],
			]
		);

		$this->translationService->expects($this->once())
			->method('translate')
			->with('status', '1.0', '1.6', ['zaak' => 'https://host/zaken/abc'])
			->willReturn(['zaak' => 'https://host/zaken/abc', 'betrokkeneType' => 'natuurlijk_persoon']);

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$data = $response->getData();
		$this->assertSame(expected: 'status', actual: $data['resource']);
		$this->assertSame(expected: '1.0', actual: $data['fromVersion']);
		$this->assertSame(expected: '1.6', actual: $data['toVersion']);
		$this->assertSame(
			expected: ['zaak' => 'https://host/zaken/abc', 'betrokkeneType' => 'natuurlijk_persoon'],
			actual: $data['payload']
		);
	}//end testTranslateReturnsTranslatedPayload()

	/**
	 * @return void
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#scenario-an-unknown-resource-returns-400
	 */
	public function testTranslateReturnsUnknownResourceAs400(): void {
		$this->request->method('getParams')->willReturn(['resource' => 'besluittype', 'payload' => []]);

		$this->translationService->method('translate')->willThrowException(
			new ZgwUnknownResourceException(message: 'unknown')
		);

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: 'unknown_resource', actual: $response->getData()['error']);
	}//end testTranslateReturnsUnknownResourceAs400()

	/**
	 * @return void
	 */
	public function testTranslateReturnsUnknownVersionAs400(): void {
		$this->request->method('getParams')->willReturn(
			['resource' => 'status', 'toVersion' => '0.9', 'payload' => []]
		);

		$this->translationService->method('translate')->willThrowException(
			new ZgwUnknownVersionException(message: 'unknown')
		);

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: 'unknown_version', actual: $response->getData()['error']);
	}//end testTranslateReturnsUnknownVersionAs400()

	/**
	 * @return void
	 */
	public function testTranslateReturnsNotImplementedAs501(): void {
		$this->request->method('getParams')->willReturn(
			['resource' => 'status', 'toVersion' => '2.0', 'payload' => []]
		);

		$this->translationService->method('translate')->willThrowException(
			new ZgwVersionNotImplementedException(message: 'not implemented')
		);

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_NOT_IMPLEMENTED, actual: $response->getStatus());
		$this->assertSame(expected: 'not_implemented', actual: $response->getData()['error']);
	}//end testTranslateReturnsNotImplementedAs501()

	/**
	 * @return void
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#scenario-a-literal-leak-rejection-surfaces-as-a-clean-typed-error
	 */
	public function testTranslateReturnsLiteralLeakAs422(): void {
		$this->request->method('getParams')->willReturn(
			['resource' => 'zaak', 'toVersion' => '1.6', 'payload' => ['vertrouwelijkheidaanduiding' => 'top-secret']]
		);

		$this->translationService->method('translate')->willThrowException(
			new ZgwLiteralLeakException(message: 'leaked')
		);

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_UNPROCESSABLE_ENTITY, actual: $response->getStatus());
		$this->assertSame(expected: 'literal_leak', actual: $response->getData()['error']);
	}//end testTranslateReturnsLiteralLeakAs422()
	/**
	 * A request without a resource field answers 400 missing_fields and translates nothing.
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#scenario-a-missing-resource-field-returns-400
	 *
	 * @return void
	 */
	public function testTranslateWithoutAResourceAnswersMissingFields(): void {
		$this->request->method('getParams')->willReturn(['toVersion' => '1.6', 'payload' => ['url' => 'https://host/x']]);

		$this->translationService->expects($this->never())->method('translate');

		$response = $this->controller->translate();

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: 'missing_fields', actual: $response->getData()['error']);
	}//end testTranslateWithoutAResourceAnswersMissingFields()
}//end class

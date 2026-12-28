<?php

/**
 * Unit tests for UwlrEduVController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-29-integriq-adapter-uwlr-eduv/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\UwlrEduVController;
use OCA\Integriq\Exception\UwlrEduVProviderException;
use OCA\Integriq\Exception\UwlrEduVTranslationException;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\UwlrEduVService;
use OCA\Integriq\Service\Intake\WebhookGate;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the four UWLR/Edu-V/Basispoort/Entree-content push/sync
 * endpoints and the shared signed inbound retour receiver.
 *
 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#requirement-req-008-pushsync-endpoints-and-a-shared-signed-retour-endpoint
 */
class UwlrEduVControllerTest extends TestCase {

	/**
	 * @var IRequest|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;

	/**
	 * @var UwlrEduVService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $uwlrEduVService;

	/**
	 * @var WebhookGate|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $gate;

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
	 * @var UwlrEduVController
	 */
	private UwlrEduVController $controller;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->uwlrEduVService = $this->createMock(UwlrEduVService::class);
		$this->gate = $this->createMock(WebhookGate::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->actionAuth = $this->createMock(ActionAuthService::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnCallback(
			function (string $text, array $params = []): string {
				if ($params === []) {
					return $text;
				}

				return vsprintf($text, $params);
			}
		);
		$this->logger = $this->createMock(LoggerInterface::class);

		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);

		$this->controller = $this->buildController();

	}//end setUp()

	/**
	 * Build a controller instance wired to the current mocks.
	 *
	 * @return UwlrEduVController
	 */
	private function buildController(): UwlrEduVController {
		return new UwlrEduVController(
			'integriq',
			$this->request,
			$this->uwlrEduVService,
			$this->gate,
			$this->userSession,
			$this->actionAuth,
			$this->l,
			$this->logger
		);

	}//end buildController()

	/**
	 * An unauthenticated caller gets 401 without reaching the service, on every send endpoint.
	 *
	 * @return void
	 */
	public function testEachSendEndpointRequiresAuthentication(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$this->controller = $this->buildController();

		$this->uwlrEduVService->expects($this->never())->method('sendUwlrExport');
		$this->uwlrEduVService->expects($this->never())->method('sendEduVExport');
		$this->uwlrEduVService->expects($this->never())->method('syncBasispoort');
		$this->uwlrEduVService->expects($this->never())->method('syncEntreeContent');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->uwlr()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->eduV()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->basispoort()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->entreeContent()->getStatus());

	}//end testEachSendEndpointRequiresAuthentication()

	/**
	 * A missing kenmerk is rejected 400 before the service is called.
	 *
	 * @return void
	 */
	public function testUwlrRequiresKenmerk(): void {
		$this->request->method('getParams')->willReturn([]);

		$this->uwlrEduVService->expects($this->never())->method('sendUwlrExport');

		$response = $this->controller->uwlr();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('missing_fields', $response->getData()['error']);

	}//end testUwlrRequiresKenmerk()

	/**
	 * A valid UWLR export request returns the service's result verbatim.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/uwlr-eduv-adapter/spec.md#scenario-the-uwlr-export-endpoint-returns-a-ref-on-success
	 */
	public function testUwlrReturnsResult(): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'subtype' => 'pupil', 'payload' => []]);

		$this->uwlrEduVService->expects($this->once())
			->method('sendUwlrExport')
			->willReturn(['ref' => 'MOCK-UWLREDUV-1', 'target' => 'uwlr', 'status' => 'sent']);

		$response = $this->controller->uwlr();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['ref' => 'MOCK-UWLREDUV-1', 'target' => 'uwlr', 'status' => 'sent'], $response->getData());

	}//end testUwlrReturnsResult()

	/**
	 * A valid Edu-V export request returns the service's result verbatim.
	 *
	 * @return void
	 */
	public function testEduVReturnsResult(): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'dataService' => 'onderwijsdeelnemers', 'payload' => []]);

		$this->uwlrEduVService->expects($this->once())
			->method('sendEduVExport')
			->willReturn(['ref' => 'MOCK-UWLREDUV-2', 'target' => 'edu-v', 'status' => 'sent']);

		$response = $this->controller->eduV();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testEduVReturnsResult()

	/**
	 * A valid Basispoort sync request returns the service's result verbatim.
	 *
	 * @return void
	 */
	public function testBasispoortReturnsResult(): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'payload' => []]);

		$this->uwlrEduVService->expects($this->once())
			->method('syncBasispoort')
			->willReturn(['ref' => 'MOCK-UWLREDUV-3', 'target' => 'basispoort', 'status' => 'sent']);

		$response = $this->controller->basispoort();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testBasispoortReturnsResult()

	/**
	 * A valid Entree content sync request returns the service's result verbatim.
	 *
	 * @return void
	 */
	public function testEntreeContentReturnsResult(): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'payload' => []]);

		$this->uwlrEduVService->expects($this->once())
			->method('syncEntreeContent')
			->willReturn(['ref' => 'MOCK-UWLREDUV-4', 'target' => 'entree-content', 'status' => 'sent']);

		$response = $this->controller->entreeContent();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testEntreeContentReturnsResult()

	/**
	 * A UwlrEduVTranslationException maps to 400 `invalid_export`.
	 *
	 * @return void
	 */
	public function testUwlrMapsTranslationExceptionTo400(): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'subtype' => 'pupil', 'payload' => []]);

		$this->uwlrEduVService->method('sendUwlrExport')->willThrowException(
			new UwlrEduVTranslationException(message: 'Required field "eckId" is missing or empty.')
		);

		$response = $this->controller->uwlr();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('invalid_export', $response->getData()['error']);

	}//end testUwlrMapsTranslationExceptionTo400()

	/**
	 * When no UWLR/Edu-V source is configured, the endpoint reports a clean 503 `not_configured`.
	 *
	 * @return void
	 */
	public function testUwlrReportsNotConfiguredCleanly(): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'subtype' => 'pupil', 'payload' => []]);

		$this->uwlrEduVService->method('sendUwlrExport')->willThrowException(
			new UwlrEduVProviderException(message: 'No active UWLR/Edu-V source is configured (register "integriq", schema "source", type "uwlr-eduv", isEnabled=true). Configure one before using this bridge.')
		);

		$response = $this->controller->uwlr();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('not_configured', $response->getData()['error']);

	}//end testUwlrReportsNotConfiguredCleanly()

	/**
	 * The Edu-V, Basispoort and Entree endpoints with their service method and log context.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function sendEndpointProvider(): array {
		return [
			'edu-v'          => ['eduV', 'sendEduVExport', 'edu-v'],
			'basispoort'     => ['basispoort', 'syncBasispoort', 'basispoort'],
			'entree-content' => ['entreeContent', 'syncEntreeContent', 'entree-content'],
		];
	}//end sendEndpointProvider()

	/**
	 * The first 2 argument(s) of each case of sendEndpointProvider(), for the tests that need no more.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function sendEndpointProviderFirst2(): array {
		return array_map(static fn (array $case): array => array_slice($case, 0, 2), self::sendEndpointProvider());
	}//end sendEndpointProviderFirst2()

	/**
	 * A missing kenmerk is a 400 that names the field, and the service is not called.
	 *
	 * @param string $endpoint      The controller method.
	 * @param string $serviceMethod The service method it delegates to.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('sendEndpointProviderFirst2')]
	public function testEachEndpointRequiresKenmerk(string $endpoint, string $serviceMethod): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => '', 'payload' => []]);
		$this->uwlrEduVService->expects($this->never())->method($serviceMethod);

		$response = $this->controller->$endpoint();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'missing_fields', 'message' => 'The "kenmerk" field is required'], $response->getData());

	}//end testEachEndpointRequiresKenmerk()

	/**
	 * A translation failure is a 400 `invalid_export` carrying the reason.
	 *
	 * @param string $endpoint      The controller method.
	 * @param string $serviceMethod The service method it delegates to.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('sendEndpointProviderFirst2')]
	public function testEachEndpointMapsATranslationFailureTo400(string $endpoint, string $serviceMethod): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'payload' => []]);
		$this->uwlrEduVService->method($serviceMethod)->willThrowException(new UwlrEduVTranslationException(message: 'eckId is missing'));

		$response = $this->controller->$endpoint();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['error' => 'invalid_export', 'message' => 'eckId is missing'], $response->getData());

	}//end testEachEndpointMapsATranslationFailureTo400()

	/**
	 * A provider failure is a 502 and is logged under the endpoint's own context.
	 *
	 * @param string $endpoint      The controller method.
	 * @param string $serviceMethod The service method it delegates to.
	 * @param string $context       The log context.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('sendEndpointProvider')]
	public function testEachEndpointMapsAProviderFailureTo502(string $endpoint, string $serviceMethod, string $context): void {
		$this->request->method('getParams')->willReturn(['kenmerk' => 'k1', 'payload' => []]);
		$this->uwlrEduVService->method($serviceMethod)->willThrowException(new UwlrEduVProviderException(message: 'upstream timed out'));
		$this->logger->expects($this->once())->method('warning')->with('[UwlrEduVController] ' . $context . ' failed: upstream timed out');

		$response = $this->controller->$endpoint();

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame(['error' => 'uwlr_eduv_send_failed', 'message' => 'upstream timed out'], $response->getData());

	}//end testEachEndpointMapsAProviderFailureTo502()
}//end class

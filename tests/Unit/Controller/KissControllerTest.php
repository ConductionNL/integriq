<?php

/**
 * Unit tests for KissController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-14-kiss-kcc-bridge/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\KissController;
use OCA\Integriq\Exception\CallEventNotFoundException;
use OCA\Integriq\Exception\KissProviderException;
use OCA\Integriq\Service\ActionAuthService;
use OCA\Integriq\Service\KissSyncService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the KISS push (createKlantcontact) endpoint.
 *
 * @spec openspec/changes/archive/2026-07-14-kiss-kcc-bridge/specs/kiss-kcc-bridge/spec.md#requirement-push-endpoint-registering-a-klantcontact-and-linking-a-case
 */
class KissControllerTest extends TestCase {

	/**
	 * @var IRequest|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $request;

	/**
	 * @var KissSyncService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $syncService;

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
	 * @var KissController
	 */
	private KissController $controller;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->syncService = $this->createMock(KissSyncService::class);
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
	 * @return KissController
	 */
	private function buildController(): KissController {
		return new KissController(
			'integriq',
			$this->request,
			$this->syncService,
			$this->userSession,
			$this->actionAuth,
			$this->l,
			$this->logger
		);

	}//end buildController()

	/**
	 * An unauthenticated caller gets 401 without reaching the sync service.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactRequiresAuthentication(): void {
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn(null);
		$this->controller = $this->buildController();

		$this->syncService->expects($this->never())->method('pushCustomerContact');

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testCreateKlantcontactRequiresAuthentication()

	/**
	 * A missing required field (`onderwerp`/`kanaal`) is rejected with 400 before the sync service is called.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-missing-required-fields-are-rejected-before-any-provider-call
	 */
	public function testCreateKlantcontactRequiresOnderwerpAndKanaal(): void {
		$this->request->method('getParams')->willReturn(['onderwerp' => 'Vraag']);

		$this->syncService->expects($this->never())->method('pushCustomerContact');

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('missing_fields', $response->getData()['error']);

	}//end testCreateKlantcontactRequiresOnderwerpAndKanaal()

	/**
	 * A valid push request returns the sync service's result verbatim.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactReturnsResult(): void {
		$this->request->method('getParams')->willReturn(
			[
				'onderwerp' => 'Melding openbare ruimte',
				'channel' => 'telefoon',
				'caseReference' => 'case-uuid-1',
				'sourceApp' => 'procest',
			]
		);

		$this->syncService->expects($this->once())
			->method('pushCustomerContact')
			->willReturn(['id' => 'kiss-id-1', 'localUuid' => 'local-uuid-1']);

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['id' => 'kiss-id-1', 'localUuid' => 'local-uuid-1'], $response->getData());

	}//end testCreateKlantcontactReturnsResult()

	/**
	 * When no KISS source is configured, the endpoint reports a clean 503 `not_configured` — never a 500 crash.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-an-unconfigured-kiss-bridge-reports-503-cleanly
	 */
	public function testCreateKlantcontactReportsNotConfiguredCleanly(): void {
		$this->request->method('getParams')->willReturn(['onderwerp' => 'Vraag', 'channel' => 'telefoon']);

		$this->syncService->method('pushCustomerContact')->willThrowException(
			new KissProviderException(message: 'No active KISS source is configured (register "openconnector", schema "source", type "kiss", isEnabled=true). Configure one before using the KISS bridge.')
		);

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('not_configured', $response->getData()['error']);

	}//end testCreateKlantcontactReportsNotConfiguredCleanly()

	/**
	 * A generic KISS provider failure (source configured, but KISS itself errors) maps to 502.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactMapsProviderFailureTo502(): void {
		$this->request->method('getParams')->willReturn(['onderwerp' => 'Vraag', 'channel' => 'telefoon']);

		$this->syncService->method('pushCustomerContact')->willThrowException(
			new KissProviderException(message: 'KISS responded with HTTP 503.')
		);

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame('kiss_push_failed', $response->getData()['error']);

	}//end testCreateKlantcontactMapsProviderFailureTo502()
	/**
	 * A push naming a call carries the callId and its source to the service,
	 * and needs no channel: a call is recorded on the phone channel.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactForACallPassesTheCallThrough(): void {
		$this->request->method('getParams')->willReturn(
			['onderwerp' => 'Vraag', 'callId' => '42', 'callSourceId' => 'pbx-1', 'caseReference' => 'case-uuid-1']
		);

		$this->syncService->expects($this->once())
			->method('pushCustomerContact')
			->with(
				$this->callback(
					static function (array $input): bool {
						return $input['callId'] === '42'
							&& $input['callSourceId'] === 'pbx-1'
							&& $input['channel'] === 'telefoon'
							&& $input['caseReference'] === 'case-uuid-1';
					}
				)
			)
			->willReturn(['id' => 'kiss-id-1', 'localUuid' => 'local-uuid-1']);

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());

	}//end testCreateKlantcontactForACallPassesTheCallThrough()

	/**
	 * A call with no single ended event answers 404, not a KISS failure.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactForAnUnknownCallIs404(): void {
		$this->request->method('getParams')->willReturn(['onderwerp' => 'Vraag', 'callId' => '44']);

		$this->syncService->method('pushCustomerContact')->willThrowException(
			new CallEventNotFoundException(message: 'No single ended call with this callId.')
		);

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('unknown_call', $response->getData()['error']);

	}//end testCreateKlantcontactForAnUnknownCallIs404()

	/**
	 * A user the action matrix refuses gets the refusal, and nothing is read or pushed.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactIsRefusedWithoutTheAction(): void {
		$this->actionAuth->expects($this->once())
			->method('requireAction')
			->with($this->anything(), 'kiss.push')
			->willThrowException(new \OCP\AppFramework\OCS\OCSForbiddenException("Action 'kiss.push' requires admin rights"));
		$this->request->expects($this->never())->method('getParams');
		$this->syncService->expects($this->never())->method('pushCustomerContact');

		$this->expectException(\OCP\AppFramework\OCS\OCSForbiddenException::class);
		$this->controller->createCustomerContact();

	}//end testCreateKlantcontactIsRefusedWithoutTheAction()

	/**
	 * A provider failure without a configured source is a 503; the warning is logged with the message.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactFailureEnvelopesAreExact(): void {
		$this->request->method('getParams')->willReturn(['onderwerp' => 'Vraag', 'channel' => 'mail']);
		$this->syncService->method('pushCustomerContact')->willThrowException(new \OCA\Integriq\Exception\KissProviderException('No active KISS source configured'));

		$response = $this->controller->createCustomerContact();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame(['error' => 'not_configured', 'message' => 'No active KISS source configured'], $response->getData());

	}//end testCreateKlantcontactFailureEnvelopesAreExact()

	/**
	 * The contact-succeeded flag and the involved party are passed on to the push.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactPassesFlagAndInvolvedParty(): void {
		$this->request->method('getParams')->willReturn(
			[
				'onderwerp' => 'Melding',
				'channel' => 'telefoon',
				'indicationContactSucceeded' => '1',
				'involvedParty' => ['bsn' => '999993653'],
				'tekst' => 42,
			]
		);

		$this->syncService->expects($this->once())
			->method('pushCustomerContact')
			->with(
				[
					'onderwerp' => 'Melding',
					'channel' => 'telefoon',
					'tekst' => '42',
					'indicationContactSucceeded' => true,
					'involvedParty' => ['bsn' => '999993653'],
				]
			)
			->willReturn(['id' => 'kiss-id-2']);

		$this->assertSame(Http::STATUS_OK, $this->controller->createCustomerContact()->getStatus());

	}//end testCreateKlantcontactPassesFlagAndInvolvedParty()
}//end class

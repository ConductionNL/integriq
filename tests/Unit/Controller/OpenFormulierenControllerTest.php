<?php

/**
 * Unit tests for OpenFormulierenController.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-14-open-formulieren-intake/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\OpenFormulierenController;
use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Exception\DsoSignatureException;
use OCA\Integriq\Service\Dso\DsoConnectionAlerts;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\OpenFormulieren\AttachingSubmitter;
use OCA\Integriq\Service\OpenFormulieren\AttachmentHandover;
use OCA\Integriq\Service\OpenFormulieren\DestinationSubmitterInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCA\OpenRegister\Exception\FormSubmitRefusedException;
use OCP\AppFramework\Http;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for the signed inbound submission webhook. The status read and the
 * handoff trigger went with the staging schema (task 1.4).
 *
 * @spec openspec/changes/archive/2026-07-14-open-formulieren-intake/specs/open-formulieren-intake/spec.md
 */
class OpenFormulierenControllerTest extends TestCase {

	/** @var IRequest|\PHPUnit\Framework\MockObject\MockObject */
	private $request;

	/** @var OpenFormulierenConnection|\PHPUnit\Framework\MockObject\MockObject */
	private $connection;

	/** @var IL10N|\PHPUnit\Framework\MockObject\MockObject */
	private $l;

	/** @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject */
	private $logger;

	private $submitter;

	private OpenFormulierenController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->connection = $this->createMock(OpenFormulierenConnection::class);
		$this->submitter = $this->createMock(DestinationSubmitterInterface::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->controller = $this->buildController();

	}//end setUp()

	private function buildController(): OpenFormulierenController {
		return new OpenFormulierenController(
			'integriq',
			$this->request,
			$this->connection,
			$this->createMock(DsoConnectionAlerts::class),
			$this->l,
			$this->logger,
			new AttachingSubmitter(
				submitter: $this->submitter,
				attachments: new AttachmentHandover(jobList: $this->createMock(originalClassName: IJobList::class), logger: new NullLogger()),
				userSession: $this->createMock(originalClassName: IUserSession::class)
			)
		);

	}//end buildController()

	/**
	 * No usable Open Formulieren connection answers 503 before any state change.
	 *
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/specs/open-formulieren-intake/spec.md#scenario-no-active-source-configured-fails-closed
	 */
	public function testInboundWithNoConnectionReturns503(): void {
		$this->connection->method('authenticate')->willThrowException(
			new DsoConnectionUnavailableException(
				reason: DsoConnectionUnavailableException::NO_CONNECTION,
				message: 'none',
				channel: DsoConnectionUnavailableException::CHANNEL_OPEN_FORMULIEREN
			)
		);
		$this->submitter->expects($this->never())->method('submit');

		$response = $this->controller->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		$this->assertSame('openformulieren_connection_not_configured', $response->getData()['error']);

	}//end testInboundWithNoConnectionReturns503()

	/**
	 * @spec openspec/changes/archive/2026-07-14-open-formulieren-intake/specs/open-formulieren-intake/spec.md#scenario-invalid-signature-is-rejected
	 */
	public function testInboundInvalidSignatureReturns401BeforeAnySideEffect(): void {
		$this->connection->method('authenticate')->willThrowException(new DsoSignatureException('bad'));
		$this->submitter->expects($this->never())->method('submit');

		$response = $this->controller->inbound();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame('invalid signature', $response->getData()['error']);

	}//end testInboundInvalidSignatureReturns401BeforeAnySideEffect()

	/**
	 * A valid submit creates its case as the connection's account and answers 201
	 * with the case reference; nothing is staged for later.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-a-valid-submit-returns-the-case-reference
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 */
	public function testInboundCreatesTheCaseAsTheConnectionAccountAndAnswers201(): void {
		$identity = $this->signedSubmit();
		$this->connection->expects($this->once())->method('runAs')
			->with($identity->account, $this->isType('callable'))
			->willReturnCallback(static fn ($account, callable $operation): mixed => $operation());
		$this->submitter->expects($this->once())
			->method('submit')
			->with('vergunning-aanvraag', 'of-sub-1', ['aanvraagType' => 'kapvergunning'], hash('sha256', ''))
			->willReturn(['reference' => '2026-0042', 'id' => 'case-uuid-1']);

		$response = $this->controller->inbound();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['reference' => '2026-0042', 'id' => 'case-uuid-1'], $response->getData());

	}//end testInboundCreatesTheCaseAsTheConnectionAccountAndAnswers201()

	/**
	 * A refused submit answers OpenRegister's 422 with its findings, so Open
	 * Formulieren reports the failure on its side.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-an-open-formulieren-submit-must-create-its-case-in-the-inbound-request-req-010
	 */
	public function testInboundRefusedSubmitAnswers422WithFindings(): void {
		$this->signedSubmit();
		$this->connection->method('runAs')->willReturnCallback(static fn ($account, callable $operation): mixed => $operation());
		$finding = ['property' => 'caseType', 'code' => 'required-unmapped', 'message' => 'caseType is required'];
		$this->submitter->method('submit')->willThrowException(new FormSubmitRefusedException('Refused', 422, [$finding]));

		$response = $this->controller->inbound();

		$this->assertSame(422, $response->getStatus());
		$this->assertSame('submission_refused', $response->getData()['error']);
		$this->assertSame([$finding], $response->getData()['findings']);

	}//end testInboundRefusedSubmitAnswers422WithFindings()

	/**
	 * A refusal OpenRegister answers with 503 is "not stored": 503 so the sender retries.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#requirement-an-open-formulieren-submit-must-create-its-case-in-the-inbound-request-req-010
	 */
	public function testInboundUnavailableDestinationAnswers503(): void {
		$this->signedSubmit();
		$this->connection->method('runAs')->willReturnCallback(static fn ($account, callable $operation): mixed => $operation());
		$this->submitter->method('submit')->willThrowException(new FormSubmitRefusedException('Try again later', 503));

		$response = $this->controller->inbound();

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());

	}//end testInboundUnavailableDestinationAnswers503()

	/**
	 * A signed submit of form `vergunning-aanvraag`, submission `of-sub-1`.
	 *
	 * @return DsoIdentity The identity the connection authenticates.
	 */
	private function signedSubmit(): DsoIdentity {
		$identity = $this->identity();
		$this->connection->method('authenticate')->willReturn($identity);
		$this->request->method('getParams')->willReturn(
			[
				'form' => ['slug' => 'vergunning-aanvraag', 'uuid' => 'form-uuid-1'],
				'submission' => ['uuid' => 'of-sub-1'],
				'values' => ['aanvraagType' => 'kapvergunning'],
			]
		);

		return $identity;

	}//end signedSubmit()

	public function testInboundMissingFormSlugReturns400(): void {
		$this->connection->method('authenticate')->willReturn($this->identity());
		$this->request->method('getParams')->willReturn(['values' => []]);

		$this->submitter->expects($this->never())->method('submit');

		$response = $this->controller->inbound();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());

	}//end testInboundMissingFormSlugReturns400()

	/**
	 * An identity for the Open Formulieren connection account.
	 *
	 * @return DsoIdentity The identity.
	 */
	private function identity(): DsoIdentity {
		$account = $this->createMock(IUser::class);
		$account->method('getUID')->willReturn('of-intake');

		return new DsoIdentity(account: $account, consumerUuid: 'consumer-of');

	}//end identity()

	/**
	 * Nothing is staged, so the controller offers no status read or handoff
	 * trigger and the routes file declares only the inbound submit.
	 *
	 * @spec openspec/changes/archive/2026-12-08-open-formulieren-submits-into-its-case/tasks.md#task-1.4
	 */
	public function testOnlyTheInboundSubmitIsOffered(): void {
		$this->assertFalse(condition: method_exists(OpenFormulierenController::class, 'status'));
		$this->assertFalse(condition: method_exists(OpenFormulierenController::class, 'handoff'));

		$routes = (string)file_get_contents(__DIR__ . '/../../../appinfo/routes.php');
		$this->assertStringContainsString(needle: "'openFormulieren#inbound'", haystack: $routes);
		$this->assertStringNotContainsString(needle: "'openFormulieren#status'", haystack: $routes);
		$this->assertStringNotContainsString(needle: "'openFormulieren#handoff'", haystack: $routes);

	}//end testOnlyTheInboundSubmitIsOffered()

	/**
	 * An unknown OpenRegister object during the submit reaches ApiContractMiddleware (404).
	 *
	 * @return void
	 */
	public function testInboundUnknownObjectReachesTheMiddleware(): void {
		$this->signedSubmit();
		$this->connection->method('runAs')->willReturnCallback(static fn ($account, callable $operation): mixed => $operation());
		$this->submitter->method('submit')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));

		$this->expectException(\OCP\AppFramework\Db\DoesNotExistException::class);
		$this->controller->inbound();

	}//end testInboundUnknownObjectReachesTheMiddleware()
}//end class

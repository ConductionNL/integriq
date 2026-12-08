<?php

/**
 * Characterisation tests for OpenFormulierenController's inbound payload
 * reading and its status and handoff answers.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\OpenFormulierenController;
use OCA\Integriq\Service\Dso\DsoConnectionAlerts;
use OCA\Integriq\Service\Dso\DsoIdentity;
use OCA\Integriq\Service\OpenFormulieren\AttachingSubmitter;
use OCA\Integriq\Service\OpenFormulieren\AttachmentHandover;
use OCA\Integriq\Service\OpenFormulieren\DestinationSubmitterInterface;
use OCA\Integriq\Service\OpenFormulieren\OpenFormulierenConnection;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Pins every inbound payload reading and answer body.
 */
class OpenFormulierenAnswersTest extends TestCase {

	/**
	 * The request double.
	 *
	 * @var IRequest
	 */
	private $request;

	/**
	 * The connection double.
	 *
	 * @var OpenFormulierenConnection
	 */
	private $connection;

	/**
	 * Every error logged.
	 *
	 * @var list<string>
	 */
	private array $errors = [];

	/**
	 * The submit path.
	 *
	 * @var DestinationSubmitterInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $submitter;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->submitter = $this->createMock(DestinationSubmitterInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->connection = $this->createMock(OpenFormulierenConnection::class);

	}//end setUp()

	/**
	 * The controller under test.
	 *
	 * @return OpenFormulierenController
	 */
	private function controller(): OpenFormulierenController {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(
			function (string $message): void {
				$this->errors[] = $message;
			}
		);

		return new OpenFormulierenController(
			appName: 'integriq',
			request: $this->request,
			connection: $this->connection,
			alerts: $this->createMock(originalClassName: DsoConnectionAlerts::class),
			l: $l,
			logger: $logger,
			submitter: new AttachingSubmitter(
				submitter: $this->submitter,
				attachments: new AttachmentHandover(jobList: $this->createMock(originalClassName: IJobList::class), logger: new NullLogger()),
				userSession: $this->createMock(originalClassName: IUserSession::class)
			)
		);

	}//end controller()

	/**
	 * Authenticate as the connection and run the ingest in place.
	 *
	 * @return DsoIdentity
	 */
	private function authenticated(): DsoIdentity {
		$identity = new DsoIdentity(account: $this->createMock(IUser::class), consumerUuid: 'consumer-of');
		$this->connection->method('authenticate')->willReturn($identity);
		$this->connection->method('runAs')->willReturnCallback(static fn ($account, callable $operation): mixed => $operation());

		return $identity;

	}//end authenticated()

	/**
	 * The slug, the submission id and the values are read leniently (a
	 * non-array reads as empty), and OpenRegister's answer is answered 201.
	 *
	 * @return void
	 */
	public function testTheInboundPayloadIsReadAndTheCaseAnswered(): void {
		$this->authenticated();
		$this->request->method('getParams')->willReturnOnConsecutiveCalls(
			['form' => ['slug' => 's', 'uuid' => 42], 'submission' => ['uuid' => 'of-1'], 'values' => ['v' => 1]],
			['form' => ['slug' => 's'], 'submission' => 'x', 'values' => 'v']
		);
		$calls = [];
		$this->submitter->method('submit')->willReturnCallback(
			function (...$args) use (&$calls): array {
				$calls[] = $args;
				return ['reference' => 'R-' . count($calls)];
			}
		);

		$first = $this->controller()->inbound();
		$second = $this->controller()->inbound();

		$this->assertSame(['reference' => 'R-1'], $first->getData());
		$this->assertSame(201, $second->getStatus());
		$this->assertSame(['s', 'of-1', ['v' => 1], hash('sha256', '')], $calls[0]);
		$this->assertSame(['s', '', ['v'], hash('sha256', '')], $calls[1]);

	}//end testTheInboundPayloadIsReadAndTheCaseAnswered()

	/**
	 * A submit that fails unexpectedly answers 503 and logs it.
	 *
	 * @return void
	 */
	public function testAnUnstoredSubmissionAnswersFiveOhThree(): void {
		$this->authenticated();
		$this->request->method('getParams')->willReturn(['form' => ['slug' => 's'], 'submission' => ['uuid' => 'of-1']]);
		$this->submitter->method('submit')->willThrowException(new RuntimeException('refused'));

		$response = $this->controller()->inbound();

		$this->assertSame(503, $response->getStatus());
		$this->assertSame('submission_not_stored', $response->getData()['error']);
		$this->assertCount(1, $this->errors);

	}//end testAnUnstoredSubmissionAnswersFiveOhThree()

}//end class

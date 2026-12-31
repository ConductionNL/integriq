<?php

/**
 * Unit tests for the status push retries of DSOStatusService: a 5xx answer or
 * a thrown error is retried up to three times with a doubling pause, a later
 * success ends the retries, and a persistent failure is logged and reported.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\DSOStatusService;
use OCA\Integriq\Service\FailedPush\StatusPushFailureAlerts;
use OCA\Integriq\Tests\Support\FunctionShadow;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The HTTP client answers from a script and the pause is recorded, not slept.
 */
class DSOStatusServiceRetryTest extends TestCase {

	/**
	 * The pauses the service asked for, in seconds.
	 *
	 * @var array<int, mixed>
	 */
	private array $pauses = [];

	/**
	 * Record the pauses instead of sleeping.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->pauses = [];
		FunctionShadow::override(
			'sleep',
			function (array $args): int {
				$this->pauses[] = ($args['seconds'] ?? $args[0] ?? null);
				return 0;
			}
		);
	}//end setUp()

	/**
	 * Drop the sleep override.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Build the service over a client that answers each post from the script.
	 *
	 * @param array<int, int|\Throwable> $answers The status code or error of each post, in order.
	 * @param LoggerInterface            $logger  The logger.
	 * @param int                        $posts   Receives the number of posts made.
	 *
	 * @return DSOStatusService
	 */
	private function service(array $answers, LoggerInterface $logger, int &$posts): DSOStatusService {
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(
			function () use (&$answers, &$posts): IResponse {
				$posts++;
				$answer = array_shift($answers);
				if ($answer instanceof \Throwable) {
					throw $answer;
				}

				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($answer);
				return $response;
			}
		);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		return new DSOStatusService(
			logger: $logger,
			clientService: $clientService,
			failureAlerts: $this->createMock(StatusPushFailureAlerts::class)
		);
	}//end service()

	/**
	 * A status push that fails with a 5xx three times is retried with a doubling pause, then given up and logged.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 *
	 * @return void
	 */
	public function testAPersistentFailureIsTriedThreeTimesWithBackoffThenLogged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'DSO: status push failed after all retries',
			['verzoekId' => 'dso-1', 'dsoStatus' => 'besluit genomen']
		);
		$posts = 0;

		$pushed = $this->service(answers: [503, 503, 500], logger: $logger, posts: $posts)
			->pushStatusToDSO(requestId: 'dso-1', caseStatus: 'besluit_genomen', dsoApiUrl: 'https://dso.example/api');

		$this->assertFalse($pushed);
		$this->assertSame(3, $posts);
		$this->assertSame([2, 4], $this->pauses);
	}//end testAPersistentFailureIsTriedThreeTimesWithBackoffThenLogged()

	/**
	 * A transient failure followed by an accepted push ends the retries and reports success.
	 *
	 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
	 *
	 * @return void
	 */
	public function testALaterSuccessEndsTheRetries(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$posts = 0;

		$pushed = $this->service(answers: [new \RuntimeException('timeout'), 201], logger: $logger, posts: $posts)
			->pushStatusToDSO(requestId: 'dso-2', caseStatus: 'buiten_behandeling', dsoApiUrl: 'https://dso.example/api');

		$this->assertTrue($pushed);
		$this->assertSame(2, $posts);
		$this->assertSame([2], $this->pauses);
	}//end testALaterSuccessEndsTheRetries()
}//end class

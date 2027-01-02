<?php

/**
 * Unit tests for the REST appointment provider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Appointment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Appointment;

use OCA\Integriq\Appointment\AppointmentSeamInterface;
use OCA\Integriq\Appointment\RestAppointmentProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A REST appointment backend is reached through the provider, with the call and log line the backend expects.
 *
 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
 */
#[CoversClass(RestAppointmentProvider::class)]
final class RestAppointmentProviderTest extends TestCase {
	/**
	 * The backend the tests call.
	 *
	 * @var array{apiUrl: string, headers: array<string, string>, vendor: string}
	 */
	private const TARGET = ['apiUrl' => 'https://api', 'headers' => ['Authorization' => 'Bearer k'], 'vendor' => 'JCC'];

	/**
	 * The calls the client saw: verb, url, options.
	 *
	 * @var array<int, array{string, string, array<string, mixed>}>
	 */
	private array $calls = [];

	/**
	 * The error lines logged.
	 *
	 * @var array<int, string>
	 */
	private array $errors = [];

	/**
	 * A provider over a client that answers $body, or throws when $body is null.
	 *
	 * @param string|null $body The response body, or null to make every call throw.
	 *
	 * @return AppointmentSeamInterface
	 */
	private function provider(?string $body): AppointmentSeamInterface {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn((string) $body);
		$client = $this->createMock(IClient::class);
		foreach (['get', 'post', 'delete'] as $verb) {
			$client->method($verb)->willReturnCallback(
				function (string $url, array $options) use ($verb, $body, $response): IResponse {
					$this->calls[] = [$verb, $url, $options];
					if ($body === null) {
						throw new RuntimeException('down');
					}

					return $response;
				}
			);
		}

		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(
			function (string $message): void {
				$this->errors[] = $message;
			}
		);

		return new RestAppointmentProvider(clientService: $clientService, logger: $logger);
	}//end provider()

	/**
	 * A fetch gets the path below the base address with the query and the auth headers, and answers the decoded body.
	 *
	 * @return void
	 */
	public function testFetchSendsTheQueryAndHeaders(): void {
		$answer = $this->provider('[{"time":"09:00"}]')->fetch(self::TARGET + ['path' => '/timeslots', 'query' => ['date' => '2026-01-02']]);

		$this->assertSame([['time' => '09:00']], $answer);
		$this->assertSame(
			[['get', 'https://api/timeslots', ['headers' => ['Authorization' => 'Bearer k'], 'query' => ['date' => '2026-01-02']]]],
			$this->calls
		);
	}//end testFetchSendsTheQueryAndHeaders()

	/**
	 * A fetch without a query sends only the headers.
	 *
	 * @return void
	 */
	public function testFetchWithoutAQuerySendsOnlyHeaders(): void {
		$this->provider('{"times":[]}')->fetch(self::TARGET + ['path' => '/branches/1/times']);

		$this->assertSame([['get', 'https://api/branches/1/times', ['headers' => ['Authorization' => 'Bearer k']]]], $this->calls);
	}//end testFetchWithoutAQuerySendsOnlyHeaders()

	/**
	 * A fetch that fails answers an empty list and logs under the vendor's name; a body that is not JSON answers an empty list.
	 *
	 * @return void
	 */
	public function testFetchFailureAndNonJsonAnswerEmpty(): void {
		$this->assertSame([], $this->provider(null)->fetch(self::TARGET + ['path' => '/timeslots']));
		$this->assertSame(['JCC API error: RuntimeException'], $this->errors);
		$this->assertSame([], $this->provider('not json')->fetch(self::TARGET + ['path' => '/timeslots']));
	}//end testFetchFailureAndNonJsonAnswerEmpty()

	/**
	 * Booking posts the data as JSON to /appointments and answers the decoded body.
	 *
	 * @return void
	 */
	public function testBookPostsTheDataAsJson(): void {
		$answer = $this->provider('{"id":"a1"}')->book(self::TARGET, ['dateTime' => '2026-01-02T09:00']);

		$this->assertSame(['id' => 'a1'], $answer);
		$this->assertSame(
			[['post', 'https://api/appointments', ['json' => ['dateTime' => '2026-01-02T09:00'], 'headers' => ['Authorization' => 'Bearer k']]]],
			$this->calls
		);
	}//end testBookPostsTheDataAsJson()

	/**
	 * A booking that fails answers the error and logs it under the vendor's name.
	 *
	 * @return void
	 */
	public function testBookFailureAnswersTheError(): void {
		$answer = $this->provider(null)->book(self::TARGET, []);

		$this->assertSame(['error' => 'The appointment backend did not accept the booking.'], $answer);
		$this->assertSame(['JCC booking error: RuntimeException'], $this->errors);
	}//end testBookFailureAnswersTheError()

	/**
	 * Cancelling deletes /appointments/<id> and answers true; a failure answers false and logs, naming REST when the target has no vendor.
	 *
	 * @return void
	 */
	public function testCancelDeletesAndReportsFailure(): void {
		$this->assertTrue($this->provider('')->cancel(self::TARGET, 'x9'));
		$this->assertSame([['delete', 'https://api/appointments/x9', ['headers' => ['Authorization' => 'Bearer k']]]], $this->calls);

		$this->assertFalse($this->provider(null)->cancel(['apiUrl' => 'https://api'], 'x9'));
		$this->assertSame(['REST cancel error: RuntimeException'], $this->errors);
	}//end testCancelDeletesAndReportsFailure()

	/**
	 * An id with a slash, a question mark or a hash stays one path segment.
	 *
	 * @return void
	 */
	public function testCancelEncodesTheExternalId(): void {
		$this->provider('')->cancel(self::TARGET, '../admin?x=1#f');

		$this->assertSame('https://api/appointments/..%2Fadmin%3Fx%3D1%23f', $this->calls[0][1]);
	}//end testCancelEncodesTheExternalId()

	/**
	 * A JSON answer that is not an array (a bare number) is a failed call, never a thrown error.
	 *
	 * @return void
	 */
	public function testANonArrayAnswerNeverThrows(): void {
		$this->assertSame(['error' => 'The appointment backend did not accept the booking.'], $this->provider('5')->book(self::TARGET, []));
		$this->assertSame([], $this->provider('5')->fetch(self::TARGET + ['path' => '/timeslots']));
		$this->assertSame(['JCC booking error: TypeError'], $this->errors);
	}//end testANonArrayAnswerNeverThrows()
}//end class

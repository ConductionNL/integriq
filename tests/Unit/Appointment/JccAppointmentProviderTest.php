<?php

/**
 * Unit tests for the JCC appointment provider.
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

use OCA\Integriq\Appointment\JccAppointmentProvider;
use OCA\Integriq\Appointment\RestAppointmentProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A JCC call carries the bearer key and the JCC vendor name, and nothing else reaches JCC.
 *
 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
 */
#[CoversClass(JccAppointmentProvider::class)]
final class JccAppointmentProviderTest extends TestCase {
	/**
	 * The JCC target the tests call.
	 *
	 * @var array{apiUrl: string, apiKey: string}
	 */
	private const TARGET = ['apiUrl' => 'https://jcc', 'apiKey' => 'k'];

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
	 * A JCC provider over a client that answers $body, or throws when $body is null.
	 *
	 * @param string|null $body The response body, or null to make every call throw.
	 *
	 * @return JccAppointmentProvider
	 */
	private function provider(?string $body): JccAppointmentProvider {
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

		return new JccAppointmentProvider(rest: new RestAppointmentProvider(clientService: $clientService, logger: $logger));
	}//end provider()

	/**
	 * A fetch asks JCC with the bearer header built from the key, and the key itself is not forwarded.
	 *
	 * @return void
	 */
	public function testFetchSendsTheBearerHeader(): void {
		$answer = $this->provider('[{"time":"09:00"}]')->fetch(self::TARGET + ['path' => '/timeslots', 'query' => ['date' => '2026-01-02']]);

		$this->assertSame([['time' => '09:00']], $answer);
		$this->assertSame(
			[['get', 'https://jcc/timeslots', ['query' => ['date' => '2026-01-02'], 'headers' => ['Authorization' => 'Bearer k']]]],
			$this->calls
		);
	}//end testFetchSendsTheBearerHeader()

	/**
	 * A booking posts to /appointments with the bearer header and answers JCC's reply.
	 *
	 * @return void
	 */
	public function testBookPostsTheAppointment(): void {
		$answer = $this->provider('{"id":"a1"}')->book(self::TARGET, ['x' => 1]);

		$this->assertSame(['id' => 'a1'], $answer);
		$this->assertSame(
			[['post', 'https://jcc/appointments', ['json' => ['x' => 1], 'headers' => ['Authorization' => 'Bearer k']]]],
			$this->calls
		);
	}//end testBookPostsTheAppointment()

	/**
	 * A cancellation deletes the appointment and answers true.
	 *
	 * @return void
	 */
	public function testCancelDeletesTheAppointment(): void {
		$this->assertTrue($this->provider('')->cancel(self::TARGET, 'e1'));
		$this->assertSame(
			[['delete', 'https://jcc/appointments/e1', ['headers' => ['Authorization' => 'Bearer k']]]],
			$this->calls
		);
	}//end testCancelDeletesTheAppointment()

	/**
	 * Without a key no bearer header is made up, and a caller's own headers stay.
	 *
	 * @return void
	 */
	public function testNoKeyAddsNoBearerHeader(): void {
		$this->provider('{}')->book(['apiUrl' => 'https://jcc', 'headers' => ['X-A' => 'b']], []);

		$this->assertSame([['post', 'https://jcc/appointments', ['json' => [], 'headers' => ['X-A' => 'b']]]], $this->calls);
	}//end testNoKeyAddsNoBearerHeader()

	/**
	 * A failing JCC is logged under the JCC name, whatever vendor the caller named.
	 *
	 * @return void
	 */
	public function testFailuresAreLoggedUnderJcc(): void {
		$provider = $this->provider(null);

		$this->assertSame([], $provider->fetch(self::TARGET + ['path' => '/timeslots', 'vendor' => 'Other']));
		$this->assertSame(['error' => 'down'], $provider->book(self::TARGET, []));
		$this->assertFalse($provider->cancel(self::TARGET, 'e1'));
		$this->assertSame(['JCC API error: down', 'JCC booking error: down', 'JCC cancel error: down'], $this->errors);
	}//end testFailuresAreLoggedUnderJcc()
}//end class

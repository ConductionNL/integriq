<?php

/**
 * The REST appointment provider: the only place that holds an HTTP client for appointment backends.
 *
 * @category Provider
 * @package  OCA\Integriq\Appointment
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
 *
 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Appointment;

use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Throwable;
use Override;

/**
 * Talks JSON over REST to an appointment backend and logs a failure under the
 * vendor's name. It never throws: a failed call is an empty or error answer.
 */
class RestAppointmentProvider implements AppointmentSeamInterface {
	/**
	 * @param IClientService  $clientService The HTTP client service.
	 * @param LoggerInterface $logger        The logger.
	 */
	public function __construct(
		private readonly IClientService $clientService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Read a JSON document from the backend.
	 *
	 * @param array<string, mixed> $request The backend (apiUrl, headers, vendor), the path and the query.
	 *
	 * @return mixed The decoded body, or [] when there is none.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	#[Override]
	public function fetch(array $request): mixed {
		try {
			$options = ['headers' => ($request['headers'] ?? [])];
			if (($request['query'] ?? []) !== []) {
				$options['query'] = $request['query'];
			}

			$response = $this->clientService->newClient()->get($request['apiUrl'] . $request['path'], $options);

			return $this->decoded(body: $response->getBody());
		} catch (Throwable $e) {
			$this->logger->error($this->vendor(target: $request) . ' API error: ' . get_class($e));

			return [];
		}
	}//end fetch()

	/**
	 * Book an appointment.
	 *
	 * @param array<string, mixed> $target The backend.
	 * @param array<string, mixed> $data   The appointment data.
	 *
	 * @return array<string, mixed> The backend's answer, or an error payload.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	#[Override]
	public function book(array $target, array $data): array {
		try {
			$response = $this->clientService->newClient()->post(
				$target['apiUrl'] . '/appointments',
				['json' => $data, 'headers' => ($target['headers'] ?? [])]
			);

			return (json_decode($response->getBody(), true) ?? []);
		} catch (Throwable $e) {
			$this->logger->error($this->vendor(target: $target) . ' booking error: ' . get_class($e));

			return ['error' => 'The appointment backend did not accept the booking.'];
		}
	}//end book()

	/**
	 * Cancel an appointment.
	 *
	 * @param array<string, mixed> $target     The backend.
	 * @param string               $externalId The backend's appointment id.
	 *
	 * @return bool True when the backend accepted the cancellation.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	#[Override]
	public function cancel(array $target, string $externalId): bool {
		try {
			$this->clientService->newClient()->delete(
				$target['apiUrl'] . '/appointments/' . rawurlencode($externalId),
				['headers' => ($target['headers'] ?? [])]
			);

			return true;
		} catch (Throwable $e) {
			$this->logger->error($this->vendor(target: $target) . ' cancel error: ' . get_class($e));

			return false;
		}
	}//end cancel()

	/**
	 * A JSON body as a list or map; anything else is an empty answer.
	 *
	 * @param string $body The response body.
	 *
	 * @return array<mixed>
	 */
	private function decoded(string $body): array {
		$decoded = json_decode($body, true);
		if (is_array($decoded) === true) {
			return $decoded;
		}

		return [];
	}//end decoded()

	/**
	 * The vendor name the log lines start with.
	 *
	 * @param array<string, mixed> $target The backend.
	 *
	 * @return string
	 */
	private function vendor(array $target): string {
		$vendor = ($target['vendor'] ?? '');

		if (is_string($vendor) === true && $vendor !== '') {
			return $vendor;
		}

		return 'REST';
	}//end vendor()
}//end class

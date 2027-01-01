<?php

/**
 * The JCC appointment provider: signs JCC Afspraken calls with the bearer key and sends them over REST.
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

use Override;

/**
 * JCC Afspraken behind the appointment seam. The caller hands over the JCC base URL and API key;
 * this provider adds the bearer header and the JCC vendor name, and the REST provider does the call.
 *
 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
 */
class JccAppointmentProvider implements AppointmentSeamInterface {
	/**
	 * The vendor name JCC log lines start with.
	 */
	public const VENDOR = 'JCC';

	/**
	 * @param RestAppointmentProvider $rest The REST provider that makes the calls.
	 */
	public function __construct(
		private readonly RestAppointmentProvider $rest,
	) {
	}//end __construct()

	/**
	 * Fetch from JCC, for example the free timeslots.
	 *
	 * @param array<string, mixed> $request The JCC target plus `path` and `query`.
	 *
	 * @return mixed The decoded answer, or an empty list when JCC does not answer.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	#[Override]
	public function fetch(array $request): mixed {
		return $this->rest->fetch(request: $this->signed(target: $request));
	}//end fetch()

	/**
	 * Book an appointment at JCC.
	 *
	 * @param array<string, mixed> $target The JCC target: `apiUrl` and `apiKey`.
	 * @param array<string, mixed> $data   The booking.
	 *
	 * @return array<string, mixed> JCC's answer, or an `error` entry when the booking failed.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	#[Override]
	public function book(array $target, array $data): array {
		return $this->rest->book(target: $this->signed(target: $target), data: $data);
	}//end book()

	/**
	 * Cancel an appointment at JCC.
	 *
	 * @param array<string, mixed> $target     The JCC target: `apiUrl` and `apiKey`.
	 * @param string               $externalId The JCC appointment id.
	 *
	 * @return bool True when JCC accepted the cancellation.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	#[Override]
	public function cancel(array $target, string $externalId): bool {
		return $this->rest->cancel(target: $this->signed(target: $target), externalId: $externalId);
	}//end cancel()

	/**
	 * The target with the JCC vendor name and the bearer header for its key.
	 *
	 * @param array<string, mixed> $target The target as the caller gave it.
	 *
	 * @return array<string, mixed> The target the REST provider takes.
	 */
	private function signed(array $target): array {
		$headers = ($target['headers'] ?? []);
		$apiKey  = ($target['apiKey'] ?? '');
		if (is_string($apiKey) === true && $apiKey !== '') {
			$headers['Authorization'] = 'Bearer ' . $apiKey;
		}

		$target['headers'] = $headers;
		$target['vendor']  = self::VENDOR;
		unset($target['apiKey']);

		return $target;
	}//end signed()
}//end class

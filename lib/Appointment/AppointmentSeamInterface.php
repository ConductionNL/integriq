<?php

/**
 * The appointment seam: how an app books, moves and cancels appointments at an outside system.
 *
 * @category Contract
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

/**
 * One seam for appointment calls. A provider talks to the backend; the calling
 * app holds no HTTP client. The target names the backend:
 * `apiUrl` (base address), `headers` (authentication) and `vendor` (the name
 * the error log lines start with).
 */
interface AppointmentSeamInterface {
	/**
	 * Read a JSON document from the backend.
	 *
	 * @param array{apiUrl: string, headers?: array<string, string>, vendor?: string} $target The backend.
	 * @param string                                                                  $path   The path below the base address, with a leading slash.
	 * @param array<string, string>                                                   $query  The query parameters.
	 *
	 * @return mixed The decoded body, or [] when the body is not JSON or the call failed.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	public function fetch(array $target, string $path, array $query = []): mixed;

	/**
	 * Book an appointment.
	 *
	 * @param array{apiUrl: string, headers?: array<string, string>, vendor?: string} $target The backend.
	 * @param array<string, mixed>                                                    $data   The appointment data to post.
	 *
	 * @return array<string, mixed> The backend's answer, or `['error' => message]` when the call failed.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	public function book(array $target, array $data): array;

	/**
	 * Cancel an appointment.
	 *
	 * @param array{apiUrl: string, headers?: array<string, string>, vendor?: string} $target     The backend.
	 * @param string                                                                  $externalId The backend's appointment id.
	 *
	 * @return bool True when the backend accepted the cancellation.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/outside-clients-to-integriq/spec.md
	 */
	public function cancel(array $target, string $externalId): bool;
}//end interface

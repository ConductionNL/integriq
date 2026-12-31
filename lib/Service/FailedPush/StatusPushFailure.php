<?php

/**
 * Integriq Status Push Failure
 *
 * One outbound DSO message that could not be delivered: the verzoek, what was sent and what a retry must post again.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Dso
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\FailedPush;

/**
 * A failed outbound message.
 *
 * @spec openspec/specs/dso-omgevingsloket/spec.md#scenario-failed-status-push-retried
 */
final class StatusPushFailure {

	/**
	 * Constructor.
	 *
	 * @param string               $requestId   The DSO verzoek identifier the Retry link posts to.
	 * @param string               $dsoStatus   The status or message kind that could not be sent.
	 * @param array<string, mixed> $retryParams Extra query parameters of the Retry link (type and fields).
	 */
	public function __construct(
		public readonly string $requestId,
		public readonly string $dsoStatus,
		public readonly array $retryParams = [],
	) {
	}//end __construct()
}//end class

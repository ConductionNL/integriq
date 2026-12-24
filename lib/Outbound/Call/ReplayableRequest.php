<?php

/**
 * Integriq ReplayableRequest.
 *
 * Whether a recorded call can be replayed as it was sent: it kept its
 * request, or the body a write needs survived and holds no masked value.
 *
 * @category Outbound
 * @package  OCA\Integriq\Outbound\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Outbound\Call;

use OCA\Integriq\Service\Security\PersonalDataFields;

/**
 * Decides whether a stored call request can be replayed unchanged.
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
 */
final class ReplayableRequest {

	/**
	 * Whether the record still holds the request it would replay.
	 *
	 * A call that kept `replayRequest` can always be replayed. Without one, a
	 * GET or HEAD has nothing to lose, but any other method needs the body it
	 * sent: the record is refused when its bodies were stripped (`bodyExpiredAt`),
	 * were withheld or never captured (`bodyCaptured: false`), or, for a record
	 * that predates `bodyCaptured`, when the stored request holds no body.
	 *
	 * @param array<string,mixed> $record The stored call record.
	 * @param array<string,mixed> $request The request `requestOf()` chose.
	 *
	 * @return bool True when the request can be replayed as it was sent.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	public static function isKept(array $record, array $request): bool {
		if (self::keptReplayRequest(record: $record) === true) {
			return true;
		}

		if ($request === [] || self::holdsMaskedValue(value: $request) === true) {
			return false;
		}

		return self::isReadMethod(request: $request) === true || self::bodySurvived(record: $record, request: $request) === true;
	}//end isKept()

	/**
	 * Whether the record kept a non-empty `replayRequest`.
	 *
	 * @param array<string,mixed> $record The stored call record.
	 *
	 * @return bool True when a replay request was kept.
	 */
	private static function keptReplayRequest(array $record): bool {
		return is_array($record['replayRequest'] ?? null) === true && $record['replayRequest'] !== [];
	}//end keptReplayRequest()

	/**
	 * Whether the request is a GET or HEAD, which has no body to lose.
	 *
	 * @param array<string,mixed> $request The request `requestOf()` chose.
	 *
	 * @return bool True for GET and HEAD.
	 */
	private static function isReadMethod(array $request): bool {
		return in_array(strtoupper((string)($request['method'] ?? 'POST')), ['GET', 'HEAD'], true);
	}//end isReadMethod()

	/**
	 * Whether the body a write needs was captured and has not aged out.
	 *
	 * @param array<string,mixed> $record The stored call record.
	 * @param array<string,mixed> $request The request `requestOf()` chose.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-captured-bodies-age-out-and-the-record-stays-req-ocd-009
	 */
	private static function bodySurvived(array $record, array $request): bool {
		$captured = ($record['bodyCaptured'] ?? null);
		$hasBody = (isset($request['body']) === true || isset($request['json']) === true);

		return (
			empty($record['bodyExpiredAt']) === true
			&& $captured !== false
			&& ($captured === true || $hasBody === true)
		);
	}//end bodySurvived()

	/**
	 * Whether a stored request carries a masked personal data value.
	 *
	 * Without `replayRequest` the stored request is what a replay sends, and a
	 * masked value in it would reach the partner as the placeholder instead of
	 * the value the call sent (REQ-PDM-001), so such a record is not replayed.
	 *
	 * @param mixed $value The stored request, or a part of it.
	 *
	 * @return bool True when a string in it holds the mask placeholder.
	 *
	 * @spec openspec/changes/archive/2026-11-20-call-log-personal-data-masking/specs/outbound-call-log/spec.md#requirement-personal-data-is-masked-before-a-body-is-logged-req-pdm-001
	 */
	private static function holdsMaskedValue(mixed $value): bool {
		if (is_string($value) === true) {
			return str_contains($value, PersonalDataFields::PLACEHOLDER);
		}

		if (is_array($value) === false) {
			return false;
		}

		foreach ($value as $item) {
			if (self::holdsMaskedValue(value: $item) === true) {
				return true;
			}
		}

		return false;
	}//end holdsMaskedValue()

}//end class

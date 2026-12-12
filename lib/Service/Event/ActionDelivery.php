<?php

/**
 * One event message delivered to a subscription's action.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Event;

use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The event message, the subscription data it is delivered under, the
 * subscription's action and the active trace, as EventService hands them to
 * the dispatcher of the action's kind.
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscription-s-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
 */
final class ActionDelivery {

	/**
	 * Holds the values of one action delivery.
	 *
	 * @param ObjectEntity               $message          The event message being delivered.
	 * @param array                      $subscriptionData The subscription's data (retry policy and the like).
	 * @param array                      $action           The subscription's action configuration.
	 * @param ExecutionTraceContext|null $trace            The active execution trace, when any.
	 */
	public function __construct(
		public readonly ObjectEntity $message,
		public readonly array $subscriptionData,
		public readonly array $action,
		public readonly ?ExecutionTraceContext $trace = null,
	) {
	}//end __construct()

	/**
	 * The correlation id of the delivery request the message carries, or '' for ordinary event traffic.
	 *
	 * The calling app's correlation id (dossiq sends the case uuid) becomes the call log's `traceId`,
	 * so the app finds its calls with the call log's traceId filter.
	 *
	 * @param ObjectEntity $message The event message.
	 *
	 * @return string The correlation id, '' when the message is no delivery request.
	 *
	 * @spec openspec/specs/delivery-intake/spec.md#requirement-a-delivery-request-s-correlation-id-is-the-trace-id-of-the-calls-made-for-it
	 */
	public static function correlationIdOf(ObjectEntity $message): string {
		$payload = ($message->getObject()['payload'] ?? []);
		$correlationId = ($payload['data']['delivery']['correlationId'] ?? '');
		if (is_string($correlationId) === false) {
			return '';
		}

		return $correlationId;
	}//end correlationIdOf()

	/**
	 * The call configuration for a call made on this delivery's behalf: the delivery request's
	 * correlation id is written as the call log's `traceId`.
	 *
	 * @param ObjectEntity         $message The event message.
	 * @param array<string, mixed> $config  The call configuration.
	 *
	 * @return array<string, mixed> The configuration, with `logFields.traceId` when the message carries a correlation id.
	 *
	 * @spec openspec/specs/delivery-intake/spec.md#requirement-a-delivery-request-s-correlation-id-is-the-trace-id-of-the-calls-made-for-it
	 */
	public static function callConfig(ObjectEntity $message, array $config): array {
		$correlationId = self::correlationIdOf(message: $message);
		if ($correlationId !== '') {
			$config['logFields'] = ['traceId' => $correlationId] + (array)($config['logFields'] ?? []);
		}

		return $config;
	}//end callConfig()
}//end class

<?php

/**
 * Tests for ActionDelivery's correlation id hand-off to the call log.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Event;

use OCA\Integriq\Service\Event\ActionDelivery;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/delivery-intake/spec.md#requirement-a-delivery-request-s-correlation-id-is-the-trace-id-of-the-calls-made-for-it
 */
class ActionDeliveryTest extends TestCase {

	/**
	 * A message with the given stored data.
	 *
	 * @param array<string, mixed> $data The message data.
	 *
	 * @return ObjectEntity The message.
	 */
	private function message(array $data): ObjectEntity {
		$message = new ObjectEntity();
		$message->setObject($data);

		return $message;
	}//end message()

	/**
	 * A delivery request's correlation id becomes the call log's traceId.
	 *
	 * @spec openspec/specs/delivery-intake/spec.md#scenario-a-deliverys-call-carries-its-correlation-id
	 *
	 * @return void
	 */
	public function testDeliveryCorrelationIdBecomesTheCallLogTraceId(): void {
		$message = $this->message(['payload' => ['data' => ['delivery' => ['sourceApp' => 'dossiq', 'correlationId' => 'case-uuid-1']]]]);

		$config = ActionDelivery::callConfig(message: $message, config: ['json' => ['a' => 1]]);

		$this->assertSame(['a' => 1], $config['json']);
		$this->assertSame(['traceId' => 'case-uuid-1'], $config['logFields']);
	}//end testDeliveryCorrelationIdBecomesTheCallLogTraceId()

	/**
	 * Fields the caller already names the call by are kept.
	 *
	 * @return void
	 */
	public function testExistingLogFieldsAreKept(): void {
		$message = $this->message(['payload' => ['data' => ['delivery' => ['correlationId' => 'c-1']]]]);

		$config = ActionDelivery::callConfig(message: $message, config: ['logFields' => ['mcpMethod' => 'tools/call']]);

		$this->assertSame(['traceId' => 'c-1', 'mcpMethod' => 'tools/call'], $config['logFields']);
	}//end testExistingLogFieldsAreKept()

	/**
	 * Ordinary event traffic carries no caller traceId.
	 *
	 * @spec openspec/specs/delivery-intake/spec.md#scenario-ordinary-traffic-keeps-the-engines-trace-id
	 *
	 * @return void
	 */
	public function testOrdinaryTrafficCarriesNoTraceId(): void {
		$config = ActionDelivery::callConfig(message: $this->message(['payload' => ['data' => ['x' => 1]]]), config: ['json' => []]);
		$this->assertArrayNotHasKey('logFields', $config);

		$this->assertSame('', ActionDelivery::correlationIdOf(message: $this->message([])));
		$this->assertSame('', ActionDelivery::correlationIdOf(message: $this->message(['payload' => ['data' => ['delivery' => ['correlationId' => 42]]]])));
	}//end testOrdinaryTrafficCarriesNoTraceId()
}//end class

<?php

/**
 * Unit tests for RegistrationRefusal: the refusal codes and the answer on the command.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Registration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/submission-registration/spec.md#requirement-an-app-registers-a-submission-through-one-typed-command-req-sreg-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registration;

use OCA\Integriq\Service\Registration\RegistrationRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A refusal carries a code, a retry flag, a message and the outside status.
 */
#[CoversClass(RegistrationRefusal::class)]
class RegistrationRefusalTest extends TestCase {

	public function testARefusalAnswersWithItsCodeFlagMessageAndStatus(): void {
		$refusal = new RegistrationRefusal(reason: RegistrationRefusal::MAPPING_FAILED, retryable: false, message: 'no mapping', status: 422);

		self::assertSame(RegistrationRefusal::MAPPING_FAILED, $refusal->getReason());
		self::assertFalse($refusal->isRetryable());
		self::assertSame('no mapping', $refusal->getMessage());
		self::assertSame(
			['ok' => false, 'code' => 'mapping-failed', 'retryable' => false, 'message' => 'no mapping', 'status' => 422],
			$refusal->toAnswer()
		);
	}//end testARefusalAnswersWithItsCodeFlagMessageAndStatus()

	public function testWithoutAnOutsideAnswerTheStatusIsNull(): void {
		$refusal = new RegistrationRefusal(reason: RegistrationRefusal::NOT_ALLOWED, retryable: true, message: 'later');

		self::assertNull($refusal->toAnswer()['status']);
		self::assertTrue($refusal->isRetryable());
	}//end testWithoutAnOutsideAnswerTheStatusIsNull()

	public function testStepsAreNoneUntilAttached(): void {
		$refusal = new RegistrationRefusal(reason: RegistrationRefusal::UNKNOWN_TARGET, retryable: false, message: 'x');

		self::assertNull($refusal->getSteps());
		$steps = [['step' => 'zaak', 'url' => 'https://zaken.example/z-1']];
		self::assertSame($refusal, $refusal->withSteps($steps));
		self::assertSame($steps, $refusal->getSteps());
	}//end testStepsAreNoneUntilAttached()

	/**
	 * Outside statuses and the refusal they give.
	 *
	 * @return array<string,array{0:int,1:string,2:bool,3:string}>
	 */
	public static function statuses(): array {
		return [
			'server error' => [500, RegistrationRefusal::SOURCE_UNAVAILABLE, true, 'The outside system answered 500: boom'],
			'gateway timeout' => [504, RegistrationRefusal::SOURCE_UNAVAILABLE, true, 'The outside system answered 504: boom'],
			'too many requests' => [429, RegistrationRefusal::SOURCE_UNAVAILABLE, true, 'The outside system answered 429: boom'],
			'no answer' => [0, RegistrationRefusal::SOURCE_UNAVAILABLE, true, 'The outside system answered 0: boom'],
			'bad request' => [400, RegistrationRefusal::OUTSIDE_REFUSED, false, 'The outside system refused with 400: boom'],
			'forbidden' => [403, RegistrationRefusal::OUTSIDE_REFUSED, false, 'The outside system refused with 403: boom'],
			'last client error' => [499, RegistrationRefusal::OUTSIDE_REFUSED, false, 'The outside system refused with 499: boom'],
		];
	}//end statuses()

	#[DataProvider('statuses')]
	public function testAnOutsideStatusIsUnavailableOrRefused(int $status, string $reason, bool $retryable, string $message): void {
		$refusal = RegistrationRefusal::fromStatus($status, 'boom');

		self::assertSame(
			['ok' => false, 'code' => $reason, 'retryable' => $retryable, 'message' => $message, 'status' => $status],
			$refusal->toAnswer()
		);
	}//end testAnOutsideStatusIsUnavailableOrRefused()
}//end class

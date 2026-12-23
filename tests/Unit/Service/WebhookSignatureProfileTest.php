<?php

/**
 * Tests for WebhookSignatureProfile.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\WebhookSignatureProfile;
use PHPUnit\Framework\TestCase;

/**
 * Where a delivery carries its signature and what was signed, per scheme.
 *
 * @spec openspec/changes/sessionless-credentials-broker-contracts/specs/jira-tempo-sync/spec.md#requirement-sessionless-credential-use-goes-through-openregisters-public-broker-contracts
 */
class WebhookSignatureProfileTest extends TestCase {
	/**
	 * A hub-style header loses its prefix and is matched case-insensitively.
	 *
	 * @return void
	 */
	public function testAHubSignatureIsReadWithoutItsPrefix(): void {
		$parts = (new WebhookSignatureProfile())->partsOf(scheme: 'jira', delivery: ['scheme' => 'jira', 'body' => '{}', 'headers' => ['X-Hub-Signature' => ' SHA256=ABCD ']]);

		self::assertSame(expected: ['message' => '{}', 'given' => 'abcd', 'selectors' => ['jsonMember:webhookSecret', 'plain']], actual: $parts);
	}//end testAHubSignatureIsReadWithoutItsPrefix()

	/**
	 * A timestamped scheme signs the body plus the timestamp, and refuses without one.
	 *
	 * @return void
	 */
	public function testATimestampedSchemeSignsBodyAndTimestamp(): void {
		$headers = ['Tempo-Signature' => 'abcd', 'Tempo-Timestamp' => '1700000000'];
		$parts   = (new WebhookSignatureProfile())->partsOf(scheme: 'tempo', delivery: ['scheme' => 'tempo', 'body' => '{}', 'headers' => $headers]);

		self::assertSame(expected: '{}1700000000', actual: $parts['message'] ?? null);
		self::assertSame(expected: ['anyJsonValue', 'plain'], actual: $parts['selectors'] ?? null);
		self::assertNull(actual: (new WebhookSignatureProfile())->partsOf(scheme: 'tempo', delivery: ['scheme' => 'tempo', 'body' => '{}', 'headers' => ['Tempo-Signature' => 'abcd']]));
	}//end testATimestampedSchemeSignsBodyAndTimestamp()

	/**
	 * An unknown scheme, a missing header or a missing prefix gives nothing to check.
	 *
	 * @return void
	 */
	public function testNothingToCheckIsNull(): void {
		self::assertNull(actual: (new WebhookSignatureProfile())->partsOf(scheme: 'other', delivery: ['scheme' => 'other', 'body' => '{}', 'headers' => ['X-Hub-Signature' => 'sha256=ab']]));
		self::assertNull(actual: (new WebhookSignatureProfile())->partsOf(scheme: 'github', delivery: ['scheme' => 'github', 'body' => '{}', 'headers' => []]));
		self::assertNull(actual: (new WebhookSignatureProfile())->partsOf(scheme: 'github', delivery: ['scheme' => 'github', 'body' => '{}', 'headers' => ['X-Hub-Signature-256' => 'ab']]));
	}//end testNothingToCheckIsNull()
}//end class

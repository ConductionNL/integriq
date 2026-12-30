<?php

/**
 * Unit tests for ReplayableRequest
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Outbound\Call
 *
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Call;

use OCA\Integriq\Outbound\Call\ReplayableRequest;
use OCA\Integriq\Service\Security\PersonalDataFields;
use PHPUnit\Framework\TestCase;

/**
 * Whether a logged outbound call still holds what a replay needs.
 */
class ReplayableRequestTest extends TestCase {

	public function testAKeptReplayRequestAlwaysCounts(): void {
		$record = ['replayRequest' => ['method' => 'POST', 'body' => 'x'], 'bodyExpiredAt' => '2026-12-01'];

		$this->assertTrue(ReplayableRequest::isKept($record, []));
	}

	public function testAnEmptyReplayRequestDoesNotCount(): void {
		$this->assertFalse(ReplayableRequest::isKept(['replayRequest' => []], []));
	}

	public function testAnEmptyRequestIsNotKept(): void {
		$this->assertFalse(ReplayableRequest::isKept([], []));
	}

	public function testARequestWithAMaskedValueIsNotKept(): void {
		$request = ['method' => 'GET', 'headers' => ['Authorization' => ['Bearer ' . PersonalDataFields::PLACEHOLDER]]];

		$this->assertFalse(ReplayableRequest::isKept([], $request));
	}

	public function testAReadMethodIsKeptWithoutABody(): void {
		$this->assertTrue(ReplayableRequest::isKept([], ['method' => 'get', 'url' => 'https://example.test/a']));
		$this->assertTrue(ReplayableRequest::isKept([], ['method' => 'HEAD', 'url' => 'https://example.test/a']));
	}

	public function testAWriteWithABodyIsKeptUntilItsBodyExpires(): void {
		$request = ['method' => 'POST', 'json' => ['a' => 1]];

		$this->assertTrue(ReplayableRequest::isKept([], $request));
		$this->assertFalse(ReplayableRequest::isKept(['bodyExpiredAt' => '2026-12-01'], $request));
	}

	public function testAWriteWhoseBodyWasNotCapturedIsNotKept(): void {
		$this->assertFalse(ReplayableRequest::isKept(['bodyCaptured' => false], ['method' => 'POST', 'body' => 'x']));
	}

	public function testAWriteWithoutABodyIsKeptOnlyWhenTheCaptureSaysSo(): void {
		$request = ['method' => 'POST', 'url' => 'https://example.test/a'];

		$this->assertFalse(ReplayableRequest::isKept([], $request));
		$this->assertTrue(ReplayableRequest::isKept(['bodyCaptured' => true], $request));
	}

	public function testTheMethodDefaultsToAWrite(): void {
		$this->assertFalse(ReplayableRequest::isKept([], ['url' => 'https://example.test/a']));
	}
}

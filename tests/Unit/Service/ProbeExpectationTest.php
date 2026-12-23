<?php

/**
 * Tests for ProbeExpectation.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ProbeExpectation;
use PHPUnit\Framework\TestCase;

/**
 * The connection-test probe: its steps, its expected field and its empty settings.
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-the-connection-test-uses-the-sources-probe-req-src-probe
 */
class ProbeExpectationTest extends TestCase {
	/**
	 * A source test outcome with a status and a JSON body.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $body   The response body.
	 *
	 * @return array<string, mixed>
	 */
	private static function answer(int $status, string $body): array {
		return ['outcome' => 'response', 'statusCode' => $status, 'result' => ['response' => ['body' => $body]]];
	}//end answer()

	/**
	 * Without probeSteps the one probe is probeEndpoint with probeExpect; an absolute endpoint falls back to the root.
	 *
	 * @return void
	 */
	public function testSingleStepFromProbeEndpoint(): void {
		$probe  = new ProbeExpectation();
		$source = ['configuration' => ['probeEndpoint' => ' /rest/api/3/myself ', 'probeExpect' => ['bodyHas' => ' accountId ']]];
		self::assertSame(
			expected: [['endpoint' => '/rest/api/3/myself', 'method' => 'GET', 'bodyHas' => 'accountId']],
			actual: $probe->steps(source: $source)
		);
		self::assertSame(expected: '', actual: $probe->endpoint(source: ['configuration' => ['probeEndpoint' => 'https://evil.example/x']]));
		self::assertSame(expected: '', actual: $probe->endpoint(source: ['configuration' => ['probeEndpoint' => '//evil.example/x']]));
		self::assertSame(expected: '', actual: $probe->endpoint(source: ['configuration' => 'not-an-array']));
		self::assertSame(expected: [['endpoint' => '', 'method' => 'GET', 'bodyHas' => null]], actual: $probe->steps(source: null));
	}//end testSingleStepFromProbeEndpoint()

	/**
	 * Configured steps keep their order, upper-case the method, read expect.bodyHas and drop non-relative endpoints.
	 *
	 * @return void
	 */
	public function testConfiguredSteps(): void {
		$steps = [
			['endpoint' => '/user', 'method' => ' post '],
			'not-a-step',
			['endpoint' => 'https://elsewhere.example/'],
			['endpoint' => '/orgs/x', 'expect' => ['bodyHas' => 'login']],
			['endpoint' => '/repos', 'bodyHas' => '  '],
		];
		$result = (new ProbeExpectation())->steps(source: ['configuration' => ['probeSteps' => $steps]]);
		self::assertSame(
			expected: [
				['endpoint' => '/user', 'method' => 'POST', 'bodyHas' => null],
				['endpoint' => '/orgs/x', 'method' => 'GET', 'bodyHas' => 'login'],
				['endpoint' => '/repos', 'method' => 'GET', 'bodyHas' => null],
			],
			actual: $result
		);
	}//end testConfiguredSteps()

	/**
	 * A 2xx answer without the expected field names it; a carried field, an error answer or no expectation does not.
	 *
	 * @return void
	 */
	public function testMissingField(): void {
		$probe  = new ProbeExpectation();
		$source = ['configuration' => ['probeExpect' => ['bodyHas' => 'accountId']]];
		self::assertSame(expected: 'accountId', actual: $probe->missingField(source: $source, test: self::answer(status: 200, body: '{"name":"x"}')));
		self::assertSame(expected: 'accountId', actual: $probe->missingField(source: $source, test: self::answer(status: 302, body: '{"accountId":""}')));
		self::assertNull(actual: $probe->missingField(source: $source, test: self::answer(status: 200, body: '{"accountId":"5b10"}')));
		self::assertNull(actual: $probe->missingField(source: $source, test: self::answer(status: 404, body: '')));
		self::assertNull(actual: $probe->missingField(source: $source, test: ['outcome' => 'unreachable', 'statusCode' => 200]));
		self::assertNull(actual: $probe->missingField(source: [], test: self::answer(status: 200, body: '{}')));
	}//end testMissingField()

	/**
	 * The first empty source setting in an endpoint template is named; filled settings are not.
	 *
	 * @return void
	 */
	public function testEmptySetting(): void {
		$probe    = new ProbeExpectation();
		$endpoint = '/orgs/{{ source.configuration.org }}/repos/{{source.configuration.repo}}';
		self::assertSame(
			expected: 'source.configuration.org',
			actual: $probe->emptySetting(endpoint: $endpoint, source: ['configuration' => ['org' => '  ', 'repo' => 'r']])
		);
		self::assertSame(
			expected: 'source.configuration.repo',
			actual: $probe->emptySetting(endpoint: $endpoint, source: ['configuration' => ['org' => 'acme']])
		);
		self::assertNull(actual: $probe->emptySetting(endpoint: $endpoint, source: ['configuration' => ['org' => 'acme', 'repo' => 7]]));
		self::assertSame(expected: 'source.configuration.org', actual: $probe->emptySetting(endpoint: $endpoint, source: 'not-an-array'));
		self::assertNull(actual: $probe->emptySetting(endpoint: '/plain', source: null));
	}//end testEmptySetting()
}//end class

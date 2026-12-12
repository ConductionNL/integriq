<?php

/**
 * Unit tests for ConnectAccountPrompt.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-user-without-a-connected-account-is-sent-to-connect-it-req-puoa-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConnectAccountPrompt;
use OCA\Integriq\Http\ProblemResponse;
use OCA\Integriq\Service\PerUserAccountNotConnectedException;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The connect prompt names the provider and the broker's connect start.
 */
#[CoversClass(ConnectAccountPrompt::class)]
#[UsesClass(ProblemResponse::class)]
#[UsesClass(PerUserAccountNotConnectedException::class)]
final class ConnectAccountPromptTest extends TestCase {

	/**
	 * The prompt over a URL generator that records what it is asked for.
	 *
	 * @param array<int, array{0: string, 1: array<string, string>}> $asked Collects the routes asked for.
	 *
	 * @return ConnectAccountPrompt
	 */
	private function prompt(array &$asked): ConnectAccountPrompt {
		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			function (string $route, array $parameters = []) use (&$asked): string {
				$asked[] = [$route, $parameters];
				return 'https://cloud.example.nl/connect';
			}
		);

		return new ConnectAccountPrompt(urlGenerator: $urls);
	}//end prompt()

	/**
	 * 401, the connect type, the provider, the connect URL and the request id.
	 *
	 * @return void
	 */
	public function testTheAnswerIsA401ConnectProblem(): void {
		$asked = [];
		$response = $this->prompt(asked: $asked)->respond(
			exception: new PerUserAccountNotConnectedException(provider: 'google'),
			returnUrl: 'https://cloud.example.nl/apps/agenda',
			instance: 'req-7'
		);

		$this->assertSame(expected: 401, actual: $response->getStatus());
		$document = $response->getData();
		$this->assertSame(expected: 'https://integriq.nl/problems/connect-account-required', actual: $document['type']);
		$this->assertSame(expected: 'Connect your account first', actual: $document['title']);
		$this->assertSame(expected: 401, actual: $document['status']);
		$this->assertSame(expected: 'google', actual: $document['provider']);
		$this->assertSame(expected: 'https://cloud.example.nl/connect', actual: $document['connectUrl']);
		$this->assertSame(expected: 'req-7', actual: $document['instance']);
		$this->assertSame(
			expected: [
				[
					'openregister.credentialOauth2.start',
					[
						'provider' => 'google',
						'scope' => 'personal',
						'allowedApps' => ['integriq'],
						'returnUrl' => 'https://cloud.example.nl/apps/agenda',
					],
				],
			],
			actual: $asked
		);
	}//end testTheAnswerIsA401ConnectProblem()

	/**
	 * Without a return URL the connect start carries none.
	 *
	 * @return void
	 */
	public function testWithoutAReturnUrlNoneIsSent(): void {
		$asked = [];
		$this->prompt(asked: $asked)->connectUrl(provider: 'microsoft', returnUrl: '');

		$this->assertSame(
			expected: [['openregister.credentialOauth2.start', ['provider' => 'microsoft', 'scope' => 'personal', 'allowedApps' => ['integriq']]]],
			actual: $asked
		);
	}//end testWithoutAReturnUrlNoneIsSent()
}//end class

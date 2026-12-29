<?php

/**
 * Unit tests: the live secret values of a call are found and scrubbed from a body.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-req-006-calllog-request-response-redaction-before-persistence
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\SecretValueScrubber;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Secret values are collected from the request and replaced wherever a body echoes them.
 */
#[CoversClass(\OCA\Integriq\Service\Call\SecretValueScrubber::class)]
class SecretValueScrubberTest extends TestCase
{

	private SecretValueScrubber $scrubber;

	/**
	 * Build the scrubber over the real registry.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->scrubber = new SecretValueScrubber(registry: new SensitiveFieldRegistry());
	}//end setUp()

	/**
	 * Header, basic-auth password, parameter and URL secrets are all collected.
	 *
	 * @return void
	 */
	public function testSecretValuesAreCollectedFromEveryPartOfTheRequest(): void {
		$config = [
			'headers'     => ['Authorization' => 'Bearer tok-1234', 'Accept' => 'application/json'],
			'auth'        => ['stackiq', 'pw-98765'],
			'query'       => ['password' => 'q-secret'],
			'form_params' => ['client_secret' => 'f-secret'],
		];

		$values = $this->scrubber->collectSecretValues(config: $config, url: 'https://x.test/a?api_key=u-secret&page=2');

		$this->assertEqualsCanonicalizing(
			['Bearer tok-1234', 'pw-98765', 'q-secret', 'f-secret', 'u-secret'],
			$values
		);
		$this->assertNotContains('stackiq', $values);
	}//end testSecretValuesAreCollectedFromEveryPartOfTheRequest()

	/**
	 * Short values and repeats are not worth scrubbing.
	 *
	 * @return void
	 */
	public function testShortAndRepeatedValuesAreDropped(): void {
		$config = ['query' => ['password' => 'abc'], 'form_params' => ['token' => 'longer-value']];

		$values = $this->scrubber->collectSecretValues(config: $config, url: 'https://x.test/a?token=longer-value');

		$this->assertSame(['longer-value'], $values);
	}//end testShortAndRepeatedValuesAreDropped()

	/**
	 * A basic-auth string, not a pair, is taken whole.
	 *
	 * @return void
	 */
	public function testABasicAuthStringIsTakenWhole(): void {
		$values = $this->scrubber->collectSecretValues(config: ['auth' => 'plain-credential'], url: 'https://x.test/a');

		$this->assertSame(['plain-credential'], $values);
	}//end testABasicAuthStringIsTakenWhole()

	/**
	 * A value is flattened to strings: nested arrays walk, scalars cast, anything else is dropped.
	 *
	 * @return void
	 */
	public function testValuesAreFlattenedToStrings(): void {
		$this->assertSame(['a', 'b', '3'], $this->scrubber->flattenSecretValue(value: ['a', ['b', 3, null]]));
		$this->assertSame(['12'], $this->scrubber->flattenSecretValue(value: 12));
		$this->assertSame([], $this->scrubber->flattenSecretValue(value: null));
	}//end testValuesAreFlattenedToStrings()

	/**
	 * Every echoed secret is replaced, and a Bearer or Basic credential is replaced bare too.
	 *
	 * @return void
	 */
	public function testEchoedSecretsAreReplacedIncludingTheBareCredential(): void {
		$body = 'sent Bearer tok-1234, then tok-1234 alone and pw-98765';

		$scrubbed = $this->scrubber->redactSecretValuesFromString(body: $body, secretValues: ['Bearer tok-1234', 'pw-98765']);

		$this->assertSame('sent ***REDACTED***, then ***REDACTED*** alone and ***REDACTED***', $scrubbed);
	}//end testEchoedSecretsAreReplacedIncludingTheBareCredential()

	/**
	 * An empty body, no secrets, or an empty secret leave the body as it was.
	 *
	 * @return void
	 */
	public function testNothingToScrubLeavesTheBodyAlone(): void {
		$this->assertSame('', $this->scrubber->redactSecretValuesFromString(body: '', secretValues: ['abcd']));
		$this->assertSame('body', $this->scrubber->redactSecretValuesFromString(body: 'body', secretValues: []));
		$this->assertSame('body', $this->scrubber->redactSecretValuesFromString(body: 'body', secretValues: ['']));
	}//end testNothingToScrubLeavesTheBodyAlone()
}//end class

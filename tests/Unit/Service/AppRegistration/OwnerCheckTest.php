<?php

/**
 * Tests for the owner check before an app registration leaves for the provider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\AppRegistration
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

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use InvalidArgumentException;
use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every outcome of the owner lookup, with a fake HTTP client: no live provider is called.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
 */
final class OwnerCheckTest extends TestCase {
	/**
	 * The rule a registration configures.
	 */
	private const RULE = [
		'url'    => 'https://api.example.test/users/example-org',
		'field'  => 'type',
		'equals' => 'Organization',
		'label'  => 'Example',
	];

	/**
	 * The URL the fake client was asked for.
	 *
	 * @var string
	 */
	private string $asked = '';

	/**
	 * An organisation passes, and the lookup is a short, unauthenticated GET of the rendered URL.
	 *
	 * @return void
	 */
	public function testAnOrganisationPasses(): void {
		$this->check(status: 200, body: '{"login":"example-org","type":"Organization"}')->assert(rule: self::RULE, owner: 'example-org');

		$this->assertSame(expected: self::RULE['url'], actual: $this->asked);
	}//end testAnOrganisationPasses()

	/**
	 * A personal account is refused, naming the owner and the provider.
	 *
	 * @return void
	 */
	public function testAPersonalAccountIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('example-user is a personal Example account, not an organisation.');

		$this->check(status: 200, body: '{"login":"example-user","type":"User"}')->assert(rule: self::RULE, owner: 'example-user');
	}//end testAPersonalAccountIsRefused()

	/**
	 * An owner that does not exist is refused.
	 *
	 * @return void
	 */
	public function testAMissingOwnerIsRefused(): void {
		$this->expectExceptionMessage('No organisation called nobody exists.');

		$this->check(status: 404, body: '{"message":"Not Found"}')->assert(rule: self::RULE, owner: 'nobody');
	}//end testAMissingOwnerIsRefused()

	/**
	 * A rate limit or a server error refuses: the check fails closed.
	 *
	 * @return void
	 */
	public function testARateLimitRefuses(): void {
		$this->expectExceptionMessage('Could not check the organisation example-org, try again.');

		$this->check(status: 403, body: '{"message":"API rate limit exceeded"}')->assert(rule: self::RULE, owner: 'example-org');
	}//end testARateLimitRefuses()

	/**
	 * A timeout refuses: the check fails closed.
	 *
	 * @return void
	 */
	public function testATimeoutRefuses(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new RuntimeException('timed out'));
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);

		$this->expectExceptionMessage('Could not check the organisation example-org, try again.');

		(new OwnerCheck(clients: $clients))->assert(rule: self::RULE, owner: 'example-org');
	}//end testATimeoutRefuses()

	/**
	 * A 200 without the field refuses, and a lookup URL that is not https is never called.
	 *
	 * @return void
	 */
	public function testAnAnswerWithoutTheFieldOrAPlainUrlRefuses(): void {
		try {
			$this->check(status: 200, body: '{"login":"example-org"}')->assert(rule: self::RULE, owner: 'example-org');
			$this->fail(message: 'An answer without the field passed.');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString(needle: 'not an organisation', haystack: $exception->getMessage());
		}

		$this->asked = '';
		$this->expectExceptionMessage('Could not check the organisation');
		try {
			$this->check(status: 200, body: '{"type":"Organization"}')->assert(rule: ['url' => 'http://api.example.test/users/x'] + self::RULE, owner: 'x');
		} finally {
			$this->assertSame(expected: '', actual: $this->asked);
		}
	}//end testAnAnswerWithoutTheFieldOrAPlainUrlRefuses()

	/**
	 * The check over a fake client that answers once.
	 *
	 * @param int    $status The status.
	 * @param string $body   The body.
	 *
	 * @return OwnerCheck
	 */
	private function check(int $status, string $body): OwnerCheck {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options) use ($response): IResponse {
			$this->asked = $url;
			$this->assertSame(expected: 5, actual: $options['timeout']);
			$this->assertArrayNotHasKey(key: 'headers', array: $options);

			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);

		return new OwnerCheck(clients: $clients);
	}//end check()
}//end class

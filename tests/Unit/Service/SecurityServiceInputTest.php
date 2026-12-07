<?php

/**
 * Unit tests for SecurityService's input handling: sanitizeInput's length cap,
 * validateLoginCredentials' refusals of path characters in a username and of
 * an over-long password, and getClientIpAddress' choice between forwarded
 * headers and the remote address.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/user-management-and-login/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SecurityService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Input sanitising, credential validation and client-IP selection.
 */
#[CoversClass(SecurityService::class)]
final class SecurityServiceInputTest extends TestCase {

	/**
	 * A service over a no-op cache.
	 *
	 * @return SecurityService
	 */
	private function service(): SecurityService {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($this->createMock(ICache::class));

		return new SecurityService($factory, $this->createMock(LoggerInterface::class));
	}//end service()

	/**
	 * Input longer than the limit is cut to it after trimming, before encoding.
	 *
	 * @return void
	 */
	public function testSanitizeInputCutsToTheMaximumLength(): void {
		$service = $this->service();

		$this->assertSame('abcde', $service->sanitizeInput(input: '  abcdefghij  ', maxLength: 5));
		$this->assertSame('abc', $service->sanitizeInput(input: ' abc ', maxLength: 5));
		$this->assertSame(['abc', 7], $service->sanitizeInput(input: ['abcdef', 7], maxLength: 3));
		// The cut is made before HTML encoding, so an encoded entity may exceed the limit.
		$this->assertSame('a&amp;', $service->sanitizeInput(input: 'a&b', maxLength: 2));
	}//end testSanitizeInputCutsToTheMaximumLength()

	/**
	 * A username with a slash or backslash is refused.
	 *
	 * @param string $username The username.
	 *
	 * @return void
	 */
	#[DataProvider('pathUsernames')]
	public function testUsernameWithPathCharactersIsRefused(string $username): void {
		$this->assertSame(
			['valid' => false, 'error' => 'Username contains invalid characters'],
			$this->service()->validateLoginCredentials(['username' => $username, 'password' => 'secret'])
		);
	}//end testUsernameWithPathCharactersIsRefused()

	/**
	 * Usernames carrying a path separator.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function pathUsernames(): array {
		return [
			'slash'     => ['../admin'],
			'backslash' => ['domain\\alice'],
		];
	}//end pathUsernames()

	/**
	 * A password over 1000 bytes is refused; one of exactly 1000 is passed through untouched.
	 *
	 * @return void
	 */
	public function testOverlongPasswordIsRefused(): void {
		$service = $this->service();

		$this->assertSame(
			['valid' => false, 'error' => 'Password is too long'],
			$service->validateLoginCredentials(['username' => 'alice', 'password' => str_repeat('x', 1001)])
		);

		$password = str_repeat('<', 1000);
		$this->assertSame(
			['valid' => true, 'credentials' => ['username' => 'alice', 'password' => $password]],
			$service->validateLoginCredentials(['username' => ' alice ', 'password' => $password])
		);
	}//end testOverlongPasswordIsRefused()

	/**
	 * A request whose headers are answered from `$headers`, with the given remote address.
	 *
	 * @param array<string, string> $headers The headers present.
	 * @param string                $remote  The remote address.
	 *
	 * @return IRequest
	 */
	private function request(array $headers, string $remote = '10.0.0.5'): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getRemoteAddress')->willReturn($remote);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => ($headers[$name] ?? ''));

		return $request;
	}//end request()

	/**
	 * The first public IP in the first forwarded header that has one wins; private, reserved and malformed values are skipped.
	 *
	 * @param array<string, string> $headers  The headers present.
	 * @param string                $expected The address chosen.
	 *
	 * @return void
	 */
	#[DataProvider('forwardedHeaders')]
	public function testClientIpAddress(array $headers, string $expected): void {
		$this->assertSame($expected, $this->service()->getClientIpAddress($this->request($headers)));
	}//end testClientIpAddress()

	/**
	 * Header sets and the address they yield.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public static function forwardedHeaders(): array {
		return [
			'no headers: remote address'          => [[], '10.0.0.5'],
			'first of a forwarded list'           => [['HTTP_X_FORWARDED_FOR' => ' 203.0.113.7 , 198.51.100.2'], '203.0.113.7'],
			'cloudflare before x-forwarded-for'   => [['HTTP_CF_CONNECTING_IP' => '198.51.100.9', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'], '198.51.100.9'],
			'private value skipped for next one'  => [['HTTP_CF_CONNECTING_IP' => '192.168.1.1', 'HTTP_X_REAL_IP' => '2a00:1450::1'], '2a00:1450::1'],
			'reserved and garbage: remote kept'   => [['HTTP_X_FORWARDED_FOR' => '127.0.0.1', 'HTTP_FORWARDED' => 'for=203.0.113.7'], '10.0.0.5'],
			'only first entry of a list is tried' => [['HTTP_X_FORWARDED_FOR' => '10.1.1.1, 203.0.113.7'], '10.0.0.5'],
		];
	}//end forwardedHeaders()
}//end class

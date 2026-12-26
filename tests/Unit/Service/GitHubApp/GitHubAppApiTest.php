<?php

/**
 * Tests for the signed GitHub GET of the GitHub App connection.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\GitHubApp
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

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\GitHubApp\GitHubAppApi;
use OCA\Integriq\Service\GitHubApp\GitHubAppTokenProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * GitHubAppApi signs a GET as the App or as the installation and accepts only 200 with a JSON object.
 * The token provider is final, so a real one runs with a throwaway RSA key.
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppApiTest extends TestCase {
	/**
	 * The throwaway private key.
	 *
	 * @var string
	 */
	private static string $pem = '';

	/**
	 * Generate the throwaway key once.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($key, self::$pem);
	}//end setUpBeforeClass()

	/**
	 * A real token provider whose own HTTP client mints the installation token "inst-token".
	 *
	 * @return GitHubAppTokenProvider
	 */
	private function tokens(): GitHubAppTokenProvider {
		$http = $this->createMock(originalClassName: ClientInterface::class);
		$http->method('request')->willReturn(
			new Response(201, [], (string) json_encode(['token' => 'inst-token', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]))
		);

		return new GitHubAppTokenProvider(
			http: $http,
			credential: ['appId' => '77', 'installationId' => '88', 'privateKeyPem' => self::$pem]
		);
	}//end tokens()

	/**
	 * An HTTP client that answers every request with the given status and body and records the request.
	 *
	 * @param int                 $status The status.
	 * @param string              $body   The body.
	 * @param array<string,mixed> $seen   Filled with method, url and options of the last request.
	 *
	 * @return ClientInterface
	 */
	private function http(int $status, string $body, array &$seen=[]): ClientInterface {
		$http = $this->createMock(originalClassName: ClientInterface::class);
		$http->method('request')->willReturnCallback(
			static function (string $method, string $url, array $options) use ($status, $body, &$seen): Response {
				$seen = ['method' => $method, 'url' => $url, 'options' => $options];
				return new Response($status, [], $body);
			}
		);

		return $http;
	}//end http()

	/**
	 * As the App, the GET carries a JWT issued by the App id and returns the decoded object.
	 *
	 * @return void
	 */
	public function testAsAppSendsTheAppJwtAndDecodesTheObject(): void {
		$seen = [];
		$api  = new GitHubAppApi(http: $this->http(status: 200, body: '{"id":77,"slug":"integriq"}', seen: $seen), tokens: $this->tokens());

		$this->assertSame(expected: ['id' => 77, 'slug' => 'integriq'], actual: $api->asApp(path: '/app'));
		$this->assertSame(expected: 'GET', actual: $seen['method']);
		$this->assertSame(expected: 'https://api.github.com/app', actual: $seen['url']);
		$this->assertFalse(condition: $seen['options']['http_errors']);
		$this->assertSame(expected: 'application/vnd.github+json', actual: $seen['options']['headers']['Accept']);

		$auth = $seen['options']['headers']['Authorization'];
		$this->assertStringStartsWith(prefix: 'Bearer ', string: $auth);
		$parts = explode('.', substr($auth, 7));
		$this->assertCount(expectedCount: 3, haystack: $parts);
		$claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
		$this->assertSame(expected: '77', actual: $claims['iss']);
	}//end testAsAppSendsTheAppJwtAndDecodesTheObject()

	/**
	 * As the installation, the GET carries the installation token.
	 *
	 * @return void
	 */
	public function testAsInstallationSendsTheInstallationToken(): void {
		$seen = [];
		$api  = new GitHubAppApi(http: $this->http(status: 200, body: '{"total_count":2}', seen: $seen), tokens: $this->tokens());

		$this->assertSame(expected: ['total_count' => 2], actual: $api->asInstallation(path: '/installation/repositories'));
		$this->assertSame(expected: 'https://api.github.com/installation/repositories', actual: $seen['url']);
		$this->assertSame(expected: 'Bearer inst-token', actual: $seen['options']['headers']['Authorization']);
	}//end testAsInstallationSendsTheInstallationToken()

	/**
	 * Any status but 200 is an error that names the status and not the token.
	 *
	 * @return void
	 */
	public function testANon200AnswerNamesTheStatus(): void {
		$api = new GitHubAppApi(http: $this->http(status: 404, body: '{"message":"Not Found"}'), tokens: $this->tokens());

		try {
			$api->asInstallation(path: '/repos/x/y');
			$this->fail(message: 'a 404 was accepted');
		} catch (RuntimeException $e) {
			$this->assertSame(expected: 'GitHub answered HTTP 404.', actual: $e->getMessage());
			$this->assertStringNotContainsString(needle: 'inst-token', haystack: $e->getMessage());
		}
	}//end testANon200AnswerNamesTheStatus()

	/**
	 * A 201 is not a 200 either.
	 *
	 * @return void
	 */
	public function testA201IsRefused(): void {
		$api = new GitHubAppApi(http: $this->http(status: 201, body: '{}'), tokens: $this->tokens());

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'HTTP 201');
		$api->asApp(path: '/app');
	}//end testA201IsRefused()

	/**
	 * A body that is not JSON is refused.
	 *
	 * @return void
	 */
	public function testInvalidJsonIsRefused(): void {
		$api = new GitHubAppApi(http: $this->http(status: 200, body: 'not json'), tokens: $this->tokens());

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'GitHub answered invalid JSON.');
		$api->asApp(path: '/app');
	}//end testInvalidJsonIsRefused()

	/**
	 * JSON that is not an object is refused.
	 *
	 * @return void
	 */
	public function testJsonWithoutAnObjectIsRefused(): void {
		$api = new GitHubAppApi(http: $this->http(status: 200, body: '"just a string"'), tokens: $this->tokens());

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'GitHub answered without an object.');
		$api->asApp(path: '/app');
	}//end testJsonWithoutAnObjectIsRefused()
}//end class

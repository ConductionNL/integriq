<?php

/**
 * Unit tests for the Decos token request of the authentication service.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 *
 * @spec openspec/specs/authentication-twig/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Service\AuthenticationService;
use PHPUnit\Framework\TestCase;
use Twig\Loader\ArrayLoader;

/**
 * The Decos token comes from the field tokenLocation names, or from `token`.
 */
class AuthenticationServiceDecosTokenTest extends TestCase {

	private const URL = 'https://8.8.8.8/token';

	/**
	 * Build a service whose client answers with the given body and records its requests.
	 *
	 * @param string $body The response body.
	 * @param array  $history Filled with the requests sent.
	 *
	 * @return AuthenticationService
	 */
	private function serviceAnswering(string $body, array &$history): AuthenticationService {
		$stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
		$stack->push(Middleware::history($history));

		return new AuthenticationService(new ArrayLoader([]), null, new Client(['handler' => $stack]));
	}//end serviceAnswering()

	/**
	 * The token comes from the field tokenLocation names and tokenUrl is not posted.
	 *
	 * @return void
	 */
	public function testTheTokenComesFromTheFieldTokenLocationNames(): void {
		$history = [];
		$service = $this->serviceAnswering('{"access":"t1"}', $history);

		$token = $service->fetchDecosToken(
			['tokenUrl' => self::URL, 'tokenLocation' => 'access', 'username' => 'u', 'password' => 'p']
		);

		$this->assertSame('t1', $token);
		$this->assertCount(1, $history);
		$request = $history[0]['request'];
		$this->assertSame('POST', $request->getMethod());
		$this->assertSame(self::URL, (string)$request->getUri());
		$this->assertSame(
			['tokenLocation' => 'access', 'username' => 'u', 'password' => 'p'],
			json_decode((string)$request->getBody(), true)
		);
	}//end testTheTokenComesFromTheFieldTokenLocationNames()

	/**
	 * Without tokenLocation the token field is used and no warning is raised.
	 *
	 * @return void
	 */
	public function testWithoutTokenLocationTheTokenFieldIsUsed(): void {
		$history = [];
		$service = $this->serviceAnswering('{"token":"t2"}', $history);

		$warnings = [];
		set_error_handler(
			function (int $no, string $message) use (&$warnings): bool {
				$warnings[] = $message;
				return true;
			}
		);
		try {
			$token = $service->fetchDecosToken(['tokenUrl' => self::URL, 'username' => 'u']);
		} finally {
			restore_error_handler();
		}

		$this->assertSame('t2', $token);
		$this->assertSame([], $warnings);
	}//end testWithoutTokenLocationTheTokenFieldIsUsed()
}//end class

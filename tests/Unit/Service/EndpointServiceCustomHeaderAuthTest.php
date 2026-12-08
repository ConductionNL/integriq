<?php

/**
 * Unit tests for the custom `configuration.authentication.header` lookup in
 * `EndpointService::processAuthenticationRule()`.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Consumer\OpenRegisterCredentialBridge;
use OCA\Integriq\Service\EndpointService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * PHP's SAPI folds a request header into an `HTTP_`-prefixed `$_SERVER` key by
 * uppercasing it and turning every `-` into `_`. `EndpointService::getHeaders()`
 * strips the prefix and lowercases, so the headers bag keys `X-Corsa-Secret`
 * as `x_corsa_secret`. Other producers (a mapping rule rewriting `headers`)
 * may key it hyphenated. The configured header name and the bag keys are both
 * folded to one shape, so the lookup matches whichever producer built the bag.
 */
final class EndpointServiceCustomHeaderAuthTest extends TestCase {

	/**
	 * The credential checks.
	 *
	 * @var OpenRegisterCredentialBridge&MockObject
	 */
	private OpenRegisterCredentialBridge&MockObject $authorizationService;

	/**
	 * The service under test, built without its constructor.
	 *
	 * @var EndpointService
	 */
	private EndpointService $service;

	/**
	 * Build the service with a bridge double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if (class_exists('OC\AppFramework\Http') === false) {
			$this->markTestSkipped(
				message: 'Requires OC\AppFramework\Http (stubbed by tests/bootstrap.php when Nextcloud is absent).'
			);
		}

		$this->authorizationService = $this->createMock(originalClassName: OpenRegisterCredentialBridge::class);

		$reflection = new ReflectionClass(EndpointService::class);
		$this->service = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('authorizationService')->setValue($this->service, $this->authorizationService);

	}//end setUp()

	/**
	 * Invoke the private rule processor.
	 *
	 * @param array $authentication The rule's `configuration.authentication` block.
	 * @param array $data           The pipeline data.
	 *
	 * @return array|JSONResponse The rule's verdict.
	 */
	private function process(array $authentication, array $data=[]): array|JSONResponse {
		$rule = new ObjectEntity();
		$rule->setObject(['configuration' => ['authentication' => $authentication]]);

		$method = (new ReflectionClass(EndpointService::class))->getMethod('processAuthenticationRule');

		return $method->invoke($this->service, $rule, $data);

	}//end process()

	/**
	 * The `apikey` block for the `X-Corsa-Secret` header.
	 *
	 * @return array<string, mixed>
	 */
	private function corsaSecret(): array {
		return [
			'type'   => 'apikey',
			'header' => 'X-Corsa-Secret',
			'keys'   => ['s3cr3t' => 'bct'],
		];

	}//end corsaSecret()

	/**
	 * The bag built by `EndpointService::getHeaders()` from a server array
	 * carrying `HTTP_X_CORSA_SECRET` (what a real `X-Corsa-Secret` request
	 * becomes) is matched. This pins the coupling between the bag's key shape
	 * and the authentication lookup, which a hand-built bag does not.
	 *
	 * @return void
	 */
	public function testAHyphenatedCustomHeaderMatchesTheBagBuiltByGetHeaders(): void {
		$this->authorizationService->expects($this->once())
			->method('authorizeApiKey')
			->with('s3cr3t', ['s3cr3t' => 'bct']);

		$server = [
			'HTTP_X_CORSA_SECRET' => 's3cr3t',
			'HTTP_ACCEPT'         => 'application/json',
			'REQUEST_METHOD'      => 'GET',
		];

		$getHeaders = (new ReflectionClass(EndpointService::class))->getMethod('getHeaders');
		$headers = $getHeaders->invoke($this->service, $server, true);

		$result = $this->process(authentication: $this->corsaSecret(), data: ['headers' => $headers]);

		$this->assertIsArray(actual: $result);

	}//end testAHyphenatedCustomHeaderMatchesTheBagBuiltByGetHeaders()

	/**
	 * A bag keyed with hyphens (for example by a `mapping` rule rewriting
	 * `headers`) is matched too: the bag keys are folded the same way as the
	 * configured header name.
	 *
	 * @return void
	 */
	public function testAHyphenatedBagKeyMatchesTheConfiguredHeader(): void {
		$this->authorizationService->expects($this->once())
			->method('authorizeApiKey')
			->with('s3cr3t', ['s3cr3t' => 'bct']);

		$result = $this->process(
			authentication: $this->corsaSecret(),
			data: ['headers' => ['X-Corsa-Secret' => 's3cr3t']]
		);

		$this->assertIsArray(actual: $result);

	}//end testAHyphenatedBagKeyMatchesTheConfiguredHeader()

	/**
	 * A genuinely missing header still answers 403: the fold narrows the key
	 * mismatch, it does not loosen the header-presence guard.
	 *
	 * @return void
	 */
	public function testAMissingCustomHeaderStill403s(): void {
		$this->authorizationService->expects($this->never())->method('authorizeApiKey');

		$result = $this->process(authentication: $this->corsaSecret(), data: ['headers' => ['x_other_secret' => 's3cr3t']]);

		$this->assertInstanceOf(expected: JSONResponse::class, actual: $result);
		$this->assertSame(expected: 403, actual: $result->getStatus());

	}//end testAMissingCustomHeaderStill403s()

	/**
	 * The default (unconfigured) `Authorization` header has no hyphen to fold
	 * and is still read.
	 *
	 * @return void
	 */
	public function testTheDefaultAuthorizationHeaderStillWorksUnconfigured(): void {
		$this->authorizationService->expects($this->once())
			->method('authorizeApiKey')
			->with('Bearer abc', ['Bearer abc' => 'bct']);

		$result = $this->process(
			authentication: ['type' => 'apikey', 'keys' => ['Bearer abc' => 'bct']],
			data: ['headers' => ['authorization' => 'Bearer abc']]
		);

		$this->assertIsArray(actual: $result);

	}//end testTheDefaultAuthorizationHeaderStillWorksUnconfigured()
}//end class

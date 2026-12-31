<?php

/**
 * Unit tests: the call log never carries a credential.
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

use OCA\Integriq\Service\Call\SecretRedactor;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The config copy and the URL lose their secrets; the caller's own config is untouched.
 */
#[CoversClass(\OCA\Integriq\Service\Call\SecretRedactor::class)]
class SecretRedactorTest extends TestCase
{

	private const MASK = '***REDACTED***';

	private SecretRedactor $redactor;

	/**
	 * Build the redactor over the real registry.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->redactor = new SecretRedactor(registry: new SensitiveFieldRegistry());
	}//end setUp()

	/**
	 * Credential headers, whatever their case, and the basic-auth pair are masked.
	 *
	 * @return void
	 */
	public function testCredentialHeadersAndBasicAuthAreMasked(): void {
		$config = [
			'headers' => ['AUTHORIZATION' => 'Bearer abc123', 'Cookie' => 's=1', 'Accept' => 'application/json'],
			'auth'    => ['user', 'pass'],
		];

		$redacted = $this->redactor->redactSecretsFromConfig(config: $config);

		$this->assertSame(self::MASK, $redacted['headers']['AUTHORIZATION']);
		$this->assertSame(self::MASK, $redacted['headers']['Cookie']);
		$this->assertSame('application/json', $redacted['headers']['Accept']);
		$this->assertSame(self::MASK, $redacted['auth']);
	}//end testCredentialHeadersAndBasicAuthAreMasked()

	/**
	 * Secret-named headers outside the fixed list are masked too.
	 *
	 * @return void
	 */
	public function testASecretNamedHeaderIsMasked(): void {
		$redacted = $this->redactor->redactSecretsFromConfig(config: ['headers' => ['X-Api-Key' => 'k-123456']]);

		$this->assertSame(self::MASK, $redacted['headers']['X-Api-Key']);
	}//end testASecretNamedHeaderIsMasked()

	/**
	 * Secret-named query and form parameters are masked, the others stay.
	 *
	 * @return void
	 */
	public function testSecretParametersAreMaskedAndOthersStay(): void {
		$config = [
			'query'       => ['password' => 'hunter22', 'page' => '2'],
			'form_params' => ['client_secret' => 'abcdef', 'name' => 'x'],
		];

		$redacted = $this->redactor->redactSecretsFromConfig(config: $config);

		$this->assertSame(self::MASK, $redacted['query']['password']);
		$this->assertSame('2', $redacted['query']['page']);
		$this->assertSame(self::MASK, $redacted['form_params']['client_secret']);
		$this->assertSame('x', $redacted['form_params']['name']);
	}//end testSecretParametersAreMaskedAndOthersStay()

	/**
	 * The TLS certificate and key paths are masked, and the input is left alone.
	 *
	 * @return void
	 */
	public function testTlsPathsAreMaskedAndTheInputIsNotTouched(): void {
		$config = ['cert' => '/etc/c.pem', 'ssl_key' => '/etc/k.pem', 'headers' => ['Authorization' => 'Bearer t0ken']];

		$redacted = $this->redactor->redactSecretsFromConfig(config: $config);

		$this->assertSame(self::MASK, $redacted['cert']);
		$this->assertSame(self::MASK, $redacted['ssl_key']);
		$this->assertSame('/etc/c.pem', $config['cert']);
		$this->assertSame('Bearer t0ken', $config['headers']['Authorization']);
	}//end testTlsPathsAreMaskedAndTheInputIsNotTouched()

	/**
	 * A config without secrets comes back as it was.
	 *
	 * @return void
	 */
	public function testAConfigWithoutSecretsIsUnchanged(): void {
		$config = ['headers' => ['Accept' => 'text/plain'], 'query' => ['page' => '1'], 'timeout' => 5];

		$this->assertSame($config, $this->redactor->redactSecretsFromConfig(config: $config));
	}//end testAConfigWithoutSecretsIsUnchanged()

	/**
	 * Only the secret values of a URL's query string are masked.
	 *
	 * @return void
	 */
	public function testASecretQueryValueInTheUrlIsMasked(): void {
		$url = $this->redactor->redactSecretsFromUrl(url: 'https://x.test/a?api_key=zzz999&page=2');

		$this->assertStringContainsString('api_key=' . rawurlencode(self::MASK), $url);
		$this->assertStringContainsString('page=2', $url);
		$this->assertStringNotContainsString('zzz999', $url);
	}//end testASecretQueryValueInTheUrlIsMasked()

	/**
	 * A URL without a query, or without a secret in it, is returned verbatim.
	 *
	 * @return void
	 */
	public function testAUrlWithoutSecretsIsReturnedVerbatim(): void {
		$this->assertSame('https://x.test/a', $this->redactor->redactSecretsFromUrl(url: 'https://x.test/a'));
		$this->assertSame('https://x.test/a?', $this->redactor->redactSecretsFromUrl(url: 'https://x.test/a?'));
		$this->assertSame('https://x.test/a?page=2&q=b+c', $this->redactor->redactSecretsFromUrl(url: 'https://x.test/a?page=2&q=b+c'));
	}//end testAUrlWithoutSecretsIsReturnedVerbatim()
}//end class

<?php

/**
 * A live Berichtenbox source names its certificate by reference; the key never leaves the mTLS transport.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Adapters\Berichtenbox
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Adapters\Berichtenbox;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxValidatieClient;
use OCA\Integriq\Service\DigitalPost\BerichtenboxSourceSettings;
use OCA\Integriq\Service\Mtls\MtlsCertificateBundle;
use OCA\Integriq\Service\Mtls\MtlsConfigResolver;
use OCA\Integriq\Service\Mtls\MtlsTransportService;
use OCA\Integriq\Service\Security\EgressGuard;
use OCA\Integriq\Tests\Unit\Service\Lti\Support\AesTestCrypto;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * REQ-DPA-008: the subscription check resolves the encrypted certificate through the mTLS transport.
 *
 * @spec openspec/specs/digital-post-adapter/spec.md#scenario-a-send-names-a-certificate-reference-not-a-key
 */
#[CoversClass(BerichtenboxValidatieClient::class)]
#[CoversClass(BerichtenboxSourceSettings::class)]
class BerichtenboxCertificateReferenceTest extends TestCase {

	private const ANSWER = '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><ValidateAbonnementenResponse xmlns="http://schemas.rdw.nl/GEB/BerichtenboxValidatieService/2009/01">'
		. '<ValidateAbonnementenResult xmlns:a="http://schemas.rdw.nl/GEB/BerichtenboxValidatieService/Types/2009/01">'
		. '<a:Abonnement><a:klant xmlns:b="http://schemas.rdw.nl/GEB/Shared/Types/2009/01"><b:Key>999993653</b:Key><b:Rol>Burger</b:Rol></a:klant><a:isBerichtSturen>true</a:isBerichtSturen></a:Abonnement>'
		. '</ValidateAbonnementenResult></ValidateAbonnementenResponse></s:Body></s:Envelope>';

	private string $certificatePem = '';

	private string $privateKeyPem = '';

	/** @var array<string,mixed> */
	private array $source = [];

	/**
	 * A throwaway certificate, stored encrypted on a live source that names it by fingerprint.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'integriq test sender', 'serialNumber' => '00000001234567890000'], $key);
		$certificate = openssl_csr_sign($csr, null, $key, 30);
		openssl_x509_export($certificate, $this->certificatePem);
		openssl_pkey_export($key, $this->privateKeyPem);

		$crypto = new AesTestCrypto();
		$this->source = [
			'slug' => 'berichtenbox',
			'configuration' => [
				'wusEndpoint' => 'https://wus.example/BerichtenboxValidatieService',
				'senderOin' => '00000001234567890000',
				'certificateRef' => 'sha256:' . openssl_x509_fingerprint($this->certificatePem, 'sha256'),
				'authentication' => [
					'mode' => 'mtls',
					'mtls' => [
						'encryptedCertificate' => $crypto->encrypt($this->certificatePem),
						'encryptedPrivateKey' => $crypto->encrypt($this->privateKeyPem),
					],
				],
			],
		];
	}//end setUp()

	/**
	 * The subscription check hands the decrypted certificate to the mTLS transport and nowhere else.
	 *
	 * @return void
	 */
	public function testTheCertificateTravelsOnlyAsTransportMaterial(): void {
		$captured = [];
		$transport = $this->createMock(MtlsTransportService::class);
		$transport->expects($this->once())->method('request')->willReturnCallback(
			function (Client $client, string $method, string $url, array $options, MtlsCertificateBundle $bundle) use (&$captured): Response {
				$captured = ['url' => $url, 'options' => $options, 'bundle' => $bundle];
				return new Response(200, [], self::ANSWER);
			}
		);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('wus.example');
		$client = new BerichtenboxValidatieClient(new Client(), new MtlsConfigResolver(new AesTestCrypto()), $transport, new EgressGuard($appConfig));

		$answers = $client->check(['999993653'], 'BESLUIT', $this->source['configuration']);

		$this->assertSame(['999993653' => true], $answers);
		$this->assertSame($this->certificatePem, $captured['bundle']->certificatePem, 'The stored certificate is resolved for the TLS client certificate.');
		$this->assertSame($this->privateKeyPem, $captured['bundle']->privateKeyPem);

		$arguments = json_encode([$captured['url'], $captured['options']], JSON_UNESCAPED_SLASHES);
		foreach ($this->secrets() as $label => $secret) {
			$this->assertStringNotContainsString($secret, (string)$arguments, 'The ' . $label . ' is not in the call arguments.');
		}
	}//end testTheCertificateTravelsOnlyAsTransportMaterial()

	/**
	 * The source as the API answers it names the certificate reference and carries no certificate material.
	 *
	 * @return void
	 */
	public function testTheSourceAnswerNamesTheReferenceAndNoMaterial(): void {
		$settings = new BerichtenboxSourceSettings(
			new MtlsConfigResolver(new AesTestCrypto()),
			new AesTestCrypto(),
			$this->createStub(IL10N::class),
			$this->createStub(IAppConfig::class)
		);

		$described = $settings->describe($this->source);

		$this->assertSame($this->source['configuration']['certificateRef'], $described['certificateRef']);
		$this->assertTrue($described['certificate']['usable']);
		$this->assertSame('integriq test sender', $described['certificate']['subject']);

		$answer = (string)json_encode($described, JSON_UNESCAPED_SLASHES);
		foreach ($this->secrets() as $label => $secret) {
			$this->assertStringNotContainsString($secret, $answer, 'The ' . $label . ' is not in the source answer.');
		}
	}//end testTheSourceAnswerNamesTheReferenceAndNoMaterial()

	/**
	 * Every form of the certificate material that must not leak: the PEM bodies and the stored ciphertexts.
	 *
	 * @return array<string,string>
	 */
	private function secrets(): array {
		$mtls = $this->source['configuration']['authentication']['mtls'];

		return [
			'certificate' => self::pemBody($this->certificatePem),
			'private key' => self::pemBody($this->privateKeyPem),
			'encrypted certificate' => $mtls['encryptedCertificate'],
			'encrypted private key' => $mtls['encryptedPrivateKey'],
		];
	}//end secrets()

	/**
	 * The first base64 line of a PEM, which any copy of it contains whatever its wrapping.
	 *
	 * @param string $pem The PEM.
	 *
	 * @return string
	 */
	private static function pemBody(string $pem): string {
		return explode("\n", trim($pem))[1];
	}//end pemBody()
}//end class

<?php

/**
 * The SAML Service Provider adapter's refusals of incomplete metadata and of
 * toolkit settings it cannot build, on both the login and the callback side.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp\Adapter;

use OCA\Integriq\Auth\Idp\Adapter\IdpAdapterServices;
use OCA\Integriq\Auth\Idp\Adapter\SamlServiceProviderAdapter;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use OCA\Integriq\Auth\Idp\IdpSecretSeam;
use OCA\Integriq\Auth\Idp\TrustLevelMapper;
use OCA\Integriq\Exception\IdpAssertionException;
use OCA\Integriq\Tests\Fixtures\Idp\SamlStubIdentityProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
 */
#[CoversClass(SamlServiceProviderAdapter::class)]
#[UsesClass(IdpAdapterServices::class)]
#[UsesClass(IdpRegistration::class)]
#[UsesClass(TrustLevelMapper::class)]
class SamlServiceProviderAdapterTail2Test extends TestCase {

	private const ENTITY_ID = 'https://nc.example/index.php/apps/integriq/api/idp/metadata/org-x/digid';

	private const ACS = 'https://nc.example/index.php/apps/integriq/api/idp/digid/callback';

	/**
	 * The stub, kept for the class: generating its keys is the slow part.
	 *
	 * @var SamlStubIdentityProvider|null
	 */
	private static ?SamlStubIdentityProvider $idp = null;

	/**
	 * The shared stub identity provider.
	 *
	 * @return SamlStubIdentityProvider
	 */
	private static function idp(): SamlStubIdentityProvider {
		return self::$idp ??= new SamlStubIdentityProvider(spEntityId: self::ENTITY_ID, acsUrl: self::ACS);
	}

	/**
	 * An adapter whose metadata address answers the given XML.
	 *
	 * @param string $metadata The metadata.
	 * @param string $entityId Our EntityID.
	 * @param bool   $decrypt  Whether the registration names a decryption credential.
	 *
	 * @return SamlServiceProviderAdapter
	 */
	private function adapter(string $metadata, string $entityId = self::ENTITY_ID, bool $decrypt = false): SamlServiceProviderAdapter {
		$seam = $this->createMock(originalClassName: IdpSecretSeam::class);
		$seam->method('read')->willReturnCallback(
			static fn (string $registration, string $organisation, string $role, string $reference): string => $role === 'decryption'
				? self::idp()->spDecryptionCredential()
				: self::idp()->spSigningCredential()
		);
		$response = $this->createMock(originalClassName: IResponse::class);
		$response->method('getBody')->willReturn($metadata);
		$client = $this->createMock(originalClassName: IClient::class);
		$client->method('get')->willReturn($response);
		$http = $this->createMock(originalClassName: IClientService::class);
		$http->method('newClient')->willReturn($client);

		$credentials = ['signing' => 'cred-signing'];
		if ($decrypt === true) {
			$credentials['decryption'] = 'cred-decryption';
		}

		return new SamlServiceProviderAdapter(
			registration: new IdpRegistration(
				id: 'reg-1',
				data: [
					'organisation' => 'org-x',
					'provider' => 'digid',
					'kind' => 'saml-sp',
					'enabled' => true,
					'idpMetadataUrl' => 'https://broker.example/metadata.xml',
					'subjectMapping' => ['bsn' => 'urn:broker:attribute:bsn'],
					'credentials' => $credentials,
				]
			),
			services: new IdpAdapterServices(secrets: $seam, http: $http, trust: new TrustLevelMapper()),
			entityId: $entityId,
			acsUrl: self::ACS
		);
	}

	/**
	 * Metadata without any sign-on service refuses the login; the toolkit build wraps the refusal.
	 *
	 * @return void
	 */
	public function testMetadataWithoutASignOnServiceIsRefused(): void {
		$metadata = (string)preg_replace('#<md:SingleSignOnService[^>]*/>#', '', self::idp()->metadata());

		$this->expectException(exception: IdpAssertionException::class);
		$this->expectExceptionMessage(message: 'The AuthnRequest could not be built (OCA\Integriq\Exception\IdpAssertionException)');
		$this->adapter(metadata: $metadata)->beginAuthentication(['relayState' => 'state-1']);
	}

	/**
	 * Metadata without a signing certificate is refused on the callback, with its own message.
	 *
	 * @return void
	 */
	public function testMetadataWithoutASigningCertificateIsRefused(): void {
		$metadata = (string)preg_replace('#<md:KeyDescriptor.*?</md:KeyDescriptor>#s', '', self::idp()->metadata());

		$this->expectException(exception: IdpAssertionException::class);
		$this->expectExceptionMessage(message: 'carries no signing certificate');
		$this->adapter(metadata: $metadata)->readAssertion(['SAMLResponse' => base64_encode('<x/>')]);
	}

	/**
	 * On the callback, a metadata refusal passes through unchanged.
	 *
	 * @return void
	 */
	public function testACallbackRethrowsTheMetadataRefusal(): void {
		$metadata = (string)preg_replace('#<md:SingleSignOnService[^>]*/>#', '', self::idp()->metadata());

		$this->expectException(exception: IdpAssertionException::class);
		$this->expectExceptionMessage(message: 'offers no HTTP Redirect sign-on service');
		$this->adapter(metadata: $metadata, decrypt: true)->readAssertion(['SAMLResponse' => base64_encode('<x/>')]);
	}

	/**
	 * On the callback, settings the toolkit rejects become a refusal naming the toolkit's error.
	 *
	 * @return void
	 */
	public function testACallbackRefusesSettingsTheToolkitRejects(): void {
		$this->expectException(exception: IdpAssertionException::class);
		$this->expectExceptionMessage(message: 'The SAML settings of the registration are refused (OneLogin\Saml2\Error)');
		$this->adapter(metadata: self::idp()->metadata(), entityId: '')->readAssertion(['SAMLResponse' => base64_encode('<x/>')]);
	}
}//end class

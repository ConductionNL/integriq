<?php

/**
 * A published registration answers with the metadata document of its kind, and only OIDC clients with a key publish a JWKS.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-every-sp-is-published-at-its-own-metadata-url-req-idpc-003
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\IdpMetadataService;
use OCA\Integriq\Auth\Idp\IdpPublication;
use OCA\Integriq\Auth\Idp\IdpPublicationInterface;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * What a registration publishes at its metadata and JWKS URLs.
 */
#[CoversClass(IdpPublication::class)]
final class IdpPublicationTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	/**
	 * The metadata service double.
	 *
	 * @var IdpMetadataService&MockObject
	 */
	private IdpMetadataService&MockObject $metadata;

	protected function setUp(): void {
		$this->metadata = $this->createMock(type: IdpMetadataService::class);
	}//end setUp()

	private function registration(array $data): IdpRegistration {
		return new IdpRegistration(id: 'r-1', data: $data);
	}//end registration()

	public function testAnUnpublishedRegistrationHasNoDocumentAndNoJwks(): void {
		$this->metadata->method('published')->willReturn(null);
		$publication = new IdpPublication(metadata: $this->metadata);

		$this->assertNull(actual: $publication->document(organisation: 'org', provider: 'entra'));
		$this->assertNull(actual: $publication->jwks(organisation: 'org', provider: 'entra'));
	}//end testAnUnpublishedRegistrationHasNoDocumentAndNoJwks()

	public function testASamlRegistrationPublishesItsServiceProviderMetadata(): void {
		$registration = $this->registration(data: ['kind' => IdpRegistration::KIND_SAML]);
		$this->metadata->method('published')->willReturn($registration);
		$this->metadata->expects($this->once())->method('samlMetadata')->with($registration)->willReturn('<EntityDescriptor/>');

		$document = (new IdpPublication(metadata: $this->metadata))->document(organisation: 'org', provider: 'entra');

		$this->assertSame(expected: ['type' => IdpPublicationInterface::DOCUMENT_SAML, 'body' => '<EntityDescriptor/>'], actual: $document);
	}//end testASamlRegistrationPublishesItsServiceProviderMetadata()

	public function testAnOidcRegistrationPublishesItsClientDocument(): void {
		$registration = $this->registration(data: ['kind' => IdpRegistration::KIND_OIDC]);
		$this->metadata->method('published')->willReturn($registration);
		$this->metadata->expects($this->once())->method('oidcClient')->with($registration)->willReturn(['client_name' => 'Portal']);

		$document = (new IdpPublication(metadata: $this->metadata))->document(organisation: 'org', provider: 'entra');

		$this->assertSame(expected: ['type' => IdpPublicationInterface::DOCUMENT_OIDC, 'body' => ['client_name' => 'Portal']], actual: $document);
	}//end testAnOidcRegistrationPublishesItsClientDocument()

	public function testARegistrationOfAnotherKindPublishesNoDocument(): void {
		$this->metadata->method('published')->willReturn($this->registration(data: ['kind' => 'ldap']));

		$this->assertNull(actual: (new IdpPublication(metadata: $this->metadata))->document(organisation: 'org', provider: 'entra'));
	}//end testARegistrationOfAnotherKindPublishesNoDocument()

	public function testAnOidcClientWithAKeyPublishesItsJwks(): void {
		$registration = $this->registration(data: ['kind' => IdpRegistration::KIND_OIDC, 'clientAuth' => 'private_key_jwt']);
		$this->metadata->method('published')->willReturn($registration);
		$this->metadata->expects($this->once())->method('jwks')->with($registration)->willReturn(['keys' => [['kid' => 'k1']]]);

		$jwks = (new IdpPublication(metadata: $this->metadata))->jwks(organisation: 'org', provider: 'entra');

		$this->assertSame(expected: ['keys' => [['kid' => 'k1']]], actual: $jwks);
	}//end testAnOidcClientWithAKeyPublishesItsJwks()

	public function testAClientThatAuthenticatesWithASecretPublishesNoJwks(): void {
		$registration = $this->registration(data: ['kind' => IdpRegistration::KIND_OIDC, 'clientAuth' => 'client_secret_basic']);
		$this->metadata->method('published')->willReturn($registration);
		$this->metadata->expects($this->never())->method('jwks');

		$this->assertNull(actual: (new IdpPublication(metadata: $this->metadata))->jwks(organisation: 'org', provider: 'entra'));
	}//end testAClientThatAuthenticatesWithASecretPublishesNoJwks()

	public function testASamlRegistrationPublishesNoJwks(): void {
		$this->metadata->method('published')->willReturn($this->registration(data: ['kind' => IdpRegistration::KIND_SAML]));
		$this->metadata->expects($this->never())->method('jwks');

		$this->assertNull(actual: (new IdpPublication(metadata: $this->metadata))->jwks(organisation: 'org', provider: 'entra'));
	}//end testASamlRegistrationPublishesNoJwks()
}//end class

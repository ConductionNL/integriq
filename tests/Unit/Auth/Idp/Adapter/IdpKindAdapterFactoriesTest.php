<?php

/**
 * Integriq: the built-in adapter builder per identity-provider registration kind.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp\Adapter;

use OCA\Integriq\Auth\Idp\Adapter\IdpKindAdapterFactories;
use OCA\Integriq\Auth\Idp\Adapter\OidcRelyingPartyAdapter;
use OCA\Integriq\Auth\Idp\Adapter\OidcRelyingPartyAdapterFactory;
use OCA\Integriq\Auth\Idp\Adapter\SamlServiceProviderAdapter;
use OCA\Integriq\Auth\Idp\Adapter\SamlServiceProviderAdapterFactory;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for IdpKindAdapterFactories.
 */
#[CoversClass(\OCA\Integriq\Auth\Idp\Adapter\IdpKindAdapterFactories::class)]
final class IdpKindAdapterFactoriesTest extends TestCase {

	/**
	 * Each kind is built by its own factory; the builder hands the registration through.
	 *
	 * @return void
	 */
	public function testEachKindIsBuiltByItsOwnFactory(): void {
		$registration = new IdpRegistration(id: 'reg-1', data: []);
		$oidcAdapter = $this->createMock(OidcRelyingPartyAdapter::class);
		$samlAdapter = $this->createMock(SamlServiceProviderAdapter::class);

		$oidc = $this->createMock(OidcRelyingPartyAdapterFactory::class);
		$oidc->expects($this->once())->method('build')->with($registration)->willReturn($oidcAdapter);
		$saml = $this->createMock(SamlServiceProviderAdapterFactory::class);
		$saml->expects($this->once())->method('build')->with($registration)->willReturn($samlAdapter);

		$factories = new IdpKindAdapterFactories(oidc: $oidc, saml: $saml);

		$this->assertSame($oidcAdapter, ($factories->builder(IdpRegistration::KIND_OIDC))($registration));
		$this->assertSame($samlAdapter, ($factories->builder(IdpRegistration::KIND_SAML))($registration));
		$this->assertNull($factories->builder('unknown-kind'));
	}//end testEachKindIsBuiltByItsOwnFactory()

	/**
	 * Without the factories, no kind has a builder and there is no SP EntityID.
	 *
	 * @return void
	 */
	public function testWithoutFactoriesNothingIsBuilt(): void {
		$factories = new IdpKindAdapterFactories();

		$this->assertNull($factories->builder(IdpRegistration::KIND_OIDC));
		$this->assertNull($factories->builder(IdpRegistration::KIND_SAML));
		$this->assertNull($factories->spEntityId(new IdpRegistration(id: 'reg-1', data: [])));
	}//end testWithoutFactoriesNothingIsBuilt()

	/**
	 * The SP EntityID comes from the SAML factory.
	 *
	 * @return void
	 */
	public function testTheSpEntityIdComesFromTheSamlFactory(): void {
		$registration = new IdpRegistration(id: 'reg-1', data: []);
		$saml = $this->createMock(SamlServiceProviderAdapterFactory::class);
		$saml->method('entityId')->with($registration)->willReturn('https://sp.example.test/metadata');

		$this->assertSame('https://sp.example.test/metadata', (new IdpKindAdapterFactories(saml: $saml))->spEntityId($registration));
	}//end testTheSpEntityIdComesFromTheSamlFactory()
}//end class

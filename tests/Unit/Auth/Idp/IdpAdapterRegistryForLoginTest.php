<?php

/**
 * Unit tests for IdpAdapterRegistry::forLogin(): the adapter a browser login
 * starts and finishes through.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\GovernmentIdpAdapterInterface;
use OCA\Integriq\Auth\Idp\IdpAdapterRegistry;
use OCA\Integriq\Auth\Idp\IdpReadiness;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use OCA\Integriq\Auth\Idp\IdpRegistrationService;
use OCA\Integriq\Auth\Idp\LogGovernmentIdpAdapter;
use OCA\Integriq\Exception\IdpAssertionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A live bound adapter answers every organisation; otherwise the
 * organisation's ready registration decides, and an unknown organisation
 * gets the refusing Log adapter.
 */
#[CoversClass(\OCA\Integriq\Auth\Idp\IdpAdapterRegistry::class)]
#[UsesClass(\OCA\Integriq\Auth\Idp\LogGovernmentIdpAdapter::class)]
#[UsesClass(\OCA\Integriq\Auth\Idp\IdpReadiness::class)]
#[UsesClass(\OCA\Integriq\Auth\Idp\IdpRegistration::class)]
class IdpAdapterRegistryForLoginTest extends TestCase {

	/**
	 * The adapter the registration's kind builds.
	 *
	 * @var ScriptedGovernmentIdpAdapter
	 */
	private ScriptedGovernmentIdpAdapter $registered;

	/**
	 * Set up the adapter the registration's kind builds.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->registered = new ScriptedGovernmentIdpAdapter(providerId: 'digid');
	}//end setUp()

	/**
	 * A registry over one bound adapter and one ready saml-sp registration for gemeente-x.
	 *
	 * @param GovernmentIdpAdapterInterface $bound The adapter the container binds.
	 *
	 * @return IdpAdapterRegistry The registry.
	 */
	private function registry(GovernmentIdpAdapterInterface $bound): IdpAdapterRegistry {
		$registrations = $this->createMock(originalClassName: IdpRegistrationService::class);
		$registrations->method('find')->willReturnCallback(
			static function (string $organisation, string $provider): ?IdpRegistration {
				if ($organisation !== 'gemeente-x') {
					return null;
				}

				return new IdpRegistration(
					id: 'reg-' . $provider,
					data: ['organisation' => $organisation, 'provider' => $provider, 'kind' => 'saml-sp', 'enabled' => true]
				);
			}
		);
		$registrations->method('readiness')->willReturn(new IdpReadiness(status: IdpReadiness::READY));

		return new IdpAdapterRegistry(
			boundAdapter: $bound,
			logger: new NullLogger(),
			registrations: $registrations,
			kindAdapters: ['saml-sp' => fn (IdpRegistration $registration): GovernmentIdpAdapterInterface => $this->registered]
		);
	}//end registry()

	/**
	 * With the Log adapter bound, the organisation's ready registration answers.
	 *
	 * @return void
	 */
	public function testTheOrganisationsRegistrationAnswersWhenNothingLiveIsBound(): void {
		$registry = $this->registry(bound: new LogGovernmentIdpAdapter(logger: new NullLogger()));

		$this->assertSame(expected: $this->registered, actual: $registry->forLogin(organisation: 'gemeente-x', provider: 'digid'));
	}//end testTheOrganisationsRegistrationAnswersWhenNothingLiveIsBound()

	/**
	 * An organisation without a registration, or a login whose organisation
	 * is not known, gets the Log adapter, which refuses.
	 *
	 * @return void
	 */
	public function testAnUnknownOrganisationGetsTheRefusingAdapter(): void {
		$registry = $this->registry(bound: new LogGovernmentIdpAdapter(logger: new NullLogger()));

		foreach (['gemeente-y', ''] as $organisation) {
			$adapter = $registry->forLogin(organisation: $organisation, provider: 'digid');
			$this->assertInstanceOf(expected: LogGovernmentIdpAdapter::class, actual: $adapter);
			$this->assertSame(expected: 'digid', actual: $adapter->getProviderId());
			$this->assertFalse(condition: $adapter->isConfigured());
		}
	}//end testAnUnknownOrganisationGetsTheRefusingAdapter()

	/**
	 * A live adapter the container binds for the provider answers every
	 * organisation; one bound for another provider, or not live, does not.
	 *
	 * @return void
	 */
	public function testALiveBoundAdapterAnswersForItsProviderOnly(): void {
		$bound = new ScriptedGovernmentIdpAdapter(providerId: 'digid');
		$registry = $this->registry(bound: $bound);

		$this->assertSame(expected: $bound, actual: $registry->forLogin(organisation: '', provider: 'digid'));
		$this->assertSame(expected: $bound, actual: $registry->forLogin(organisation: 'gemeente-x', provider: 'digid'));
		$this->assertSame(expected: $this->registered, actual: $registry->forLogin(organisation: 'gemeente-x', provider: 'eherkenning'));

		$dormant = $this->registry(bound: new ScriptedGovernmentIdpAdapter(providerId: 'digid', configured: false));
		$this->assertSame(expected: $this->registered, actual: $dormant->forLogin(organisation: 'gemeente-x', provider: 'digid'));
	}//end testALiveBoundAdapterAnswersForItsProviderOnly()

	/**
	 * An unknown provider starts nothing, whatever the organisation.
	 *
	 * @return void
	 */
	public function testAnUnknownProviderIsRefused(): void {
		$registry = $this->registry(bound: new ScriptedGovernmentIdpAdapter(providerId: 'itsme'));

		$this->expectException(exception: IdpAssertionException::class);
		$this->expectExceptionMessage(message: 'Unknown identity provider, so no login starts.');
		$registry->forLogin(organisation: 'gemeente-x', provider: 'itsme');
	}//end testAnUnknownProviderIsRefused()
}//end class

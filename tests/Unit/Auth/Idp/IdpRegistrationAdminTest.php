<?php

/**
 * The registration admin builds the overview of every registration and runs the checks of one.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-beheer-authenticatie-configures-the-registrations-req-idpc-008
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\IdpBrokerConfigInterface;
use OCA\Integriq\Auth\Idp\IdpMetadataService;
use OCA\Integriq\Auth\Idp\IdpReadiness;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use OCA\Integriq\Auth\Idp\IdpRegistrationAdmin;
use OCA\Integriq\Auth\Idp\IdpRegistrationService;
use OCA\Integriq\Auth\Idp\IdpRegistrationTester;
use OCA\Integriq\Auth\Idp\IdpSecretSeam;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The overview rows, the trust floor and the per-registration checks.
 */
#[CoversClass(IdpRegistrationAdmin::class)]
final class IdpRegistrationAdminTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	/**
	 * The registration service double.
	 *
	 * @var IdpRegistrationService&MockObject
	 */
	private IdpRegistrationService&MockObject $registrations;

	/**
	 * The registration tester double.
	 *
	 * @var IdpRegistrationTester&MockObject
	 */
	private IdpRegistrationTester&MockObject $tester;

	/**
	 * The metadata service double.
	 *
	 * @var IdpMetadataService&MockObject
	 */
	private IdpMetadataService&MockObject $metadata;

	/**
	 * The broker configuration double.
	 *
	 * @var IdpBrokerConfigInterface&MockObject
	 */
	private IdpBrokerConfigInterface&MockObject $brokerConfig;

	/**
	 * The app manager double.
	 *
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		$this->registrations = $this->getMockBuilder(className: IdpRegistrationService::class)->disableOriginalConstructor()->getMock();
		$this->tester = $this->getMockBuilder(className: IdpRegistrationTester::class)->disableOriginalConstructor()->getMock();
		$this->metadata = $this->getMockBuilder(className: IdpMetadataService::class)->disableOriginalConstructor()->getMock();
		$this->brokerConfig = $this->createMock(type: IdpBrokerConfigInterface::class);
		$this->appManager = $this->createMock(type: IAppManager::class);
	}//end setUp()

	private function admin(): IdpRegistrationAdmin {
		return new IdpRegistrationAdmin(
			registrations: $this->registrations,
			tester: $this->tester,
			metadata: $this->metadata,
			brokerConfig: $this->brokerConfig,
			appManager: $this->appManager,
		);
	}//end admin()

	public function testTheOverviewReportsTheBrokerSwitchKeepiqAndOneRowPerRegistration(): void {
		$this->brokerConfig->method('isEnabled')->willReturn(true);
		$this->appManager->expects($this->once())->method('isEnabledForAnyone')->with(IdpSecretSeam::KEEPIQ_APP_ID)->willReturn(false);
		$registration = new IdpRegistration(
			id: 'r-1',
			data: ['label' => 'Gemeente', 'organisation' => 'org-1', 'provider' => 'digid', 'kind' => 'saml-sp', 'enabled' => true],
		);
		$this->registrations->method('all')->willReturn([$registration]);
		$this->registrations->method('readiness')->willReturn(new IdpReadiness(status: 'incomplete', reasons: ['No certificate.']));
		$this->metadata->method('metadataUrl')->willReturn('https://example.test/idp/org-1/digid');

		$overview = $this->admin()->overview();

		$this->assertTrue(condition: $overview['brokerEnabled']);
		$this->assertFalse(condition: $overview['keepiqAvailable']);
		$this->assertCount(expectedCount: 1, haystack: $overview['registrations']);
		$row = $overview['registrations'][0];
		$this->assertSame(expected: 'r-1', actual: $row['id']);
		$this->assertSame(expected: 'Gemeente', actual: $row['label']);
		$this->assertSame(expected: 'org-1', actual: $row['organisation']);
		$this->assertSame(expected: 'digid', actual: $row['provider']);
		$this->assertSame(expected: 'saml-sp', actual: $row['kind']);
		$this->assertTrue(condition: $row['enabled']);
		$this->assertSame(expected: 'incomplete', actual: $row['status']);
		$this->assertSame(expected: ['No certificate.'], actual: $row['reasons']);
		$this->assertSame(expected: 'https://example.test/idp/org-1/digid', actual: $row['metadataUrl']);
	}//end testTheOverviewReportsTheBrokerSwitchKeepiqAndOneRowPerRegistration()

	public function testAProviderWithATrustFloorShowsTheFloorAndItsLabel(): void {
		$this->registrations->method('all')->willReturn(
			[new IdpRegistration(id: 'r-1', data: ['provider' => 'digid', 'yiviTrust' => 'high'])]
		);
		$this->registrations->method('readiness')->willReturn(new IdpReadiness(status: 'ready'));
		$this->metadata->method('metadataUrl')->willReturn('');

		$trust = $this->admin()->overview()['registrations'][0]['trust'];

		$this->assertTrue(condition: $trust['floor']);
		$this->assertSame(expected: 'substantial', actual: $trust['level']);
		$this->assertNotSame(expected: '', actual: $trust['label']);
	}//end testAProviderWithATrustFloorShowsTheFloorAndItsLabel()

	public function testYiviHasNoFloorAndShowsTheTrustItIsConfiguredWith(): void {
		$this->registrations->method('all')->willReturn(
			[
				new IdpRegistration(id: 'r-1', data: ['provider' => 'yivi', 'yiviTrust' => 'high']),
				new IdpRegistration(id: 'r-2', data: ['provider' => 'yivi']),
			]
		);
		$this->registrations->method('readiness')->willReturn(new IdpReadiness(status: 'ready'));
		$this->metadata->method('metadataUrl')->willReturn('');

		$rows = $this->admin()->overview()['registrations'];

		$this->assertSame(expected: ['level' => 'high', 'floor' => false, 'label' => ''], actual: $rows[0]['trust']);
		$this->assertSame(expected: ['level' => 'low', 'floor' => false, 'label' => ''], actual: $rows[1]['trust']);
	}//end testYiviHasNoFloorAndShowsTheTrustItIsConfiguredWith()

	/**
	 * A Yivi registration saved without a trust is listed at `low` with its readiness.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/idp-broker-yivi/spec.md#scenario-an-administrator-adds-yivi-for-the-municipality
	 */
	public function testAnAdministratorAddsYiviAndSeesItAtLowWithItsReadiness(): void {
		$this->registrations->method('all')->willReturn(
			[
				new IdpRegistration(
					id: 'r-yivi',
					data: [
						'provider' => 'yivi',
						'kind' => 'oidc-rp',
						'issuer' => 'https://bridge.example.nl',
						'yiviAttributes' => [['id' => 'fullname'], ['id' => 'email']],
					]
				),
			]
		);
		$this->registrations->method('readiness')->willReturn(new IdpReadiness(status: 'ready'));
		$this->metadata->method('metadataUrl')->willReturn('');

		$row = $this->admin()->overview()['registrations'][0];

		$this->assertSame(expected: 'yivi', actual: $row['provider']);
		$this->assertSame(expected: 'low', actual: $row['trust']['level']);
		$this->assertSame(expected: 'ready', actual: $row['status']);
	}//end testAnAdministratorAddsYiviAndSeesItAtLowWithItsReadiness()

	public function testChecksRunTheTesterForTheRegistrationWithThatId(): void {
		$first = new IdpRegistration(id: 'r-1', data: []);
		$second = new IdpRegistration(id: 'r-2', data: []);
		$this->registrations->method('all')->willReturn([$first, $second]);
		$this->tester->expects($this->once())->method('run')->with($second)->willReturn(['checks' => [['name' => 'metadata', 'ok' => true]]]);

		$this->assertSame(
			expected: ['checks' => [['name' => 'metadata', 'ok' => true]]],
			actual: $this->admin()->checks(id: 'r-2')
		);
	}//end testChecksRunTheTesterForTheRegistrationWithThatId()

	public function testChecksForAnUnknownIdAreNull(): void {
		$this->registrations->method('all')->willReturn([new IdpRegistration(id: 'r-1', data: [])]);
		$this->tester->expects($this->never())->method('run');

		$this->assertNull(actual: $this->admin()->checks(id: 'nope'));
	}//end testChecksForAnUnknownIdAreNull()
}//end class

<?php

/**
 * The workspace adapter set routes an adapter id to its device adapter, or to Azure Virtual Desktop sessions.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\EndpointWorkspace
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-connectors-endpoint-workspace-adapters/tasks.md#task-2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\EndpointWorkspace;

use OCA\Integriq\Service\Adapter\EndpointWorkspace\AbstractWorkspaceAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\AzureVirtualDesktopAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\CitrixDaasAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\IntuneAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\JamfProAdapter;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\WorkspaceAdapterSet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Routing of an adapter id to the adapter that answers for it.
 */
#[CoversClass(WorkspaceAdapterSet::class)]
final class WorkspaceAdapterSetTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	/**
	 * The Intune adapter double.
	 *
	 * @var IntuneAdapter&MockObject
	 */
	private IntuneAdapter&MockObject $intune;

	/**
	 * The Jamf Pro adapter double.
	 *
	 * @var JamfProAdapter&MockObject
	 */
	private JamfProAdapter&MockObject $jamf;

	/**
	 * The Citrix DaaS adapter double.
	 *
	 * @var CitrixDaasAdapter&MockObject
	 */
	private CitrixDaasAdapter&MockObject $citrix;

	/**
	 * The Azure Virtual Desktop adapter double.
	 *
	 * @var AzureVirtualDesktopAdapter&MockObject
	 */
	private AzureVirtualDesktopAdapter&MockObject $avd;

	protected function setUp(): void {
		$this->intune = $this->getMockBuilder(className: IntuneAdapter::class)->disableOriginalConstructor()->getMock();
		$this->jamf = $this->getMockBuilder(className: JamfProAdapter::class)->disableOriginalConstructor()->getMock();
		$this->citrix = $this->getMockBuilder(className: CitrixDaasAdapter::class)->disableOriginalConstructor()->getMock();
		$this->avd = $this->getMockBuilder(className: AzureVirtualDesktopAdapter::class)->disableOriginalConstructor()->getMock();
		$this->intune->method('getId')->willReturn('intune');
		$this->jamf->method('getId')->willReturn('jamf-pro');
		$this->citrix->method('getId')->willReturn('citrix-daas');
		$this->avd->method('getId')->willReturn('azure-virtual-desktop');
	}//end setUp()

	private function set(): WorkspaceAdapterSet {
		return new WorkspaceAdapterSet(intune: $this->intune, jamfPro: $this->jamf, citrixDaas: $this->citrix, avd: $this->avd);
	}//end set()

	public function testAzureVirtualDesktopEntriesAreSessions(): void {
		$this->assertSame(expected: AbstractWorkspaceAdapter::KIND_SESSION, actual: $this->set()->kindOf(adapterId: 'azure-virtual-desktop'));
	}//end testAzureVirtualDesktopEntriesAreSessions()

	public function testADeviceAdapterAnswersWithItsOwnEntryKind(): void {
		$this->jamf->method('entryKind')->willReturn(AbstractWorkspaceAdapter::KIND_DEVICE);

		$this->assertSame(expected: AbstractWorkspaceAdapter::KIND_DEVICE, actual: $this->set()->kindOf(adapterId: 'jamf-pro'));
	}//end testADeviceAdapterAnswersWithItsOwnEntryKind()

	public function testAnUnknownAdapterHasNoKindAndNoEntries(): void {
		$this->avd->method('isEnabled')->willReturn(false);

		$this->assertNull(actual: $this->set()->kindOf(adapterId: 'nope'));
		$this->assertNull(actual: $this->set()->entriesOf(adapterId: 'nope', settings: []));
	}//end testAnUnknownAdapterHasNoKindAndNoEntries()

	public function testEntriesOfADeviceAdapterComeFromThatAdapter(): void {
		$entries = [['kind' => 'device', 'id' => 'd-1']];
		$this->citrix->expects($this->once())->method('listEntries')->with(['tenant' => 't1'])->willReturn($entries);

		$this->assertSame(expected: $entries, actual: $this->set()->entriesOf(adapterId: 'citrix-daas', settings: ['tenant' => 't1']));
	}//end testEntriesOfADeviceAdapterComeFromThatAdapter()

	public function testAzureVirtualDesktopSessionsAreMappedToEntries(): void {
		$this->avd->method('isEnabled')->willReturn(true);
		$this->avd->method('list')->willReturn(
			[
				[
					'id' => 's-1',
					'userPrincipalName' => 'ada@example.test',
					'createTime' => '2026-12-01T10:00:00Z',
					'sessionState' => 'Active',
				],
				['id' => 's-2'],
			]
		);

		$entries = $this->set()->entriesOf(adapterId: 'azure-virtual-desktop', settings: []);

		$this->assertSame(
			expected: [
				[
					'kind' => 'session',
					'id' => 's-1',
					'name' => null,
					'remoteUser' => 'ada@example.test',
					'email' => null,
					'lastSeen' => '2026-12-01T10:00:00Z',
					'state' => 'Active',
				],
				['kind' => 'session', 'id' => 's-2', 'name' => null, 'remoteUser' => null, 'email' => null, 'lastSeen' => null, 'state' => null],
			],
			actual: $entries
		);
	}//end testAzureVirtualDesktopSessionsAreMappedToEntries()

	public function testADisabledAzureVirtualDesktopAdapterHasNoEntries(): void {
		$this->avd->method('isEnabled')->willReturn(false);
		$this->avd->expects($this->never())->method('list');

		$this->assertNull(actual: $this->set()->entriesOf(adapterId: 'azure-virtual-desktop', settings: []));
	}//end testADisabledAzureVirtualDesktopAdapterHasNoEntries()
}//end class

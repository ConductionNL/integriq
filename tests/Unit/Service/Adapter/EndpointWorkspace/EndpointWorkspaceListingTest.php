<?php

/**
 * Unit tests for EndpointWorkspaceListing.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\EndpointWorkspace
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-connectors-endpoint-workspace-adapters/specs/endpoint-workspace-connectors/spec.md#requirement-an-administrator-sees-the-sessions-or-devices-of-a-connected-workspace-manager-req-ewc-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\EndpointWorkspace;

use OCA\Integriq\Service\Adapter\EndpointWorkspace\EndpointWorkspaceListing;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\WorkspaceSourceReader;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the caller is checked first, then the source, its adapter and its credential,
 * and that the vendor is only called once every check passed.
 *
 * @spec openspec/changes/archive/2026-11-24-connectors-endpoint-workspace-adapters/specs/endpoint-workspace-connectors/spec.md#requirement-an-administrator-sees-the-sessions-or-devices-of-a-connected-workspace-manager-req-ewc-008
 */
#[CoversClass(EndpointWorkspaceListing::class)]
class EndpointWorkspaceListingTest extends TestCase {

	private const SOURCE = '8f2c1d4e-0a6b-4c3d-9e7f-1a2b3c4d5e6f';

	/**
	 * The session.
	 *
	 * @var IUserSession&Stub
	 */
	private IUserSession&Stub $userSession;

	/**
	 * The admin check.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * The source reader.
	 *
	 * @var WorkspaceSourceReader&MockObject
	 */
	private WorkspaceSourceReader&MockObject $sources;

	/**
	 * Build the listing with an IL10N that returns its text unchanged.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->userSession  = $this->createStub(type: IUserSession::class);
		$this->groupManager = $this->createMock(type: IGroupManager::class);
		$this->sources      = $this->createMock(type: WorkspaceSourceReader::class);
	}//end setUp()

	/**
	 * Without a signed-in user the answer is 401 and nothing about the source is read.
	 *
	 * @return void
	 */
	public function testWithoutAUserItAnswers401AndReadsNothing(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->groupManager->expects($this->never())->method('isAdmin');
		$this->sources->expects($this->never())->method('configurationOf');

		[$status, $body] = $this->listing()->forSource(id: self::SOURCE);

		$this->assertSame(expected: Http::STATUS_UNAUTHORIZED, actual: $status);
		$this->assertSame(expected: ['error' => 'Not authenticated'], actual: $body);
	}//end testWithoutAUserItAnswers401AndReadsNothing()

	/**
	 * A signed-in user who is not an administrator gets 403 and the source is not read.
	 *
	 * @return void
	 */
	public function testANonAdministratorGets403AndTheSourceIsNotRead(): void {
		$this->signedIn(admin: false);
		$this->sources->expects($this->never())->method('configurationOf');

		[$status, $body] = $this->listing()->forSource(id: self::SOURCE);

		$this->assertSame(expected: Http::STATUS_FORBIDDEN, actual: $status);
		$this->assertSame(expected: ['error' => 'Only an administrator can see the sessions and devices of a source.'], actual: $body);
	}//end testANonAdministratorGets403AndTheSourceIsNotRead()

	/**
	 * An unknown source is 404, and no adapter or vendor is asked.
	 *
	 * @return void
	 */
	public function testAnUnknownSourceIs404(): void {
		$this->signedIn(admin: true);
		$this->sources->method('configurationOf')->willReturn(null);
		$this->sources->expects($this->never())->method('kindOf');
		$this->sources->expects($this->never())->method('entriesOf');

		[$status, $body] = $this->listing()->forSource(id: self::SOURCE);

		$this->assertSame(expected: Http::STATUS_NOT_FOUND, actual: $status);
		$this->assertSame(expected: ['error' => 'Not Found'], actual: $body);
	}//end testAnUnknownSourceIs404()

	/**
	 * A source without a workspace adapter is 400, and the vendor is not called.
	 *
	 * @return void
	 */
	public function testASourceWithoutAWorkspaceAdapterIs400(): void {
		$this->signedIn(admin: true);
		$this->sources->method('configurationOf')->willReturn(['name' => 'Plain source']);
		$this->sources->expects($this->once())->method('kindOf')->with('')->willReturn(null);
		$this->sources->expects($this->never())->method('entriesOf');

		[$status, $body] = $this->listing()->forSource(id: self::SOURCE);

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $status);
		$this->assertSame(expected: ['error' => 'This source is not connected to a workspace manager.'], actual: $body);
	}//end testASourceWithoutAWorkspaceAdapterIs400()

	/**
	 * Without a credential nothing is called: 200 with credentialMissing and no entries.
	 *
	 * @return void
	 */
	public function testWithoutACredentialNothingIsCalledAndTheAnswerSaysSo(): void {
		$configuration = ['workspaceAdapter' => 'citrix'];
		$this->signedIn(admin: true);
		$this->sources->method('configurationOf')->willReturn($configuration);
		$this->sources->method('kindOf')->willReturn('sessions');
		$this->sources->expects($this->once())->method('entriesOf')->with('citrix', $configuration)->willReturn(null);
		$this->sources->expects($this->never())->method('withUsers');

		[$status, $body] = $this->listing()->forSource(id: self::SOURCE);

		$this->assertSame(expected: Http::STATUS_OK, actual: $status);
		$this->assertSame(expected: 'citrix', actual: $body['adapter']);
		$this->assertSame(expected: 'sessions', actual: $body['kind']);
		$this->assertTrue(condition: $body['credentialMissing']);
		$this->assertSame(expected: [], actual: $body['entries']);
		$this->assertSame(
			expected: 'This source has no credential yet, so nothing was called. Add a credential to see what it reports.',
			actual: $body['message']
		);
	}//end testWithoutACredentialNothingIsCalledAndTheAnswerSaysSo()

	/**
	 * With a credential the reported entries come back matched to users.
	 *
	 * @return void
	 */
	public function testTheReportedEntriesComeBackMatchedToUsers(): void {
		$configuration = ['workspaceAdapter' => 'intune', 'name' => 'Devices'];
		$entries       = [['device' => 'LT-0042', 'upn' => 'ann@example.org']];
		$listed        = [['device' => 'LT-0042', 'upn' => 'ann@example.org', 'user' => 'ann']];
		$this->signedIn(admin: true);
		$this->sources->expects($this->once())->method('configurationOf')->with(self::SOURCE)->willReturn($configuration);
		$this->sources->expects($this->once())->method('kindOf')->with('intune')->willReturn('devices');
		$this->sources->method('entriesOf')->willReturn($entries);
		$this->sources->expects($this->once())->method('withUsers')->with($entries, $configuration)->willReturn($listed);

		[$status, $body] = $this->listing()->forSource(id: self::SOURCE);

		$this->assertSame(expected: Http::STATUS_OK, actual: $status);
		$this->assertSame(
			expected: ['adapter' => 'intune', 'kind' => 'devices', 'credentialMissing' => false, 'message' => null, 'entries' => $listed],
			actual: $body
		);
	}//end testTheReportedEntriesComeBackMatchedToUsers()

	/**
	 * Sign a user in, an administrator or not.
	 *
	 * @param bool $admin Whether the user is an administrator.
	 *
	 * @return void
	 */
	private function signedIn(bool $admin): void {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn('ann');
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->expects($this->once())->method('isAdmin')->with('ann')->willReturn($admin);
	}//end signedIn()

	/**
	 * The listing under test.
	 *
	 * @return EndpointWorkspaceListing
	 */
	private function listing(): EndpointWorkspaceListing {
		$l10n = $this->createStub(type: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new EndpointWorkspaceListing(
			userSession: $this->userSession,
			groupManager: $this->groupManager,
			sources: $this->sources,
			l: $l10n
		);
	}//end listing()
}//end class

<?php

/**
 * Unit tests for LogKlantinteractiesProvider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Kiss
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-14-kiss-kcc-bridge/tasks.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Kiss;

use OCA\Integriq\Service\Kiss\LogKlantinteractiesProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the sandbox KISS provider (no network call, no secret).
 *
 * @spec openspec/changes/archive/2026-07-14-kiss-kcc-bridge/specs/kiss-kcc-bridge/spec.md#requirement-klantinteracties-provider-abstraction-with-log-and-rest-bindings
 */
class LogKlantinteractiesProviderTest extends TestCase {

	/**
	 * @var LogKlantinteractiesProvider
	 */
	private LogKlantinteractiesProvider $provider;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->provider = new LogKlantinteractiesProvider();

	}//end setUp()

	/**
	 * listKlantcontacten() always returns an empty page with a null cursor. The
	 * provider is built without collaborators, so it has no HTTP client and no
	 * credential store to call.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md#scenario-the-log-provider-pulls-nothing-without-a-network-call-or-secret
	 *
	 * @return void
	 */
	public function testListReturnsEmptyPage(): void {
		$constructor = (new \ReflectionClass(LogKlantinteractiesProvider::class))->getConstructor();
		$this->assertSame(0, ($constructor?->getNumberOfParameters() ?? 0));
		$instanceState = array_filter(
			(new \ReflectionClass(LogKlantinteractiesProvider::class))->getProperties(),
			static fn (\ReflectionProperty $property): bool => $property->isStatic() === false
		);
		$this->assertSame([], $instanceState);

		$result = $this->provider->listCustomerContacts(sourceConfiguration: [], since: '2026-01-01T00:00:00+00:00', pageSize: 10);

		$this->assertSame([], $result['items']);
		$this->assertNull($result['nextCursor']);

	}//end testListReturnsEmptyPage()

	/**
	 * createKlantcontact() returns a synthetic MOCK-KISS-<n> id.
	 *
	 * @return void
	 */
	public function testCreateKlantcontactReturnsSyntheticId(): void {
		$id = $this->provider->createCustomerContact(sourceConfiguration: [], payload: ['onderwerp' => 'x']);

		$this->assertStringStartsWith('MOCK-KISS-', $id);

	}//end testCreateKlantcontactReturnsSyntheticId()

	/**
	 * linkOnderwerpobject() returns a synthetic MOCK-KISS-<n> id.
	 *
	 * @return void
	 */
	public function testLinkOnderwerpobjectReturnsSyntheticId(): void {
		$id = $this->provider->linkOnderwerpobject(
			sourceConfiguration: [],
			customerContactId: 'kc-1',
			caseReference: 'zaak-1',
			caseObjectType: 'zaak'
		);

		$this->assertStringStartsWith('MOCK-KISS-', $id);

	}//end testLinkOnderwerpobjectReturnsSyntheticId()

	/**
	 * getProviderId()/getConfigSchema() expose the `log` identity and an empty schema.
	 *
	 * @return void
	 */
	public function testProviderIdentity(): void {
		$this->assertSame('log', $this->provider->getProviderId());
		$this->assertSame(['type' => 'object', 'properties' => []], $this->provider->getConfigSchema());

	}//end testProviderIdentity()
}//end class

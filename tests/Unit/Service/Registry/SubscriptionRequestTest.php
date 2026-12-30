<?php

/**
 * Integriq — SubscriptionRequest tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Registry
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registry;

use Error;
use OCA\Integriq\Service\Registry\SubscriptionRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A subscription request names the registry, identity and schema, and optionally one object.
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-request-is-turned-into-a-live-subscription-req-rsc-002
 */
#[CoversClass(SubscriptionRequest::class)]
final class SubscriptionRequestTest extends TestCase {

	/**
	 * The request names the registry, identity and schema, and has no object by default.
	 *
	 * @return void
	 */
	public function testItNamesTheRegistryIdentityAndSchemaWithoutAnObject(): void {
		$request = new SubscriptionRequest(registryId: 'reg-1', identity: 'alice', schema: 'contract');

		$this->assertSame(expected: 'reg-1', actual: $request->registryId);
		$this->assertSame(expected: 'alice', actual: $request->identity);
		$this->assertSame(expected: 'contract', actual: $request->schema);
		$this->assertSame(expected: '', actual: $request->objectUuid);
	}//end testItNamesTheRegistryIdentityAndSchemaWithoutAnObject()

	/**
	 * A request can name the one object it subscribes to.
	 *
	 * @return void
	 */
	public function testItCanNameOneObject(): void {
		$request = new SubscriptionRequest(registryId: 'reg-1', identity: 'alice', schema: 'contract', objectUuid: '0b7e-42');

		$this->assertSame(expected: '0b7e-42', actual: $request->objectUuid);
	}//end testItCanNameOneObject()

	/**
	 * The registry cannot be changed after the request is made.
	 *
	 * @return void
	 */
	public function testTheRegistryCannotBeChanged(): void {
		$request = new SubscriptionRequest(registryId: 'reg-1', identity: 'alice', schema: 'contract');

		$this->expectException(exception: Error::class);
		$request->registryId = 'reg-2';
	}//end testTheRegistryCannotBeChanged()
}//end class

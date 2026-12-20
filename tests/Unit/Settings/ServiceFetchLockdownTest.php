<?php

/**
 * The `serviceFetch` schema is readable by administrators only.
 *
 * A service fetch names its source, its path and the credential it calls with
 * (REQ-SF-001); an app asking for a fetch gets its outputs through
 * ServiceFetchRequestedEvent, never the definition. So every verb on the schema
 * carries an empty rule list: OpenRegister's RBAC admits administrators before
 * the rules and refuses a verb whose rule list is empty, and with `create`
 * empty too a non-admin cannot own a fetch either, so listing returns nothing.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Reads lib/Settings/register.d/service-fetch.json as it ships.
 *
 * @spec openspec/specs/service-fetch/spec.md#scenario-a-non-admin-cannot-read-a-fetchs-source
 */
class ServiceFetchLockdownTest extends TestCase {

	/**
	 * The shipped serviceFetch schema.
	 *
	 * @return array<string, mixed> The schema.
	 */
	private function schema(): array {
		$fragment = json_decode(
			(string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/service-fetch.json'),
			true,
			flags: JSON_THROW_ON_ERROR
		);

		$this->assertArrayHasKey('serviceFetch', $fragment['components']['schemas']);

		return $fragment['components']['schemas']['serviceFetch'];

	}//end schema()

	/**
	 * Every verb is declared and grants no group, so only administrators pass.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/service-fetch/spec.md#scenario-a-non-admin-cannot-read-a-fetchs-source
	 */
	public function testEveryVerbOnTheServiceFetchSchemaGrantsNoGroup(): void {
		$authorization = $this->schema()['authorization'] ?? null;

		$this->assertIsArray($authorization, 'serviceFetch MUST declare authorization; without it every account reads every fetch.');
		foreach (['create', 'read', 'update', 'delete'] as $verb) {
			$this->assertArrayHasKey($verb, $authorization, "The `$verb` verb must be constrained");
			$this->assertSame([], $authorization[$verb], "The `$verb` verb on serviceFetch must grant no group");
		}

	}//end testEveryVerbOnTheServiceFetchSchemaGrantsNoGroup()

	/**
	 * `public` and `authenticated` would reopen the schema to everyone.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/service-fetch/spec.md#scenario-a-non-admin-cannot-read-a-fetchs-source
	 */
	public function testTheServiceFetchSchemaGrantsNeitherPublicNorAuthenticated(): void {
		$serialised = (string)json_encode($this->schema());

		$this->assertStringNotContainsString('"public"', $serialised);
		$this->assertStringNotContainsString('"authenticated"', $serialised);

	}//end testTheServiceFetchSchemaGrantsNeitherPublicNorAuthenticated()
}//end class

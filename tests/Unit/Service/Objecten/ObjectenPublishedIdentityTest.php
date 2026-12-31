<?php

/**
 * The published objecttype identity survives a reseed, and no key is ever readable.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/objecten-api-facade/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\ObjectenTokenService;
use OCA\Integriq\Service\Objecten\ObjecttypeRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the reseed scenario of REQ-OAF-001 and the key scenario of REQ-OAF-005.
 */
class ObjectenPublishedIdentityTest extends TestCase {

	private const UUID = 'feeb6e6a-3e1c-4b3a-9b55-7c3f8e3a2d10';

	private const KEY = 'sentinel-key-0f9e8d7c6b5a';

	/**
	 * A register that is reseeded gets new internal ids; the published uuid still resolves.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md#scenario-a-reseed-does-not-change-the-published-uuid
	 */
	public function testAReseedDoesNotChangeThePublishedUuid(): void {
		$before = new ObjecttypeRegistry();
		$before->load([['uuid' => self::UUID, 'name' => 'melding', 'register' => '12', 'schema' => '34']]);

		// The reseed: the same declaration, the register and schema now carry other internal ids.
		$after = new ObjecttypeRegistry();
		$after->load([['uuid' => self::UUID, 'name' => 'melding', 'register' => '98', 'schema' => '76']]);

		$this->assertSame(self::UUID, $before->find(uuid: self::UUID)['uuid']);
		$this->assertSame(self::UUID, $after->find(uuid: self::UUID)['uuid']);
		$this->assertSame('98', $after->find(uuid: self::UUID)['register']);
		$this->assertSame(
			self::UUID,
			$after->find(uuid: 'https://objecttypen.nl/api/v2/objecttypes/' . self::UUID)['uuid'],
			'the standard sends the URL, and it resolves to the same uuid'
		);
	}//end testAReseedDoesNotChangeThePublishedUuid()

	/**
	 * The key resolved through the broker is in no configuration, refusal or verdict an operator can read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/objecten-api-facade/spec.md#scenario-the-key-never-appears-anywhere-readable
	 */
	public function testTheKeyNeverAppearsAnywhereReadable(): void {
		$registry = new ObjecttypeRegistry();
		$registry->load([['uuid' => self::UUID, 'name' => 'melding', 'register' => 'meldingen', 'schema' => 'melding']]);
		$service = new ObjectenTokenService(
			objecttypes: $registry,
			credentialRead: static fn (string $reference): ?string => ($reference === 'cred-1' ? self::KEY : null)
		);

		$declarations = [
			['credential' => 'cred-1', 'principal' => 'leverancier', 'permissions' => [self::UUID => ObjectenTokenService::READ]],
			// A pasted key is refused, and the refusal names the field, not the value.
			['credential' => 'cred-2', 'principal' => 'x', 'key' => self::KEY],
		];
		$refusals = $service->load($declarations);
		$this->assertCount(1, $refusals);

		$readable = [
			'configuration' => $declarations[0],
			'objecttype' => $registry->find(uuid: self::UUID),
			'refusals' => $refusals,
			'allowed' => $service->verdictFor('Token ' . self::KEY, self::UUID),
			'wrongKey' => $service->verdictFor('Token other-key', self::UUID),
			'noKey' => $service->verdictFor(null, self::UUID),
		];

		$this->assertSame(ObjectenTokenService::ALLOWED, $readable['allowed']['verdict']);
		$this->assertStringNotContainsString(self::KEY, (string)json_encode($readable));
	}//end testTheKeyNeverAppearsAnywhereReadable()
}//end class

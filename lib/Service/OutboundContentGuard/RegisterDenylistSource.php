<?php

/**
 * The denylist of the outbound content guard, read from integriq's register.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OutboundContentGuard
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

namespace OCA\Integriq\Service\OutboundContentGuard;

use OCA\OpenRegister\Service\ObjectService;

/**
 * Reads the active `outbound_denylist_entry` objects of the `integriq` register (ADR-001:
 * data lives in OpenRegister). An entry without `active` counts as active.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
 */
final class RegisterDenylistSource implements DenylistSource {
	public const REGISTER = 'integriq';

	public const SCHEMA = 'outbound_denylist_entry';

	/**
	 * The most entries read per check.
	 */
	private const LIMIT = 5000;

	/**
	 * A source over OpenRegister.
	 *
	 * @param ObjectService $objectService OpenRegister's object service.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * The active denylisted names.
	 *
	 * @return list<array{name: string, type: string}>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/outbound-content-guard/spec.md#requirement-an-administrator-maintains-a-denylist-in-a-register-req-ocg-003
	 */
	public function entries(): array {
		$config  = ['filters' => ['register' => self::REGISTER, 'schema' => self::SCHEMA], 'limit' => self::LIMIT];
		$found   = (array) $this->objectService->findAll(config: $config, _rbac: false, _multitenancy: false);
		$entries = [];
		foreach ((array) ($found['results'] ?? $found) as $row) {
			$object = self::asArray(row: $row);
			if (is_string($object['name'] ?? null) === true && ($object['active'] ?? true) !== false) {
				$entries[] = ['name' => $object['name'], 'type' => (string) ($object['type'] ?? 'client_name')];
			}
		}

		return $entries;
	}//end entries()

	/**
	 * A found row as an array.
	 *
	 * @param mixed $row An object entity or an array.
	 *
	 * @return array<string, mixed>
	 */
	private static function asArray(mixed $row): array {
		if (is_object($row) === true && method_exists($row, 'jsonSerialize') === true) {
			return (array) $row->jsonSerialize();
		}

		return (array) $row;
	}//end asArray()
}//end class

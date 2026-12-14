<?php

/**
 * Stub for OCA\OpenRegister\Service\Deferral\DeferredEntryStore.
 *
 * Signatures copied from openregister main a1be8ae2
 * lib/Service/Deferral/DeferredEntryStore.php. The ActorForwardedJob stub
 * names this type in its constructor; without it psalm reports the stub's
 * parameter as an UndefinedClass. The bodies are inert: no test stores or
 * takes a deferred entry through this stub.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Deferral;

/**
 * Keeps a deferred entry in app data and hands the job a small stub instead.
 */
class DeferredEntryStore {

	/**
	 * Store an entry and return the stub the job carries.
	 *
	 * @param array<string, mixed> $entry The entry as it was deferred.
	 *
	 * @return array<string, string> The stub.
	 */
	public function put(array $entry): array {
		return [];
	}//end put()

	/**
	 * Whether an entry is a stub this store wrote.
	 *
	 * @param array<string, mixed> $entry The entry as the job received it.
	 *
	 * @return bool
	 */
	public static function isStub(array $entry): bool {
		return false;
	}//end isStub()

	/**
	 * Take the stored entry a stub points at.
	 *
	 * @param array<string, mixed> $stub The stub the job carried.
	 *
	 * @return array<string, mixed>|null
	 */
	public function take(array $stub): ?array {
		return null;
	}//end take()
}//end class

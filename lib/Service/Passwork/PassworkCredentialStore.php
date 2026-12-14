<?php

/**
 * Where a Passwork session keeps its token pair.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Passwork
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

namespace OCA\Integriq\Service\Passwork;

use OCA\Integriq\Exception\PassworkSessionException;

/**
 * One credential id holds one pair, so every source keeps pointing at the same id (design D3).
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
 */
interface PassworkCredentialStore {
	/**
	 * Read the stored pair.
	 *
	 * @param string $credentialId The credential id.
	 *
	 * @return array{accessToken: string, refreshToken: string} The stored pair.
	 *
	 * @throws PassworkSessionException When the credential cannot be read or holds no pair.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function read(string $credentialId): array;

	/**
	 * Write a new pair over the same credential id.
	 *
	 * @param string                                           $credentialId The credential id.
	 * @param array{accessToken: string, refreshToken: string} $pair         The new pair.
	 *
	 * @return void
	 *
	 * @throws PassworkSessionException When the write is refused; the stored pair is then unchanged.
	 *
	 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-a-source-can-log-in-with-a-passwork-session-req-pwk-001
	 */
	public function write(string $credentialId, array $pair): void;
}//end interface

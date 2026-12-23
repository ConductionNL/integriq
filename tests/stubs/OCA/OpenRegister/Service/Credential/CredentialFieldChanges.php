<?php

/**
 * Test stub for OCA\OpenRegister\Service\Credential\CredentialFieldChanges.
 *
 * Constructor copied from openregister main
 * (lib/Service/Credential/CredentialFieldChanges.php, openregister#16597): the
 * fields to set and unset in an atomic credential update, plus an optional
 * expected version. Only the shape integriq constructs is mirrored.
 *
 * @category Test
 * @package  OCA\OpenRegister\Service\Credential
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.OpenConnector.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Credential;

/**
 * The fields an atomic credential update sets and unsets.
 *
 * @spec exclude Stub of an OpenRegister value object; its spec (credential-broker) lives in OpenRegister.
 */
final class CredentialFieldChanges {
	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $set             Field => value to set.
	 * @param list<string>         $unset           Fields to remove.
	 * @param string|null          $expectedVersion The version the caller read, for an optimistic check.
	 */
	public function __construct(
		#[\SensitiveParameter]
		public readonly array $set = [],
		public readonly array $unset = [],
		public readonly ?string $expectedVersion = null,
	) {
	}//end __construct()
}//end class

<?php

/**
 * HmacScheme — how an HMAC is computed and encoded, and how its key is picked out of a stored secret.
 *
 * @category Contract
 * @package  OCA\OpenRegister\Kernel\Contracts\Integrations
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec exclude Stub of an OpenRegister contract; its spec (credential-broker) lives in OpenRegister.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts\Integrations;

/**
 * The algorithm, the encoding of the signature and the secret selector of an {@see HmacSignature}.
 *
 * @spec exclude Stub of an OpenRegister contract; its spec (credential-broker) lives in OpenRegister.
 */
final class HmacScheme {

	/**
	 * Constructor.
	 *
	 * @param string $algorithm      One of {@see HmacSignature::ALGORITHMS}.
	 * @param string $encoding       One of {@see HmacSignature::ENCODINGS}.
	 * @param string $secretSelector How the key is picked out of the stored secret.
	 */
	public function __construct(
		public readonly string $algorithm = 'sha256',
		public readonly string $encoding = 'hex',
		public readonly string $secretSelector = HmacSignature::SELECT_PLAIN,
	) {
	}//end __construct()
}//end class

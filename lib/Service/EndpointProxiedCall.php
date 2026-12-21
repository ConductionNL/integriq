<?php

/**
 * One proxied call of an `api` endpoint, as EndpointService hands it from the call to the answer.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IRequest;

/**
 * The endpoint, the source it called, the incoming request, the call log it
 * produced and the cache and validation state the answer needs.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class EndpointProxiedCall {

	/**
	 * @param ObjectEntity $endpoint           The endpoint.
	 * @param ObjectEntity $source             The source called.
	 * @param IRequest     $request            The incoming request.
	 * @param string       $path               The inbound sub-path.
	 * @param ObjectEntity $callLog            The call log of the proxied call.
	 * @param mixed        $graphql            The governed graphql operation, if any.
	 * @param array|null   $cache              The cache settings and request, or null when not cached.
	 * @param array        $validationFindings The findings of the request validation.
	 */
	public function __construct(
		public readonly ObjectEntity $endpoint,
		public readonly ObjectEntity $source,
		public readonly IRequest $request,
		public readonly string $path,
		public readonly ObjectEntity $callLog,
		public readonly mixed $graphql,
		public readonly ?array $cache,
		public readonly array $validationFindings,
	) {
	}//end __construct()
}//end class

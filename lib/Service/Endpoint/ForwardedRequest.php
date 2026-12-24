<?php

/**
 * Integriq ForwardedRequest.
 *
 * What a gateway endpoint forwards of an inbound request: the rendered path, headers and raw body.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Endpoint
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Endpoint;

/**
 * The upstream path, headers and raw body an endpoint forwards to its source.
 *
 * @spec openspec/changes/archive/2026-11-25-gateway-upstream-routing/specs/endpoint-runtime/spec.md#requirement-an-endpoint-routes-to-one-of-several-targets-req-uprt-001
 */
final class ForwardedRequest {

	/**
	 * Constructor.
	 *
	 * @param string               $upstreamPath The path rendered for the upstream call.
	 * @param array<string, mixed> $headers      The headers forwarded upstream.
	 * @param mixed                $rawBody      The raw request body.
	 */
	public function __construct(
		public readonly string $upstreamPath,
		public readonly array $headers,
		public readonly mixed $rawBody,
	) {
	}//end __construct()
}//end class

<?php

/**
 * Integriq NextcloudEBoekhoudenTransport.
 *
 * The e-Boekhouden transport over Nextcloud's HTTP client.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden;

use OCP\Http\Client\IClientService;

/**
 * Nextcloud HTTP client behind the transport seam.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
 */
class NextcloudEBoekhoudenTransport implements EBoekhoudenTransport {

	/**
	 * Constructor.
	 *
	 * @param IClientService $clientService Nextcloud's HTTP client factory.
	 */
	public function __construct(
		private readonly IClientService $clientService,
	) {
	}//end __construct()

	/**
	 * {@inheritDoc}
	 *
	 * @param string                   $method  HTTP method.
	 * @param string                   $url     Absolute URL including the query.
	 * @param array<string,string>     $headers Request headers.
	 * @param array<string,mixed>|null $json    JSON body, or null.
	 *
	 * @return array{status:int,headers:array<string,string>,body:string}
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
	 */
	public function send(string $method, string $url, array $headers, ?array $json): array {
		$options = ['headers' => $headers, 'http_errors' => false, 'timeout' => 60];
		if ($json !== null) {
			$options['json'] = $json;
		}

		$response = $this->clientService->newClient()->request($method, $url, $options);
		$retryAfter = $response->getHeader('Retry-After');

		return [
			'status' => $response->getStatusCode(),
			'headers' => ['Retry-After' => $retryAfter],
			'body' => (string) $response->getBody(),
		];
	}//end send()
}//end class

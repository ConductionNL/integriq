<?php

/**
 * Integriq EBoekhoudenTransport.
 *
 * The HTTP seam of the e-Boekhouden client, so tests replay documented answers.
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

/**
 * Sends one request and answers status, headers and body; never throws on an HTTP status.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
 */
interface EBoekhoudenTransport {

	/**
	 * Send one request.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $url     Absolute URL including the query.
	 * @param array<string,string>      $headers Request headers.
	 * @param array<string,mixed>|null  $json    JSON body, or null.
	 *
	 * @return array{status:int,headers:array<string,string>,body:string}
	 *
	 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-an-accounting-source-is-read-only-req-acs-002
	 */
	public function send(string $method, string $url, array $headers, ?array $json): array;
}//end interface

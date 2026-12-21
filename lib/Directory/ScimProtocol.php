<?php

/**
 * The SCIM protocol helpers a route needs: the discovery documents and the request-query reader.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Directory
 * @package  OCA\Integriq\Directory
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Directory;

use OCP\IRequest;

/**
 * Bundles ScimDiscovery and ScimQuery so a SCIM controller depends on one helper, not two.
 */
final class ScimProtocol {

	/**
	 * The SCIM discovery documents (RFC 7644 §4).
	 *
	 * @var ScimDiscovery
	 */
	private readonly ScimDiscovery $discovery;

	/**
	 * Reads the list, filter and PATCH parameters of the request.
	 *
	 * @var ScimQuery
	 */
	private readonly ScimQuery $query;

	/**
	 * Set up for one request.
	 *
	 * @param IRequest $request The request.
	 */
	public function __construct(IRequest $request) {
		$this->discovery = new ScimDiscovery();
		$this->query     = new ScimQuery(request: $request);

	}//end __construct()

	/**
	 * The discovery documents.
	 *
	 * @return ScimDiscovery The documents.
	 */
	public function discovery(): ScimDiscovery {
		return $this->discovery;

	}//end discovery()

	/**
	 * The request-query reader.
	 *
	 * @return ScimQuery The reader.
	 */
	public function query(): ScimQuery {
		return $this->query;

	}//end query()

	/**
	 * The most resources one list answer may carry.
	 *
	 * @return integer The ceiling.
	 */
	public function maxResults(): int {
		return ScimDiscovery::MAX_RESULTS;

	}//end maxResults()
}//end class

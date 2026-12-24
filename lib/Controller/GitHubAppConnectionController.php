<?php

/**
 * The admin API behind the connection test of a GitHub App connection.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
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

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\GitHubApp\GitHubAppConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppDisconnect;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Runs the connection test for the connection a credential id names and answers who the App is,
 * what it may do, which repositories it sees and what each consumer lacks. Admin only; the answer
 * never carries the key, a token or the webhook secret (REQ-GHA-002, REQ-GHA-003).
 *
 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppConnectionController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                   $appName The app name.
	 * @param IRequest                 $request The request.
	 * @param GitHubAppConnection      $connection The GitHub App connection.
	 * @param GitHubAppDisconnect      $disconnect Removes the connection.
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly GitHubAppConnection $connection,
		private readonly GitHubAppDisconnect $disconnect,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Test the connection held by a broker credential.
	 *
	 * @param mixed $credentialId The broker credential id of the connection.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function test(mixed $credentialId=null): JSONResponse {
		if (is_string($credentialId) === false || trim($credentialId) === '') {
			return new JSONResponse(['message' => 'credentialId is required'], 400);
		}

		return new JSONResponse($this->connection->test(credentialId: trim($credentialId)));
	}//end test()

	/**
	 * Disconnect the GitHub App: clear integriq's facts and the sync's pointer, remove the broker credential.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function disconnect(): JSONResponse {
		return new JSONResponse($this->disconnect->disconnect());
	}//end disconnect()
}//end class

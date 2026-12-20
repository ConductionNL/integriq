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

use GuzzleHttp\Client;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnectionCheck;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Runs the connection test for the connection a credential id names and answers who the App is,
 * what it may do, which repositories it sees and what each consumer lacks. Admin only; the answer
 * never carries the key, a token or the webhook secret (REQ-GHA-002, REQ-GHA-003).
 *
 * @spec openspec/changes/github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
 */
final class GitHubAppConnectionController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                   $appName The app name.
	 * @param IRequest                 $request The request.
	 * @param GitHubAppConnectionCheck $check   The connection test.
	 *
	 * @spec openspec/changes/github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly GitHubAppConnectionCheck $check,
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
	 * @spec openspec/changes/github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function test(mixed $credentialId=null): JSONResponse {
		if (is_string($credentialId) === false || trim($credentialId) === '') {
			return new JSONResponse(['message' => 'credentialId is required'], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse($this->check->check(credentialId: trim($credentialId), http: new Client(['timeout' => 30])));
	}//end test()
}//end class

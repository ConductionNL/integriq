<?php

/**
 * The admin routes of the one-click GitHub App creation and the manual fallback.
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

use InvalidArgumentException;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestFlow;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use RuntimeException;

/**
 * Start answers the manifest and its GitHub form target; the two callbacks are the integriq routes GitHub
 * sends the browser to (never the instance root, so no default-app redirect can drop the query string).
 * They are page routes: a logged-out administrator passes through the Nextcloud login with the full URI as
 * redirect_url. Every route is admin-only and no answer carries a secret.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
 */
final class GitHubAppManifestController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                $appName  The app name.
	 * @param IRequest              $request  The request.
	 * @param GitHubAppManifestFlow $flow     The creation flow.
	 * @param IUserSession          $session  The user session.
	 * @param IURLGenerator         $urls     The URL generator.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly GitHubAppManifestFlow $flow,
		private readonly IUserSession $session,
		private readonly IURLGenerator $urls,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * The connection's public facts and the default App name.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function show(): JSONResponse {
		return new JSONResponse(['connection' => $this->flow->facts(), 'defaultName' => $this->flow->defaultName()]);
	}//end show()

	/**
	 * Start a creation.
	 *
	 * @param mixed $ownerType    'organization' or 'user'.
	 * @param mixed $organization The organisation login.
	 * @param mixed $name         The App name.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function start(mixed $ownerType='organization', mixed $organization='', mixed $name=''): JSONResponse {
		try {
			return new JSONResponse(
				$this->flow->start(
					userId: $this->userId(),
					ownerType: is_string($ownerType) === true ? $ownerType : '',
					organization: is_string($organization) === true ? $organization : '',
					name: is_string($name) === true ? $name : ''
				)
			);
		} catch (InvalidArgumentException | RuntimeException $exception) {
			return new JSONResponse(['message' => $exception->getMessage()], 400);
		}
	}//end start()

	/**
	 * GitHub's redirect after the App was created: check the nonce, exchange the code, go install.
	 *
	 * @param mixed $code  The code.
	 * @param mixed $state The nonce.
	 *
	 * @return RedirectResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function callback(mixed $code=null, mixed $state=null): RedirectResponse {
		try {
			return new RedirectResponse($this->flow->convert(userId: $this->userId(), code: $code, state: $state));
		} catch (RuntimeException $exception) {
			return $this->back(query: ['githubAppError' => $exception->getMessage()]);
		}
	}//end callback()

	/**
	 * GitHub's setup redirect after "Install": record the installation and test the connection.
	 *
	 * @param mixed $installation_id The installation id (GitHub's parameter name).
	 *
	 * @return RedirectResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 *
	 * @SuppressWarnings(PHPMD.CamelCaseParameterName)
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function installed(mixed $installation_id=null): RedirectResponse {
		try {
			$test = $this->flow->install(userId: $this->userId(), installationId: $installation_id);
		} catch (RuntimeException $exception) {
			return $this->back(query: ['githubAppError' => $exception->getMessage()]);
		}

		return $this->back(query: ['githubApp' => (($test['ok'] ?? false) === true) ? 'installed' : 'installed-test-failed']);
	}//end installed()

	/**
	 * Store an App the administrator already has.
	 *
	 * @param mixed $appId          The App id.
	 * @param mixed $installationId The installation id.
	 * @param mixed $privateKeyPem  The private key file's content.
	 * @param mixed $webhookSecret  The webhook secret.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function manual(mixed $appId='', mixed $installationId='', mixed $privateKeyPem='', mixed $webhookSecret=''): JSONResponse {
		try {
			return new JSONResponse(
				$this->flow->manual(
					userId: $this->userId(),
					appId: trim(is_scalar($appId) === true ? (string) $appId : ''),
					installationId: trim(is_scalar($installationId) === true ? (string) $installationId : ''),
					privateKeyPem: is_string($privateKeyPem) === true ? $privateKeyPem : '',
					webhookSecret: is_string($webhookSecret) === true ? trim($webhookSecret) : ''
				)
			);
		} catch (InvalidArgumentException | RuntimeException $exception) {
			return new JSONResponse(['message' => $exception->getMessage()], 400);
		}
	}//end manual()

	/**
	 * The signed-in administrator's id.
	 *
	 * @return string
	 *
	 * @throws RuntimeException When nobody is signed in.
	 */
	private function userId(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			throw new RuntimeException(message: 'Sign in as an administrator first.');
		}

		return $user->getUID();
	}//end userId()

	/**
	 * Back to the Connections tab of integriq's admin settings, with a result in the query.
	 *
	 * @param array<string, string> $query The result.
	 *
	 * @return RedirectResponse
	 */
	private function back(array $query): RedirectResponse {
		$url = $this->urls->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'integriq']);

		return new RedirectResponse($url.'?'.http_build_query($query).'#connections');
	}//end back()
}//end class

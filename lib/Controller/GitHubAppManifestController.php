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
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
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
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The count is the framework's response, attribute and policy types the
 *                                                 five routes answer with; the logic lives in GitHubAppManifestFlow.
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
	 * @param IL10N                 $l10n     The translator.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly GitHubAppManifestFlow $flow,
		private readonly IUserSession $session,
		private readonly IURLGenerator $urls,
		private readonly IL10N $l10n,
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
		return new JSONResponse(
			[
				'connection'    => $this->flow->facts(),
				'defaultName'   => $this->flow->defaultName(),
				'webhookPublic' => $this->flow->webhookPublic(),
			]
		);
	}//end show()

	/**
	 * Start a creation: a page that posts integriq's manifest to GitHub. The administrator's browser posts
	 * here from the Connections tab (CSRF-checked, Nextcloud pages may only post to themselves); this page's
	 * own policy lets its one form post on to https://github.com.
	 *
	 * The form fields are `ownerType` ('organization' or 'user'), `organization` (the login) and `name`.
	 *
	 * @return TemplateResponse|RedirectResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function start(): TemplateResponse|RedirectResponse {
		try {
			$start = $this->flow->start(userId: $this->userId(), form: $this->request->getParams());
		} catch (InvalidArgumentException | RuntimeException $exception) {
			return $this->back(query: ['githubAppError' => $exception->getMessage()] + $this->typedOrganization());
		}

		return $this->postToGitHub(start: $start);
	}//end start()

	/**
	 * The organisation the administrator typed, sent back so the form keeps it next to the refusal.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
	 */
	private function typedOrganization(): array {
		$organization = trim((string) $this->request->getParam('organization', ''));
		if ($organization === '' || $this->request->getParam('ownerType', 'organization') === 'user') {
			return [];
		}

		return ['githubAppOrganization' => mb_substr($organization, 0, 100)];
	}//end typedOrganization()

	/**
	 * The page that posts the manifest on to GitHub; its own policy allows that one form action.
	 *
	 * @param array{action: string, manifest: string, webhookActive: bool} $start The started creation.
	 *
	 * @return TemplateResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	private function postToGitHub(array $start): TemplateResponse {
		$response = new TemplateResponse(
			appName: $this->appName,
			templateName: 'github-app-manifest',
			params: ['action' => $start['action'], 'manifest' => $start['manifest'], 'continueLabel' => $this->l10n->t('Continue to GitHub')],
			renderAs: TemplateResponse::RENDER_AS_BLANK
		);
		$policy   = new ContentSecurityPolicy();
		$policy->addAllowedFormActionDomain(domain: 'https://github.com');
		$response->setContentSecurityPolicy(csp: $policy);

		return $response;
	}//end postToGitHub()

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
			return new RedirectResponse($this->flow->convert(userId: $this->userId(), query: ['code' => $code, 'state' => $state]));
		} catch (RuntimeException $exception) {
			return $this->back(query: ['githubAppError' => $exception->getMessage()]);
		}
	}//end callback()

	/**
	 * GitHub's setup redirect after "Install": record the installation and test the connection.
	 *
	 * GitHub names the installation in the query parameter `installation_id`.
	 *
	 * @return RedirectResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function installed(): RedirectResponse {
		try {
			$test = $this->flow->install(userId: $this->userId(), installationId: $this->request->getParam('installation_id'));
		} catch (RuntimeException $exception) {
			return $this->back(query: ['githubAppError' => $exception->getMessage()]);
		}

		$result = 'installed-test-failed';
		if (($test['ok'] ?? false) === true) {
			$result = 'installed';
		}

		return $this->back(query: ['githubApp' => $result]);
	}//end installed()

	/**
	 * Store an App the administrator already has.
	 *
	 * The form fields are `appId`, `installationId`, `privateKeyPem` (the key file's content) and `webhookSecret`.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-existing-app-is-connected-by-hand-req-gha-007
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function manual(): JSONResponse {
		try {
			return new JSONResponse($this->flow->manual(userId: $this->userId(), form: $this->request->getParams()));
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

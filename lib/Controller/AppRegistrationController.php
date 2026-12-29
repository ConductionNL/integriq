<?php

/**
 * Creates and connects a provider app from a source's registration configuration.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use InvalidArgumentException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\AppRegistration\AppRegistrationCallback;
use OCA\Integriq\Service\AppRegistration\AppRegistrationDisconnect;
use OCA\Integriq\Service\AppRegistration\AppRegistrationStart;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http;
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
 * Two routes drive any source whose `configuration.registration` describes a provider app:
 * start (a page that posts the manifest to the provider, with a one-hour nonce) and callback
 * (code exchange and credential, then the installation). Both are admin-only page routes, so a
 * logged-out administrator passes the Nextcloud login on the way back. No answer carries a secret.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The count is the framework's response, attribute and policy
 *                                                 types; the logic lives in AppRegistrationStart and -Callback.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
final class AppRegistrationController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string                   $appName  The app name.
	 * @param IRequest                 $request  The request.
	 * @param AppRegistrationStart     $starter  Builds the manifest and its target.
	 * @param AppRegistrationCallback  $callback Completes the registration.
	 * @param ConnectionStoreInterface $store    Reads the source raw.
	 * @param IUserSession             $session  The administrator.
	 * @param IURLGenerator            $urls     The way back.
	 * @param IL10N                    $l10n     The translator.
	 * @param AppRegistrationDisconnect|null $disconnector Disconnects a registered app; null where it is not wired.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly AppRegistrationStart $starter,
		private readonly AppRegistrationCallback $callback,
		private readonly ConnectionStoreInterface $store,
		private readonly IUserSession $session,
		private readonly IURLGenerator $urls,
		private readonly IL10N $l10n,
		private readonly ?AppRegistrationDisconnect $disconnector = null,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Start a registration: a page that posts the manifest to the provider.
	 *
	 * The form fields are `ownerType` (`organization` or `user`), `organization` and `name`.
	 *
	 * @param string $id The source uuid.
	 *
	 * @return TemplateResponse|RedirectResponse
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function start(string $id): TemplateResponse|RedirectResponse {
		try {
			$source = $this->source(id: $id);
			$start  = $this->starter->start(source: $source, userId: $this->userId(), form: $this->request->getParams());
		} catch (InvalidArgumentException | RuntimeException $exception) {
			return $this->back(query: ['appRegistrationError' => $exception->getMessage()]);
		}

		$response = new TemplateResponse(
			appName: $this->appName,
			templateName: 'app-registration',
			params: [
				'action'        => $start['action'],
				'field'         => $start['manifestField'],
				'manifest'      => $start['manifest'],
				'continueLabel' => $this->l10n->t('Continue to the provider'),
			],
			renderAs: TemplateResponse::RENDER_AS_BLANK
		);
		$policy   = new ContentSecurityPolicy();
		$policy->addAllowedFormActionDomain(domain: self::origin(url: $start['action']));
		$response->setContentSecurityPolicy(csp: $policy);

		return $response;
	}//end start()

	/**
	 * The provider's redirect: after creation (code and state) or after installation.
	 *
	 * @param string $id The source uuid.
	 *
	 * @return RedirectResponse
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	#[NoCSRFRequired]
	public function callback(string $id): RedirectResponse {
		try {
			$result = $this->callback->handle(source: $this->source(id: $id), userId: $this->userId(), query: $this->request->getParams());
		} catch (RuntimeException $exception) {
			return $this->back(query: ['appRegistrationError' => $exception->getMessage()]);
		}

		if ($result['redirect'] !== '') {
			return new RedirectResponse($result['redirect']);
		}

		return $this->back(query: ['appRegistration' => $result['outcome']]);
	}//end callback()

	/**
	 * Connect an app the administrator created at the provider by hand, from the
	 * credential's own fields in the request body. Admin only.
	 *
	 * @param string $id The source's uuid.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function manual(string $id): JSONResponse {
		try {
			$source = $this->source(id: $id);
		} catch (RuntimeException $exception) {
			return new JSONResponse(['message' => $exception->getMessage()], Http::STATUS_NOT_FOUND);
		}

		try {
			$result = $this->callback->manual(source: $source, userId: $this->userId(), form: $this->request->getParams());
		} catch (InvalidArgumentException | RuntimeException $exception) {
			return new JSONResponse(['message' => $exception->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(['outcome' => $result['outcome']]);
	}//end manual()

	/**
	 * Disconnect the source from the app it registered: the credential is forgotten and
	 * the registration state cleared; the app itself stays at the provider. Admin only.
	 *
	 * @param string $id The source's uuid.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function disconnect(string $id): JSONResponse {
		if ($this->disconnector === null) {
			return new JSONResponse(['message' => 'Disconnecting is not available.'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		try {
			$source = $this->source(id: $id);
		} catch (RuntimeException $exception) {
			return new JSONResponse(['message' => $exception->getMessage()], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse($this->disconnector->disconnect(source: $source));
	}//end disconnect()

	/**
	 * The source, read raw.
	 *
	 * @param string $id The source uuid.
	 *
	 * @return \OCA\OpenRegister\Db\ObjectEntity
	 *
	 * @throws RuntimeException When it does not exist.
	 */
	private function source(string $id): \OCA\OpenRegister\Db\ObjectEntity {
		$source = $this->store->findSourceRaw(uuid: $id);
		if ($source === null) {
			throw new RuntimeException(message: 'This source does not exist.');
		}

		return $source;
	}//end source()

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
	 * The scheme and host of an address, for the form-action policy.
	 *
	 * @param string $url The address.
	 *
	 * @return string
	 */
	private static function origin(string $url): string {
		$parts = parse_url($url);

		return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
	}//end origin()

	/**
	 * Back to the Connections tab of the admin settings, with the result in the query.
	 *
	 * @param array<string, string> $query The result.
	 *
	 * @return RedirectResponse
	 */
	private function back(array $query): RedirectResponse {
		$settings = $this->urls->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => AppIdentity::APP_ID]);

		return new RedirectResponse($settings.'?'.http_build_query($query).'#connections');
	}//end back()
}//end class

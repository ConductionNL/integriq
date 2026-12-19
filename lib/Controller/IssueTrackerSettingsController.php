<?php

/**
 * The admin API behind the issue-tracker sync screen.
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

use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Reads and writes the sync configuration (REQ-ITS-001) and shows the journal: the last poll run
 * with its counts, the latest conflicts and the logins no user maps (REQ-ITS-009). Admin only.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
 */
final class IssueTrackerSettingsController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string            $appName  The app name.
	 * @param IRequest          $request  The request.
	 * @param IssueSyncSettings $settings The stored configuration and journal.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IssueSyncSettings $settings,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * The configuration as stored, and the journal.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function show(): JSONResponse {
		return new JSONResponse(['configuration' => $this->settings->stored(), 'journal' => $this->settings->journal()->read()]);
	}//end show()

	/**
	 * Store a new configuration; unknown keys are dropped. Answers the stored configuration.
	 *
	 * @param mixed $configuration The configuration object from the screen.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function update(mixed $configuration=null): JSONResponse {
		if (is_array($configuration) === false) {
			return new JSONResponse(['message' => 'configuration must be an object'], Http::STATUS_BAD_REQUEST);
		}

		$this->settings->save(values: $configuration);

		return new JSONResponse(['configuration' => $this->settings->stored()]);
	}//end update()
}//end class

<?php

/**
 * The admin API behind the flow action "Publish to GitHub".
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

use OCA\Integriq\Service\IssueTrackerSync\CasePublishRunner;
use OCA\Integriq\Service\IssueTrackerSync\RequestBudgetPaused;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * `POST /api/issue-tracker/publish` with `caseIds`: publishes each case (one or in bulk) and
 * answers one outcome per case. Admin only: publishing moves a case's text off the instance.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class IssueTrackerPublishController extends Controller {
	/**
	 * The most cases one call publishes.
	 */
	public const MAX_CASES = 100;

	/**
	 * Constructor.
	 *
	 * @param string            $appName The app name.
	 * @param IRequest          $request The request.
	 * @param CasePublishRunner $runner  The publish runner.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly CasePublishRunner $runner,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Publish the given cases.
	 *
	 * @param mixed $caseIds A list of case ids, at most MAX_CASES.
	 *
	 * @return JSONResponse `outcomes`, or 400 for a bad list, or 429 when the request budget pauses the run.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function publish(mixed $caseIds=null): JSONResponse {
		if (self::validIds(caseIds: $caseIds) === false) {
			return new JSONResponse(['message' => 'caseIds must be a list of at most '.self::MAX_CASES.' case ids'], Http::STATUS_BAD_REQUEST);
		}

		try {
			return new JSONResponse(['outcomes' => $this->runner->run(caseIds: array_values($caseIds))]);
		} catch (RequestBudgetPaused) {
			return new JSONResponse(['message' => 'The GitHub request budget is paused; try again later.'], Http::STATUS_TOO_MANY_REQUESTS);
		}
	}//end publish()

	/**
	 * Whether the value is a list of non-empty strings within the cap.
	 *
	 * @param mixed $caseIds The value.
	 *
	 * @return bool
	 */
	private static function validIds(mixed $caseIds): bool {
		if (is_array($caseIds) === false || array_is_list($caseIds) === false || count($caseIds) > self::MAX_CASES) {
			return false;
		}

		return array_filter($caseIds, static fn (mixed $id): bool => is_string($id) === false || $id === '') === [];
	}//end validIds()
}//end class

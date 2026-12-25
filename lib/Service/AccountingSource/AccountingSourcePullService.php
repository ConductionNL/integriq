<?php

/**
 * Answers a sibling app's accounting-source pull by running the linked source's pull flow.
 *
 * No provider code: the source names its pull flow in `configuration.pullFlow`, and the flow
 * (shipped in a configuration package) knows the provider. Every pull is a normal, inspectable
 * flow run.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AccountingSource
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

namespace OCA\Integriq\Service\AccountingSource;

use OCA\Integriq\EventListener\ConnectionCallService;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\FlowReferenceResolver;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Resolves the connection, runs its source's pull flow and returns the run's answer or a refusal.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
 */
class AccountingSourcePullService {
	/**
	 * Which integriq path starts the run, as the flow run records it.
	 */
	public const TRIGGER = 'accounting-source-pull';

	/**
	 * Refusal: the linked source names no pull flow.
	 */
	public const NO_PULL_FLOW = 'no-pull-flow';

	/**
	 * Refusal: the linked source is disabled.
	 */
	public const SOURCE_DISABLED = 'source-disabled';

	/**
	 * Refusal: the pull flow's run failed.
	 */
	public const PULL_FAILED = 'pull-failed';

	/**
	 * Refusal: the pull flow's run left no answer on its token.
	 */
	public const NO_ANSWER = 'no-answer';

	/**
	 * Constructor.
	 *
	 * @param ConnectionCallService     $connections Resolves an app's declared connection to its linked source.
	 * @param EngineFlowRunnerInterface $flows       Runs the pull flow as a normal flow run.
	 * @param FlowReferenceResolver     $references  Turns the pull flow's slug into the imported flow's uuid.
	 */
	public function __construct(
		private readonly ConnectionCallService $connections,
		private readonly EngineFlowRunnerInterface $flows,
		private readonly FlowReferenceResolver $references,
	) {
	}//end __construct()

	/**
	 * Read one page of the app's accounting source.
	 *
	 * @param string              $app  The asking app.
	 * @param array<string,mixed> $page The page asked for: the app's declared `connection` key, the `cursor` (the last
	 *                                  mutation id the app holds; PHP_INT_MAX: balances only), `periodFrom` and
	 *                                  `periodTo` (Y-m-d, or ''), and the caller's bounds: `pageLimit` (the most
	 *                                  mutations the page holds) and `masterData` (false: a later page that already
	 *                                  holds the ledgers and relations).
	 *
	 * @return array<string,mixed> The run's answer, or `['refusal' => ['code' => ..., 'reason' => ...]]`.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-the-pull-answers-with-what-the-flow-left-on-its-token
	 */
	public function pull(string $app, array $page=[]): array {
		$linked = $this->connections->linkedSource(app: $app, connectionKey: (string)($page['connection'] ?? ''));
		if (isset($linked['refusal']) === true) {
			return $linked;
		}

		$data    = (array)$linked['source']->getObject();
		$refusal = self::sourceRefusal(data: $data, title: (string)$linked['title']);
		if ($refusal !== null) {
			return $refusal;
		}

		$context = ['pull' => self::withSourceSettings(pull: self::pullOf(app: $app, page: $page), data: $data)];
		$run     = $this->flows->run(flowId: $this->flowOf(source: $linked['source']), triggerSource: self::TRIGGER, context: $context);

		return self::answerOf(run: $run);
	}//end pull()

	/**
	 * The pull the flow reads at `context.pull`: the app, the connection, the cursor, the period and the caller's bounds.
	 *
	 * @param string              $app  The asking app.
	 * @param array<string,mixed> $page The page asked for, as pull() takes it.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-the-pull-answers-with-what-the-flow-left-on-its-token
	 */
	private static function pullOf(string $app, array $page): array {
		$pull = [
			'app'        => $app,
			'connection' => (string)($page['connection'] ?? ''),
			'cursor'     => max(0, (int)($page['cursor'] ?? 0)),
			'periodFrom' => (string)($page['periodFrom'] ?? ''),
			'periodTo'   => (string)($page['periodTo'] ?? ''),
		];

		return self::withKnown(pull: self::withBounds(pull: $pull, bounds: $page), page: $page);
	}//end pullOf()

	/**
	 * The pull with `known` (source reference => list-item hash) when the caller holds records already.
	 *
	 * Only string references with a non-empty string hash pass, so a flow can compare them as they are.
	 *
	 * @param array<string,mixed> $pull The pull so far.
	 * @param array<string,mixed> $page The caller's page.
	 *
	 * @return array<string,mixed> The pull, with `known` when there is any.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#requirement-a-sibling-apps-accounting-source-pull-runs-the-linked-sources-pull-flow-req-asp-001
	 */
	private static function withKnown(array $pull, array $page): array {
		$known = array_filter(
			(array)($page['known'] ?? []),
			static fn (mixed $hash, mixed $ref): bool => is_string($ref) === true && is_string($hash) === true && $hash !== '',
			ARRAY_FILTER_USE_BOTH
		);
		if ($known !== []) {
			$pull['known'] = $known;
		}

		return $pull;
	}//end withKnown()

	/**
	 * The pull with the caller's bounds that differ from the flow's own: a page limit above 0,
	 * and `masterData` false for a later page of a batch that already holds the ledgers and relations.
	 *
	 * @param array<string,mixed>                       $pull   The pull.
	 * @param array{pageLimit?: int, masterData?: bool} $bounds The caller's bounds.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-a-bounded-pull-hands-its-page-limit-to-the-flow
	 */
	private static function withBounds(array $pull, array $bounds): array {
		if ((int)($bounds['pageLimit'] ?? 0) > 0) {
			$pull['pageLimit'] = (int)$bounds['pageLimit'];
		}

		if (($bounds['masterData'] ?? true) === false) {
			$pull['masterData'] = false;
		}

		return $pull;
	}//end withBounds()

	/**
	 * The pull with the linked source's own pull settings (`configuration.pullSettings`) as `sourceSettings`,
	 * so a package flow reads facts of the linked account, such as its administration id, from the source.
	 *
	 * @param array<string,mixed> $pull The pull.
	 * @param array<string,mixed> $data The linked source's data.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-the-pull-carries-the-linked-sources-pull-settings
	 */
	private static function withSourceSettings(array $pull, array $data): array {
		$settings = ($data['configuration']['pullSettings'] ?? null);
		if (is_array($settings) === true && $settings !== []) {
			$pull['sourceSettings'] = $settings;
		}

		return $pull;
	}//end withSourceSettings()

	/**
	 * The uuid of the source's pull flow: `configuration.pullFlow` names it by uuid or, as a package
	 * ships it, by slug in the source's organisation. Empty when it does not resolve, so the run refuses.
	 *
	 * @param ObjectEntity $source The linked source.
	 *
	 * @return string The flow's uuid, or ''.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-a-package-names-its-pull-flow-by-slug
	 */
	private function flowOf(ObjectEntity $source): string {
		$reference = (string)((array)$source->getObject())['configuration']['pullFlow'];

		return (string)($this->references->resolve(reference: $reference, organisation: $source->getOrganisation()) ?? '');
	}//end flowOf()

	/**
	 * The answer a finished run left at `answer` on its token, else on its last item, or a refusal.
	 *
	 * No step a flow author can place writes the run token, so a package flow
	 * ends with one item that carries `answer`: a finished run's `items` are its
	 * last step's output.
	 *
	 * @param array{status: int, data: array, reason?: string} $run The runner's result.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-a-failed-run-refuses
	 */
	private static function answerOf(array $run): array {
		if ((int)($run['status'] ?? 0) !== 200) {
			$reason = 'The accounting source\'s pull flow did not finish: ' . (string)($run['reason'] ?? 'failed') . '.';
			return self::refusal(code: self::PULL_FAILED, reason: $reason);
		}

		$answer = ($run['data']['context']['token']['answer'] ?? ($run['data']['items'][0]['json']['answer'] ?? null));
		if (is_array($answer) === false) {
			return self::refusal(code: self::NO_ANSWER, reason: 'The accounting source\'s pull flow ended without an answer.');
		}

		return $answer;
	}//end answerOf()

	/**
	 * Why the linked source cannot be pulled, or null when it can.
	 *
	 * @param array<string,mixed> $data  The source's data.
	 * @param string              $title The connection's title.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/accounting-source-pull/spec.md#scenario-a-source-without-a-pull-flow-refuses
	 */
	private static function sourceRefusal(array $data, string $title): ?array {
		$flow = ($data['configuration']['pullFlow'] ?? null);
		if (is_string($flow) === false || trim($flow) === '') {
			return self::refusal(code: self::NO_PULL_FLOW, reason: sprintf('The source of the connection "%s" names no pull flow.', $title));
		}

		if (($data['isEnabled'] ?? false) !== true) {
			return self::refusal(code: self::SOURCE_DISABLED, reason: sprintf('The source of the connection "%s" is disabled.', $title));
		}

		return null;
	}//end sourceRefusal()

	/**
	 * A structured refusal.
	 *
	 * @param string $code   The refusal code.
	 * @param string $reason The human-readable reason.
	 *
	 * @return array{refusal: array{code: string, reason: string}}
	 */
	private static function refusal(string $code, string $reason): array {
		return ['refusal' => ['code' => $code, 'reason' => $reason]];
	}//end refusal()
}//end class

<?php

/**
 * Integriq Flow Node Support.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The two small run-time questions both contributed nodes have to answer, and
 * the honest answer to each given what OpenRegister's engine hands a node.
 *
 * WHY THIS EXISTS AT ALL — an upstream gap, stated rather than hidden.
 * `RegistryStepDispatcher` calls `IFlowNode::execute($items, $step['config'],
 * $context)`. It passes the step's CONFIG, not the step. So a node cannot see
 * two things it is specified to react to:
 *
 *  - the step's `id`, which every error message here is required to name; and
 *  - the step's `onError` policy, which decides whether a per-item failure
 *    should be carried on the item (`continue`) or raised (`stop` /
 *    `dead_letter`).
 *
 * Both are read here from the best source available, in order: the run context
 * first (so the moment OpenRegister starts supplying either, it wins with no
 * change here), then a node-config mirror the author may write. The config
 * mirror is documented, validated, and is the ONLY way an author can get
 * per-item error state today — a mirror that disagrees with the step's real
 * `onError` is an authoring mistake, not a security boundary, because the
 * engine still applies its own policy to anything this node raises.
 *
 * Raised upstream so this can be deleted: `IFlowNode::execute()` should receive
 * the step, or the dispatcher should put `stepId` / `onError` into `$context`.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use Closure;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\FlowRunMode;
use OCA\OpenRegister\Service\Flow\FlowStepReport;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Reads the step id and the `onError` policy a node needs but is not handed.
 *
 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/tasks.md#task-1-flow-node-scaffolding-guarded-registration-shared-helpers
 */
final class FlowNodeSupport {

	/**
	 * The `onError` policies a step may declare.
	 *
	 * Mirrors `FlowEngine`'s `ON_ERROR_STOP` / `ON_ERROR_CONTINUE` /
	 * `ON_ERROR_DEAD_LETTER`. Declared here rather than on a node class so
	 * reading it never pulls `IFlowNode` into scope — the whole point of the
	 * guarded registration is that Integriq's flow classes are only ever
	 * loaded on an instance whose OpenRegister actually has a flow engine.
	 *
	 * @var array<int, string>
	 */
	public const ON_ERROR_POLICIES = [
		'stop',
		'continue',
		'dead_letter',
	];

	/**
	 * The item key carrying explicit error state under `onError: continue`.
	 *
	 * Deliberately NOT the author's output key: an item that failed must be
	 * structurally distinguishable from one that succeeded, so a downstream
	 * step branching on the output key finds nothing there rather than
	 * something empty-but-plausible.
	 *
	 * @var string
	 */
	public const ERROR_KEY = '__error';

	/**
	 * The context key OpenRegister carries the executing run's uuid under (`FlowRunContext::CONTEXT_RUN`).
	 *
	 * @var string
	 */
	public const RUN_CONTEXT_KEY = 'x-openregister-attribution-run';

	/**
	 * The step's id, for error messages and item-borne error state.
	 *
	 * @param array $config The step's authored configuration.
	 * @param array $context The run context.
	 * @param string $nodeId The node type id, used when nothing names the step.
	 *
	 * @return string The step id, or the node id when the step is unnamed.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public static function stepId(array $config, array $context, string $nodeId): string {
		$candidates = [
			($context['stepId'] ?? null),
			($context['step']['id'] ?? null),
			($config['stepId'] ?? null),
			($config['id'] ?? null),
		];

		foreach ($candidates as $candidate) {
			if (is_string($candidate) === true && trim($candidate) !== '') {
				return trim($candidate);
			}
		}

		return $nodeId;
	}//end stepId()

	/**
	 * Whether the run is a dry run, by the context the engine passes.
	 *
	 * Asks OpenRegister's one dry-run flag, so integriq never reads a key of its own.
	 *
	 * @param array $context The run context.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-dry-run-performs-the-reading-steps-and-simulates-the-writing-steps-req-fng-003
	 */
	public static function isDryRun(array $context): bool {
		return (new FlowRunMode())->isDryRun(context: $context);
	}//end isDryRun()

	/**
	 * The uuid of the executing flow run, or '' when the step runs outside a run (the flow tester, a unit test).
	 *
	 * @param array $context The run context.
	 *
	 * @return string The run uuid, or ''.
	 *
	 * @spec openspec/changes/flow-node-gaps/specs/flow-sync-steps/spec.md#requirement-a-flow-advances-the-incremental-cursor-only-after-a-successful-run-req-fng-001
	 */
	public static function runUuid(array $context): string {
		return trim((string)($context[self::RUN_CONTEXT_KEY] ?? ($context['runUuid'] ?? '')));
	}//end runUuid()

	/**
	 * The step's `onError` policy as the node can see it.
	 *
	 * Defaults to `stop`: a failure that nobody has explicitly asked to be
	 * survivable must not be survived quietly.
	 *
	 * @param array $config The step's authored configuration.
	 * @param array $context The run context.
	 *
	 * @return string One of `stop`, `continue`, `dead_letter`.
	 *
	 * @spec openspec/changes/archive/2026-11-12-integriq-flow-nodes/specs/flow-nodes/spec.md
	 */
	public static function onErrorPolicy(array $config, array $context): string {
		$candidates = [
			($context['step']['onError'] ?? null),
			($context['stepOnError'] ?? null),
			($config['onError'] ?? null),
		];

		foreach ($candidates as $candidate) {
			if (is_string($candidate) === false) {
				continue;
			}

			$policy = strtolower(trim($candidate));
			if (in_array($policy, self::ON_ERROR_POLICIES, true) === true) {
				return $policy;
			}
		}

		return 'stop';
	}//end onErrorPolicy()

	/**
	 * Reject an `onError` value outside the known policies, at flow-save time.
	 *
	 * Shared by every node that mirrors the step's `onError` policy into its
	 * config vocabulary, so the accepted spellings cannot drift between nodes.
	 *
	 * @param array $config The step's authored configuration.
	 * @param IL10N $l10n Translations for the rejection message.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the value is not a known policy.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function assertOnError(array $config, IL10N $l10n): void {
		if (array_key_exists('onError', $config) === false) {
			return;
		}

		$policy = strtolower(trim((string)$config['onError']));
		if (in_array($policy, self::ON_ERROR_POLICIES, true) === false) {
			throw new UnexpectedValueException(
				$l10n->t(
					'The "onError" field must be one of %1$s.',
					[implode(', ', self::ON_ERROR_POLICIES)]
				)
			);
		}

	}//end assertOnError()

	/**
	 * The config-form field of a page-level node's on-error policy.
	 *
	 * @param IL10N $l10n Translates the label and help.
	 *
	 * @return array<string, string> The field definition.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function onErrorField(IL10N $l10n): array {
		return [
			'key' => 'onError',
			'label' => $l10n->t('On error'),
			'type' => 'text',
			'help' => $l10n->t(
				'What a failed item does to the run: stop, continue or dead_letter.'
			),
		];
	}//end onErrorField()

	/**
	 * Reject a reference field that is inline or empty, at flow-save time.
	 *
	 * Every page-level sync node names an ALREADY-CONFIGURED object — a
	 * mapping, a synchronization — and never accepts an inline definition:
	 * an object edited through its own surface is versioned, reviewable and
	 * shared; one buried in a flow document is none of those.
	 *
	 * @param array $config The step's authored configuration.
	 * @param string $key The config key carrying the reference.
	 * @param IL10N $l10n Translations for the rejection message.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the reference is inline or empty.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function assertReference(array $config, string $key, IL10N $l10n): void {
		$reference = ($config[$key] ?? null);
		if (is_array($reference) === true) {
			throw new UnexpectedValueException(
				$l10n->t(
					'The "%1$s" field must reference an existing %1$s; an inline definition '
					. 'is not accepted and this step never creates one.',
					[$key]
				)
			);
		}

		if (trim((string)($reference ?? '')) === '') {
			throw new UnexpectedValueException(
				$l10n->t(
					'The "%1$s" field must name a configured %1$s (its uuid, slug or reference).',
					[$key]
				)
			);
		}

	}//end assertReference()

	/**
	 * Use an optional dot-path config value, falling back to its default.
	 *
	 * @param mixed $value The authored value (null when the key is absent).
	 * @param string $default The default path.
	 *
	 * @return string The path to use.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function pathOrDefault(mixed $value, string $default): string {
		$path = trim((string)($value ?? ''));
		if ($path === '') {
			return $default;
		}

		return $path;
	}//end pathOrDefault()

	/**
	 * Reject optional config keys that are set but not a usable dot-path.
	 *
	 * Pass only the optional path keys of the step's configuration (for example
	 * `array_intersect_key($config, array_flip([...]))`); every key present
	 * must hold a non-empty string.
	 *
	 * @param array $paths The optional path keys present in the configuration.
	 * @param IL10N $l10n Translations for the rejection message.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When a value is set but unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function assertOptionalPaths(array $paths, IL10N $l10n): void {
		foreach ($paths as $key => $value) {
			if (is_string($value) === false || trim($value) === '') {
				throw new UnexpectedValueException(
					$l10n->t('The "%1$s" field must be a non-empty dot-path when set.', [$key])
				);
			}
		}

	}//end assertOptionalPaths()

	/**
	 * Whether a config value is a non-empty list of non-empty strings, such as field paths.
	 *
	 * @param mixed $value The config value.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public static function isPathList(mixed $value): bool {
		if (is_array($value) === false || $value === [] || array_is_list($value) === false) {
			return false;
		}

		foreach ($value as $path) {
			if (is_string($path) === false || trim($path) === '') {
				return false;
			}
		}

		return true;
	}//end isPathList()

	/**
	 * Write a node's own summary for this hop onto the run log.
	 *
	 * The engine hands a {@see FlowStepReport} through the context and drains
	 * it onto the step's log entry after each hop. Silently a no-op when the
	 * handle is absent: a run from before this handle existed, or a caller
	 * that never wired one. The report must stay small and JSON-serialisable;
	 * the run log is kept for months.
	 *
	 * @param array $context The run context.
	 * @param string $key The entry's key within the step's `report` map.
	 * @param array $report The summary, in `{bucket: {count: n}}` shape.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function report(array $context, string $key, array $report): void {
		$handle = ($context[FlowStepReport::CONTEXT_KEY] ?? null);
		if (($handle instanceof FlowStepReport) === false) {
			return;
		}

		$handle->put(key: $key, value: $report);
	}//end report()

	/**
	 * The run of one node's step: the step id, policy and output key read from the call.
	 *
	 * `$node` names the node: `id` (its node id), `name` (its class name, for the
	 * log line), `output` (its default output key), `logger`, and `failure`,
	 * fn (string $stepId, Throwable $error): FlowNodeException.
	 *
	 * @param FlowNodeCall                                                                               $call The call.
	 * @param array{id: string, name: string, output: string, logger: LoggerInterface, failure: Closure} $node The node.
	 *
	 * @return FlowItemRun The run.
	 */
	public static function itemRun(FlowNodeCall $call, array $node): FlowItemRun {
		$stepId = self::stepId(config: $call->config, context: $call->context, nodeId: $node['id']);
		return new FlowItemRun(
			step: [
				'stepId' => $stepId,
				'onError' => self::onErrorPolicy(config: $call->config, context: $call->context),
				'output' => self::outputKey(config: $call->config, default: $node['output']),
				'node' => $node['name'],
				'logger' => $node['logger'],
				'failure' => fn (Throwable $error): Throwable => ($node['failure'])($stepId, $error),
			]
		);
	}//end itemRun()

	/**
	 * The json key a node writes its result to: the config's `output`, else the node's default.
	 *
	 * @param array<string, mixed> $config  The node config.
	 * @param string               $default The node's default output key.
	 *
	 * @return string The output key.
	 */
	private static function outputKey(array $config, string $default): string {
		$output = trim((string)($config['output'] ?? ''));
		if ($output === '') {
			return $default;
		}

		return $output;
	}//end outputKey()

	/**
	 * The item key a refused item carries its refusal under: `{reason}`, plus the `mapping` and `step` that refused it.
	 *
	 * A mapping refuses an item by answering `{"_rejected": {"reason": "..."}}`
	 * (OpenRegister's mapping `fail()`); a flow can set the same key itself, for
	 * example on the branch a filter or route sends refused items to. A
	 * contract-commit step records the reason as the contract's `lastError`.
	 *
	 * @var string
	 */
	public const REJECTED_KEY = '_rejected';

	/**
	 * The refusal a mapped result carries, or null when the mapping did not refuse the item.
	 *
	 * @param mixed $mapped The mapped result.
	 *
	 * @return array{reason: string}|null The refusal.
	 *
	 * @spec openspec/changes/flow-call-paging-and-refusals/specs/flow-sync-steps/spec.md#requirement-a-refused-item-reaches-the-contracts-last-error-req-fng-004
	 */
	public static function rejectionOf(mixed $mapped): ?array {
		if (is_array($mapped) === false || array_key_exists(self::REJECTED_KEY, $mapped) === false) {
			return null;
		}

		$rejected = $mapped[self::REJECTED_KEY];
		$reason = $rejected;
		if (is_array($rejected) === true) {
			$reason = ($rejected['reason'] ?? '');
		}

		if (is_scalar($reason) === false) {
			$reason = '';
		}

		return ['reason' => trim((string)$reason)];
	}//end rejectionOf()
}//end class

<?php

/**
 * Integriq ContentScrubNode flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `integriq.content-scrub`: runs the outbound content guard's detectors over
 * configured fields of every item. Mode `report` only counts, `redact`
 * replaces each finding with `[REDACTED:<type>]`, and `block` leaves the
 * fields as they are and marks the item blocked with the redacted proposal.
 * Which detectors run, which finding types count, and the detector options
 * are step configuration (ScrubProfile), so a configuration package sets the
 * policy and the code names no provider.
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
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use InvalidArgumentException;
use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\Integriq\Service\OutboundContentGuard\ScrubProfile;
use OCA\OpenRegister\Service\Flow\FlowItems;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCA\OpenRegister\Service\Flow\IFlowSideEffectFree;
use OCP\IL10N;
use OCP\WorkflowEngine\IManager;
use UnexpectedValueException;

/**
 * Scrubs secrets and personal data from the configured fields of each item.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate, FlowItems, FlowNodeSupport and ScrubProfile::fromConfig are pure helpers every node shares.
 *
 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
 */
class ContentScrubNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm, IFlowSideEffectFree {

	/**
	 * The step type.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::CONTENT_SCRUB;

	/**
	 * The modes a step runs in.
	 *
	 * @var list<string>
	 */
	public const MODES = ['report', 'redact', 'block'];

	/**
	 * The item key the findings go to unless the step names another.
	 *
	 * @var string
	 */
	private const DEFAULT_OUTPUT = '_scrub';

	/**
	 * Constructor.
	 *
	 * @param OutboundContentGuard $guard The detectors.
	 * @param IL10N                $l10n  Translations.
	 */
	public function __construct(
		private readonly OutboundContentGuard $guard,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The step type.
	 *
	 * @return string The type identifier.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function getId(): string {
		return self::NODE_ID;
	}//end getId()

	/**
	 * The palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Scrub secrets and personal data');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Finds secrets, key material and personal data in the chosen fields. Reports them, redacts them, or blocks the record for review.'
		);
	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function getIcon(): string {
		return 'eye-off-outline';
	}//end getIcon()

	/**
	 * Available to admin and user flows.
	 *
	 * @param int $scope The workflow scope.
	 *
	 * @return bool Whether the step may be used there.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function isAvailableForScope(int $scope): bool {
		return in_array($scope, [IManager::SCOPE_ADMIN, IManager::SCOPE_USER], true);
	}//end isAvailableForScope()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function configKeys(): array {
		return ['fields', 'mode', 'detectors', 'types', 'everyOccurrence', 'personContext', 'output'];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'fields',
				'label' => $this->l10n->t('Fields'),
				'type' => 'list',
				'help' => $this->l10n->t('The record fields to scrub, as dot paths such as description, or comments.*.body for every comment.'),
				'required' => true,
			],
			[
				'key' => 'mode',
				'label' => $this->l10n->t('Mode'),
				'type' => 'select',
				'help' => $this->l10n->t('Report only counts findings, redact replaces them, block keeps the record for review.'),
				'options' => [
					['value' => 'report', 'label' => $this->l10n->t('Report')],
					['value' => 'redact', 'label' => $this->l10n->t('Redact')],
					['value' => 'block', 'label' => $this->l10n->t('Block')],
				],
			],
			[
				'key' => 'detectors',
				'label' => $this->l10n->t('Detectors'),
				'type' => 'list',
				'help' => $this->l10n->t('Leave empty to run all of them: keyMaterial, secret, personalData and denylist.'),
			],
			[
				'key' => 'types',
				'label' => $this->l10n->t('Finding types'),
				'type' => 'list',
				'help' => $this->l10n->t('Leave empty to keep every finding type, or name the ones that count, such as bsn or password.'),
			],
		];
	}//end configForm()

	/**
	 * Refuse a configuration this node cannot honour.
	 *
	 * @param array $config The step's configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the fields, mode or profile are invalid.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function validateConfig(array $config): void {
		if (FlowConfigPaths::isPathList(value: ($config['fields'] ?? null)) === false) {
			throw new UnexpectedValueException($this->l10n->t('A scrub step needs "fields": a list of field paths.'));
		}

		if (in_array(($config['mode'] ?? 'redact'), self::MODES, true) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "mode" of a scrub step must be "report", "redact" or "block".'));
		}

		if (isset($config['output']) === true) {
			FlowConfigGuard::assertOutputKeyAllowed(outputKey: (string)$config['output'], l10n: $this->l10n);
		}

		try {
			ScrubProfile::fromConfig(config: $config);
		} catch (InvalidArgumentException $exception) {
			throw new UnexpectedValueException($exception->getMessage(), 0, $exception);
		}
	}//end validateConfig()

	/**
	 * Scrub every item.
	 *
	 * @param FlowNodeCall $call The items, the step configuration and the run context.
	 *
	 * @return array The items, scrubbed or marked.
	 *
	 * @throws UnexpectedValueException When the configuration is invalid.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public function execute(FlowNodeCall $call): array {
		if ($call->items === []) {
			return [];
		}

		$this->validateConfig(config: $call->config);
		$step = [
			'fields' => array_values(array_map('trim', $call->config['fields'])),
			'mode' => (string)($call->config['mode'] ?? 'redact'),
			'output' => $this->outputKey(config: $call->config),
			'profile' => ScrubProfile::fromConfig(config: $call->config),
		];

		$out     = [];
		$counts  = [];
		$blocked = 0;
		foreach (array_values($call->items) as $index => $item) {
			$scrubbed = $this->scrubItem(json: (array)($item['json'] ?? []), step: $step);
			foreach ($scrubbed['findings'] as $type => $count) {
				$counts[$type] = (($counts[$type] ?? 0) + $count);
			}

			$blocked += (int)$scrubbed['blocked'];
			$out[]    = FlowItems::item(json: $scrubbed['json'], binary: (array)($item['binary'] ?? []), fromItemIndex: $index);
		}

		$report = array_map(static fn (int $count): array => ['count' => $count], $counts);
		if ($step['mode'] === 'block') {
			$report['blocked'] = ['count' => $blocked];
		}

		FlowNodeSupport::report(context: $call->context, key: 'scrub', report: $report);

		return $out;
	}//end execute()

	/**
	 * Scrub the configured fields of one item.
	 *
	 * @param array<string, mixed>                                                            $json The item.
	 * @param array{fields: list<string>, mode: string, output: string, profile: ScrubProfile} $step The step settings.
	 *
	 * @return array{json: array<string, mixed>, findings: array<string, int>, blocked: bool}
	 */
	private function scrubItem(array $json, array $step): array {
		[$findings, $perField, $proposal] = $this->scanFields(json: $json, step: $step);

		$blocked = ($step['mode'] === 'block' && $findings !== []);
		$result  = ['findings' => $findings, 'fields' => $perField, 'blocked' => $blocked];
		if ($blocked === true) {
			$result['proposal'] = $proposal;
		}

		if ($step['mode'] === 'redact') {
			foreach ($proposal as $path => $redacted) {
				$json = FlowTemplate::write(json: $json, path: $path, value: $redacted);
			}
		}

		return ['json' => FlowTemplate::write(json: $json, path: $step['output'], value: $result), 'findings' => $findings, 'blocked' => $blocked];
	}//end scrubItem()

	/**
	 * Scrub every configured field of an item and collect what the guard found.
	 *
	 * @param array<string, mixed> $json The item.
	 * @param array{fields: list<string>, mode: string, output: string, profile: ScrubProfile} $step The step settings.
	 *
	 * @return array{0: array<string, int>, 1: array<string, array<string, int>>, 2: array<string, string>}
	 *     The findings per type, per field, and the redacted proposal per field.
	 *
	 * @spec openspec/changes/flow-call-paging-and-refusals/specs/flow-sync-steps/spec.md#requirement-content-scrub-reaches-every-element-of-a-list-req-fng-005
	 */
	private function scanFields(array $json, array $step): array {
		$findings = [];
		$perField = [];
		$proposal = [];
		foreach ($this->concretePaths(paths: $step['fields'], json: $json) as $path) {
			$value = FlowTemplate::lookup(path: $path, json: $json);
			if (is_scalar($value) === false || is_bool($value) === true) {
				continue;
			}

			$verdict = $this->guard->scrub(text: (string)$value, profile: $step['profile']);
			if ($verdict->blocked() === false) {
				continue;
			}

			$perField[$path] = $verdict->countsByType();
			$proposal[$path] = $verdict->redacted;
			foreach ($perField[$path] as $type => $count) {
				$findings[$type] = (($findings[$type] ?? 0) + $count);
			}
		}

		return [$findings, $perField, $proposal];
	}//end scanFields()

	/**
	 * The configured paths with every `*` segment expanded to each key of the list (or object) at that point.
	 *
	 * `comments.*.body` names the body of every comment, however many there
	 * are; a path without `*` is kept as it is. A `*` over a missing or scalar
	 * value names nothing.
	 *
	 * @param list<string>         $paths The configured field paths.
	 * @param array<string, mixed> $json  The item.
	 *
	 * @return list<string> The concrete paths, in item order.
	 *
	 * @spec openspec/changes/flow-call-paging-and-refusals/specs/flow-sync-steps/spec.md#requirement-content-scrub-reaches-every-element-of-a-list-req-fng-005
	 */
	private function concretePaths(array $paths, array $json): array {
		$concrete = [];
		foreach ($paths as $path) {
			$concrete = array_merge($concrete, $this->expand(prefix: '', segments: explode('.', $path), value: $json));
		}

		return array_values(array_unique($concrete));
	}//end concretePaths()

	/**
	 * The concrete paths one configured path names below a value.
	 *
	 * @param string            $prefix   The concrete path walked so far.
	 * @param list<string>      $segments The segments still to walk.
	 * @param mixed             $value    The value at the prefix.
	 *
	 * @return list<string>
	 */
	private function expand(string $prefix, array $segments, mixed $value): array {
		if ($segments === []) {
			return [$prefix];
		}

		$segment = array_shift($segments);
		if ($segment !== '*') {
			$next = null;
			if (is_array($value) === true) {
				$next = ($value[$segment] ?? null);
			}

			return $this->expand(prefix: $this->join(prefix: $prefix, segment: $segment), segments: $segments, value: $next);
		}

		if (is_array($value) === false) {
			return [];
		}

		$paths = [];
		foreach ($value as $key => $member) {
			$paths = array_merge($paths, $this->expand(prefix: $this->join(prefix: $prefix, segment: (string)$key), segments: $segments, value: $member));
		}

		return $paths;
	}//end expand()

	/**
	 * A dotted path with one more segment.
	 *
	 * @param string $prefix  The path so far, '' at the root.
	 * @param string $segment The segment.
	 *
	 * @return string
	 */
	private function join(string $prefix, string $segment): string {
		if ($prefix === '') {
			return $segment;
		}

		return $prefix . '.' . $segment;
	}//end join()

	/**
	 * The item key the findings go to.
	 *
	 * @param array<string, mixed> $config The step configuration.
	 *
	 * @return string The key.
	 */
	private function outputKey(array $config): string {
		$output = trim((string)($config['output'] ?? ''));
		if ($output === '') {
			return self::DEFAULT_OUTPUT;
		}

		return $output;
	}//end outputKey()
}//end class

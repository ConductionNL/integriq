<?php

/**
 * The semantic half of the synchronization → flow migration refusal surface.
 *
 * WHY THIS IS ITS OWN CLASS. `SynchronizationFlowGenerator` does two separable
 * jobs: it decides whether a synchronization CAN be expressed as a flow, and it
 * assembles the document. The refusal surface is the larger half by complexity,
 * and the generator had reached its phpmd class-complexity budget — adding the
 * `payloadFrom` support tipped it from 49 to 54 against a threshold of 50.
 *
 * Splitting the two shed the budget permanently rather than shaving branches
 * until the number happened to fit. These two methods were the natural seam:
 * unlike the transport and field refusals they depend on NOTHING but
 * translations, so they move without dragging shared helpers behind them.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCP\IL10N;

/**
 * Refusals about what a synchronization MEANS, as opposed to how it is wired.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
class SynchronizationSemanticRefusals {

	/**
	 * The only sync mode the decomposed flow expresses.
	 *
	 * @var string
	 */
	private const SUPPORTED_SYNC_MODE = 'full';

	/**
	 * The engine class that applies a step's `condition` (openregister#14528).
	 *
	 * Named as a string so this class loads on an OpenRegister without it.
	 *
	 * @var string
	 */
	private const ENGINE_STEP_CONDITION = 'OCA\\OpenRegister\\Service\\Flow\\FlowStepCondition';

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Translations, so a refusal reads as a sentence.
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {

	}//end __construct()

	/**
	 * Refusals about what the synchronization means rather than how it is wired.
	 *
	 * Each of these changes WHICH objects are synchronised, or what happens
	 * around the write. A generated flow that omitted one would run green and
	 * do less than the synchronization it replaced.
	 *
	 * @param array $synchronization The synchronization's serialised record.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public function refusalsFor(array $synchronization): array {
		$sourceConfig = (array)($synchronization['sourceConfig'] ?? []);
		$reasons = [];

		$syncMode = trim((string)($synchronization['syncMode'] ?? self::SUPPORTED_SYNC_MODE));
		if ($syncMode !== '' && $syncMode !== self::SUPPORTED_SYNC_MODE) {
			$reasons[] = $this->l10n->t(
				'syncMode "%1$s": no step carries the cursor watermark, and the stale sweep refuses an incremental pass.',
				[$syncMode]
			);
		}

		// `sourceHashMapping` is no refusal any more: the contract step runs it
		// before the hash (`hashMapping`), as the legacy engine does.
		// `targetSourceMapping` is gone (Ruben, 8 Dec 2026, #2172): a synchronization
		// runs one way, and sending changes back to the source is a flow.
		// `actions` is NOT in this list any more. It used to be, and it was the
		// single largest cause of refusal on the instance — 74 of 79. It is
		// judged by the generator instead, because deciding whether a rule is
		// expressible needs the RULE, and this class deliberately depends on
		// nothing but translations. A blanket refusal here could only ever say
		// "there are actions"; the generator can say which ones, and emit
		// steps for the ones that have an equivalent.
		if ((array)($synchronization['followUps'] ?? []) !== []) {
			$reasons[] = $this->l10n->t(
				'%1$s: this synchronization declares them and no generated step evaluates them.',
				['followUps']
			);
		}

		// The message-schema gate (REQ-MSV-003) runs in the legacy item path only;
		// in mode refuse it stops items the generated flow would write (#1968).
		foreach (['sourceConfig', 'targetConfig'] as $side) {
			if ($this->declaresMessageSchema(config: (array)($synchronization[$side] ?? [])) === true) {
				$reasons[] = $this->l10n->t(
					'%1$s.validation: the message schema is checked in the legacy run only, and no generated step checks it.',
					[$side]
				);
			}
		}

		return array_merge(
			$reasons,
			$this->conditionRefusals(conditions: ($synchronization['conditions'] ?? []), sourceConfig: $sourceConfig),
			$this->sourceConfigRefusals(sourceConfig: $sourceConfig)
		);
	}//end refusalsFor()

	/**
	 * Whether a reference-rewrite config is present in a shape the step cannot read.
	 *
	 * @param array  $sourceConfig The synchronization's source configuration.
	 * @param string $key          `originIdsToReplace` or `idsToReplaceWithTargetIdsBeforeRules`.
	 *
	 * @return boolean True when it is set but unreadable.
	 */
	private function unreadableReferences(array $sourceConfig, string $key): bool {
		foreach (array_keys($sourceConfig) as $name) {
			if (str_starts_with((string)$name, $key . '.') === true) {
				return true;
			}
		}

		$references = ($sourceConfig[$key] ?? null);
		if ($references === null || $references === []) {
			return false;
		}

		return (is_array($references) === false || array_is_list($references) === true);
	}//end unreadableReferences()

	/**
	 * Whether a config block declares a message schema, nested or dotted.
	 *
	 * @param array $config The sourceConfig or targetConfig.
	 *
	 * @return boolean True when `validation.messageSchema` is set.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-generated-flow-fetches-exactly-what-the-synchronization-fetches
	 */
	private function declaresMessageSchema(array $config): bool {
		$nested = ((array)($config['validation'] ?? []))['messageSchema'] ?? '';
		$dotted = ($config['validation.messageSchema'] ?? '');

		return (is_string($nested) === true && trim($nested) !== '') || (is_string($dotted) === true && trim($dotted) !== '');
	}//end declaresMessageSchema()

	/**
	 * Refusals about `conditions`, which otherwise become a drop gate (integriq#1968).
	 *
	 * Only what the gate cannot carry is refused: a path the flow item has no
	 * equivalent for, an operator that rebinds `var`, an unreadable shape, and
	 * extra data the legacy engine fetches before judging, which no generated
	 * step fetches.
	 *
	 * @param mixed $conditions   The synchronization's `conditions`.
	 * @param array $sourceConfig The synchronization's source configuration.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-a-synchronizations-conditions-become-a-drop-gate-on-the-generated-flow
	 */
	private function conditionRefusals(mixed $conditions, array $sourceConfig): array {
		$translator = new SynchronizationConditions();
		if ($translator->declared(conditions: $conditions) === false) {
			return [];
		}

		$reasons = [];
		// An engine without step conditions ignores the gate's keys, and the flow
		// would write every item the synchronization screens out.
		if (class_exists(self::ENGINE_STEP_CONDITION) === false) {
			$reasons[] = $this->l10n->t('conditions: this OpenRegister does not apply step conditions yet, so the gate would be ignored.');
		}

		$problems = $translator->problemsIn(conditions: $conditions);
		if ($problems['shape'] === true) {
			$reasons[] = $this->l10n->t('conditions: not a JsonLogic expression or a list of them, so no step can evaluate them.');
		}

		if ($problems['paths'] !== []) {
			$reasons[] = $this->l10n->t(
				'conditions read %1$s, which the generated flow item does not carry.',
				[implode(', ', $problems['paths'])]
			);
		}

		if ($problems['scopes'] !== []) {
			$reasons[] = $this->l10n->t(
				'conditions use %1$s, which rebind what "var" means inside them, so the paths cannot be rewritten onto the flow item.',
				[implode(', ', $problems['scopes'])]
			);
		}

		$before = ($sourceConfig['fetchExtraDataBeforeConditions'] ?? false);
		if ($before === true || $before === 'true') {
			$reasons[] = $this->l10n->t(
				'sourceConfig.fetchExtraDataBeforeConditions: the conditions judge extra data that no generated step fetches.'
			);
		}

		return $reasons;
	}//end conditionRefusals()

	/**
	 * Refusals hidden inside `sourceConfig`.
	 *
	 * @param array $sourceConfig The synchronization's source configuration.
	 *
	 * @return array<int, string> The refusal reasons.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	private function sourceConfigRefusals(array $sourceConfig): array {
		$reasons = [];

		if ((array)($sourceConfig['subObjects'] ?? []) !== []) {
			$reasons[] = $this->l10n->t(
				'sourceConfig.subObjects: nested objects are written and contracted by the legacy engine only.'
			);
		}

		if ((bool)($sourceConfig['requiresApproval'] ?? false) === true) {
			$reasons[] = $this->l10n->t(
				'sourceConfig.requiresApproval: the write would bypass the approval gate the synchronization requires.'
			);
		}

		// Origin-id rewriting is a step now (openconnector.resolve-references,
		// #1968). Refused only in a shape that step cannot read: not an object
		// shaped like the written one, or written as dotted top-level keys.
		foreach (['originIdsToReplace', 'idsToReplaceWithTargetIdsBeforeRules'] as $key) {
			if ($this->unreadableReferences(sourceConfig: $sourceConfig, key: $key) === false) {
				continue;
			}

			$reasons[] = $this->l10n->t(
				'sourceConfig.%1$s: not an object shaped like the written object, so the reference step cannot read it.',
				[$key]
			);
		}

		return $reasons;
	}//end sourceConfigRefusals()
}//end class

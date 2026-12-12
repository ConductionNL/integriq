<?php

/**
 * Integriq FlowRuleLookup.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Resolves the rule a rule-running flow step names, and refuses a missing rule
 * or one of another type with a failure that names it.
 *
 * @category Service
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://Integriq.app
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use Throwable;

/**
 * Loads a rule by uuid or slug and checks its type.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class FlowRuleLookup {

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objects OpenRegister's object store.
	 * @param IL10N $l10n Translations.
	 */
	public function __construct(
		private readonly ORObjectService $objects,
		private readonly IL10N $l10n,
	) {

	}//end __construct()

	/**
	 * The rule's stored data.
	 *
	 * @param string $ruleRef The rule's uuid or slug.
	 * @param string $type The rule type the step runs.
	 * @param string $kind The failure kind the step reports.
	 *
	 * @return array The rule data (`type`, `configuration`, ...).
	 *
	 * @throws FlowNodeException When it is missing or of another type.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function resolve(string $ruleRef, string $type, string $kind): array {
		return $this->find(ruleRef: $ruleRef, type: $type, kind: $kind)->getObject();

	}//end resolve()

	/**
	 * The rule itself, for rule classes that take the entity.
	 *
	 * @param string $ruleRef The rule's uuid or slug.
	 * @param string $type The rule type the step runs.
	 * @param string $kind The failure kind the step reports.
	 *
	 * @return ObjectEntity The rule.
	 *
	 * @throws FlowNodeException When it is missing or of another type.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function find(string $ruleRef, string $type, string $kind): ObjectEntity {
		try {
			$rule = $this->objects->find(
				id: $ruleRef,
				options: new ObjectFindOptions(register: 'integriq', schema: 'rule')
			);
		} catch (Throwable $exception) {
			$rule = null;
		}

		if ($rule === null) {
			throw new FlowNodeException(
				message: $this->l10n->t('Rule "%1$s" was not found.', [$ruleRef]),
				details: ['kind' => $kind, 'rule' => $ruleRef]
			);
		}

		$data = $rule->getObject();
		$found = trim((string)($data['type'] ?? ''));
		if ($found !== $type) {
			throw new FlowNodeException(
				message: $this->l10n->t('Rule "%1$s" is of type "%2$s", not %3$s.', [$ruleRef, $found, $type]),
				details: ['kind' => $kind, 'rule' => $ruleRef]
			);
		}

		return $rule;

	}//end find()
}//end class

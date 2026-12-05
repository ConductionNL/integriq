<?php

/**
 * Integriq CompositeFanoutNode flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.composite-fanout`: runs one configured `composite_fanout`
 * rule against every item. The record is the composite body; the rule creates
 * the configured parent and its children as one operation, rolling every write
 * back when a child fails, and the record becomes the created parent. The work
 * is {@see \OCA\Integriq\Rule\CompositeFanoutRule}, the same class the
 * endpoint uses. A refused child fails the item.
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

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Rule\CompositeFanoutRule;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Runs one `composite_fanout` rule over a page of items.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class CompositeFanoutNode extends RuleItemNode {

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::COMPOSITE_FANOUT;

	/**
	 * Constructor.
	 *
	 * @param CompositeFanoutRule $compositeFanout The rule's work, shared with the endpoint.
	 * @param FlowRuleLookup $rules Resolves the named rule.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly CompositeFanoutRule $compositeFanout,
		FlowRuleLookup $rules,
		IL10N $l10n,
		IURLGenerator $urlGenerator,
		LoggerInterface $logger,
	) {
		parent::__construct(rules: $rules, l10n: $l10n, urlGenerator: $urlGenerator, logger: $logger);

	}//end __construct()

	/**
	 * The step type.
	 *
	 * @return string The type identifier.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getId(): string {
		return self::NODE_ID;
	}//end getId()

	/**
	 * The palette name.
	 *
	 * @return string The display name.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Create parent and children');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Runs a configured composite rule against every record: '
			. 'a parent object and its children are created together, and every write is undone when one child fails.'
		);
	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getIcon(): string {
		return 'source-branch';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configKeys(): array {
		return ['rule', 'onError'];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'rule',
				'label' => $this->l10n->t('Composite rule'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured rule naming the parent and child schemas.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/rule',
			],
		];

	}//end configForm()

	/**
	 * The rule type this step runs.
	 *
	 * @return string The rule type.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function ruleType(): string {
		return 'composite_fanout';
	}//end ruleType()

	/**
	 * Where the rule keeps its configuration.
	 *
	 * @return string The configuration key.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function configurationKey(): string {
		return 'compositeFanout';
	}//end configurationKey()

	/**
	 * Run the rule for one record: the record is the body the rule works on.
	 *
	 * @param array $json The record.
	 * @param array $ruleConfig The rule's configuration (read by the rule class itself).
	 * @param array $config The step's configuration.
	 *
	 * @return array The record after the rule.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function runOne(array $json, array $ruleConfig, array $config): array {
		unset($ruleConfig);
		return (array)($this->compositeFanout->apply(rule: $this->rule, data: ['body' => $json])['body'] ?? []);

	}//end runOne()
}//end class

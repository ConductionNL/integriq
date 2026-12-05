<?php

/**
 * Integriq AvgBsnPolicyNode flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.avg-bsn-policy`: runs one configured `avg_bsn_policy` rule
 * against every item. With `timing` `before` (the default) a raw BSN on the
 * record is hashed before it is stored; with `after` any raw BSN that survived
 * to an outgoing record is removed. The work is
 * {@see \OCA\Integriq\Rule\AvgBsnPolicyRule}, the same class the endpoint
 * uses. The rule has defaults, so it needs no configuration.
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
use OCA\Integriq\Rule\AvgBsnPolicyRule;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Runs one `avg_bsn_policy` rule over a page of items.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class AvgBsnPolicyNode extends RuleItemNode {

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::AVG_BSN_POLICY;

	/**
	 * Constructor.
	 *
	 * @param AvgBsnPolicyRule $avgBsnPolicy The rule's work, shared with the endpoint.
	 * @param FlowRuleLookup $rules Resolves the named rule.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly AvgBsnPolicyRule $avgBsnPolicy,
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
		return $this->l10n->t('Protect citizen service numbers');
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
			'Runs a configured BSN policy rule against every record: '
			. 'before storage a citizen service number is hashed, after it any raw number left is removed.'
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
		return 'shield-account';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configKeys(): array {
		return ['rule', 'timing', 'onError'];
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
				'label' => $this->l10n->t('BSN policy rule'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured rule saying where the number and its kind are on the record.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/rule',
			],
			[
				'key' => 'timing',
				'label' => $this->l10n->t('When'),
				'type' => 'select',
				'help' => $this->l10n->t('Before storage hashes the number; after removes any raw number from an outgoing record.'),
				'options' => [
					['value' => 'before', 'label' => $this->l10n->t('Before storage')],
					['value' => 'after', 'label' => $this->l10n->t('After, on the way out')],
				],
			],
		];

	}//end configForm()

	/**
	 * Refuse a configuration this node cannot honour.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the rule is missing or the timing unknown.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function validateConfig(array $config): void {
		parent::validateConfig(config: $config);
		$timing = $config['timing'] ?? 'before';
		if (in_array($timing, ['before', 'after'], true) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "timing" of a BSN policy step must be "before" or "after".'));
		}

	}//end validateConfig()

	/**
	 * The rule type this step runs.
	 *
	 * @return string The rule type.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function ruleType(): string {
		return 'avg_bsn_policy';
	}//end ruleType()

	/**
	 * Where the rule keeps its configuration.
	 *
	 * @return string The configuration key.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function configurationKey(): string {
		return 'avgBsnPolicy';
	}//end configurationKey()

	/**
	 * Whether a rule without configuration is refused.
	 *
	 * @return boolean Whether configuration is required.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function requiresConfiguration(): bool {
		return false;
	}//end requiresConfiguration()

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
		return (array)($this->avgBsnPolicy->apply(rule: $this->rule, data: ['body' => $json], timing: $this->timing(config: $config))['body'] ?? []);

	}//end runOne()

	/**
	 * The step's timing, before unless it says after.
	 *
	 * @param array $config The step's configuration.
	 *
	 * @return string The timing.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	private function timing(array $config): string {
		if (($config['timing'] ?? 'before') === 'after') {
			return 'after';
		}

		return 'before';
	}//end timing()
}//end class

<?php

/**
 * Integriq contract match form.
 *
 * The configuration form of the contract match flow node: which
 * synchronization scopes the page, the id and hash paths, the mappings and
 * the output key.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCP\IL10N;

/**
 * Describes the fields a contract match step is configured through.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
class ContractMatchForm {

	/**
	 * Constructor.
	 *
	 * @param IL10N $l10n Translations.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * Every field of the form but the on-error policy, in the order the author sees them.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	public function fields(): array {
		return array_merge($this->identityFields(), $this->mappingFields());
	}//end fields()

	/**
	 * The synchronization and id path fields of the configuration form.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function identityFields(): array {
		return [
			$this->synchronizationField(),
			$this->textField(spec: [
				'key' => 'idPosition',
				'label' => $this->l10n->t('Origin id path'),
				'help' => $this->l10n->t('Dot-path to the origin id on each item. Defaults to "id".')
			]),
			$this->textField(spec: [
				'key' => 'hashPosition',
				'label' => $this->l10n->t('Hash path'),
				'help' => $this->l10n->t(
					'Dot-path to the value the change hash is computed over. Leave empty to hash the whole item.'
				)
			]),
		];
	}//end identityFields()

	/**
	 * The select field naming the synchronization that scopes the page.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function synchronizationField(): array {
		return [
			'key' => 'synchronization',
			'label' => $this->l10n->t('Synchronization'),
			'type' => 'select',
			'help' => $this->l10n->t('The synchronization whose contracts scope this page.'),
			'required' => true,
			'optionsFrom' => '/apps/openregister/api/objects/integriq/synchronization',
		];
	}//end synchronizationField()

	/**
	 * A plain text field of the configuration form.
	 *
	 * @param array<string, string> $spec The key, label and help of the field.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function textField(array $spec): array {
		return [
			'key' => $spec['key'],
			'label' => $spec['label'],
			'type' => 'text',
			'help' => $spec['help'],
		];
	}//end textField()

	/**
	 * A select field that lists the mappings of the register.
	 *
	 * @param array<string, string> $spec The key, label and help of the field.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function mappingSelectField(array $spec): array {
		return [
			'key' => $spec['key'],
			'label' => $spec['label'],
			'type' => 'select',
			'help' => $spec['help'],
			'optionsFrom' => '/apps/openregister/api/objects/integriq/mapping',
		];
	}//end mappingSelectField()

	/**
	 * The hash, mapping and output fields of the configuration form.
	 *
	 * @return array<int, array<string, mixed>> The field descriptions.
	 */
	private function mappingFields(): array {
		return [
			$this->mappingSelectField(spec: [
				'key' => 'hashMapping',
				'label' => $this->l10n->t('Hash mapping'),
				'help' => $this->l10n->t(
					'Optional. A mapping applied before the hash, such as the synchronization\'s hash mapping. Leave empty to hash the value as it is.'
				)
			]),
			$this->mappingSelectField(spec: [
				'key' => 'mapping',
				'label' => $this->l10n->t('Target mapping'),
				'help' => $this->l10n->t(
					'Optional. The mapping that writes the target. When it was edited after a contract was last checked, that object is mapped again.'
				)
			]),
			$this->matchByOriginIdOnlyField(),
			$this->textField(spec: [
				'key' => 'output',
				'label' => $this->l10n->t('Output key'),
				'help' => $this->l10n->t('Item key the decision block is written under. Defaults to "contract".')
			]),
		];
	}//end mappingFields()

	/**
	 * The boolean field that widens contract matching to every synchronization.
	 *
	 * @return array<string, mixed> The field description.
	 */
	private function matchByOriginIdOnlyField(): array {
		return [
			'key' => 'matchByOriginIdOnly',
			'label' => $this->l10n->t('Match on origin id only'),
			'type' => 'boolean',
			'help' => $this->l10n->t(
				'Find a contract by its origin id across every synchronization, not only this one. '
				. 'The legacy option findContractByOriginIdOnly. Leave off unless several synchronizations share one target.'
			),
		];
	}//end matchByOriginIdOnlyField()
}//end class

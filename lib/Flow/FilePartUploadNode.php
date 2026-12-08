<?php

/**
 * Integriq File Part Upload flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.filepart-upload`: runs one configured `filepart_upload` rule
 * against every item. The item is one part (`order`, `id`, `data`); its data is
 * written into the upload and the outcome is stored on the part object (at
 * `objectIdPath`, default `id`). The work is
 * {@see \OCA\Integriq\Service\FilePartRules}, the same class the endpoint uses.
 * A part that could not be written fails the item; the endpoint returns it with
 * `successful: false`, a flow step does not complete it silently.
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

use Exception;
use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\FilePartRules;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Runs one `filepart_upload` rule over a page of items.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class FilePartUploadNode extends RuleItemNode {

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::FILEPART_UPLOAD;

	/**
	 * Constructor.
	 *
	 * @param FilePartRules $fileParts The file-part work shared with the endpoint.
	 * @param FlowRuleLookup $rules Resolves the named rule.
	 * @param IL10N $l10n Translations.
	 * @param IURLGenerator $urlGenerator For the palette icon.
	 * @param LoggerInterface $logger Diagnostics.
	 */
	public function __construct(
		private readonly FilePartRules $fileParts,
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
		return $this->l10n->t('Upload file part');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getDescription(): string {
		return $this->l10n->t('Runs a configured file-part upload rule against every record: the part\'s data is written into its file.');
	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getIcon(): string {
		return 'file-upload';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configKeys(): array {
		return ['rule', 'objectIdPath', 'onError'];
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
				'label' => $this->l10n->t('File-part upload rule'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured rule, with the mappings a part goes through.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/rule',
			],
			[
				'key' => 'objectIdPath',
				'label' => $this->l10n->t('Part id path'),
				'type' => 'text',
				'help' => $this->l10n->t('Dot-path to the part object\'s id on each record. Defaults to "id".'),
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
		return 'filepart_upload';
	}//end ruleType()

	/**
	 * Write one part.
	 *
	 * @param array $json The record.
	 * @param array $ruleConfig The rule's `filepart_upload` configuration.
	 * @param array $config The step's configuration.
	 *
	 * @return array The record without its data, the part outcome under `body`.
	 *
	 * @throws Exception When the record names no part or the part could not be written.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function runOne(array $json, array $ruleConfig, array $config): array {
		$partId = $this->objectId(json: $json, config: $config);
		$result = $this->fileParts->uploadPart(config: $ruleConfig, data: $json, objectId: $partId);

		// An outgoing mapping may rename the outcome; only a stated failure is judged here.
		$body = (array)($result['body'] ?? []);
		if (array_key_exists('successful', $body) === true && $body['successful'] !== true) {
			throw new Exception($this->l10n->t('File part "%1$s" could not be written.', [$partId]));
		}

		return $result;

	}//end runOne()
}//end class

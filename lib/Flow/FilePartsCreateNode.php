<?php

/**
 * Integriq File Parts Create flow node.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `openconnector.fileparts-create`: runs one configured `fileparts_create` rule
 * against every item. The item names an object (at `objectIdPath`) in the
 * step's `register` and `schema`; the rule splits that object's upload into
 * parts, stores one part object per part and returns the record with its parts.
 * The work is {@see \OCA\Integriq\Service\FilePartRules}, the same class the
 * endpoint uses; the parts come back as stored (the endpoint additionally
 * rewrites references to its own URLs, which a flow has none of).
 * A part the part schema refuses fails the item.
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
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Runs one `fileparts_create` rule over a page of items.
 *
 * @spec openspec/specs/rule-pipeline/spec.md
 */
class FilePartsCreateNode extends RuleItemNode {

	/**
	 * The step type. Frozen on `openconnector.*`, like every Integriq node id.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::FILEPARTS_CREATE;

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
		return $this->l10n->t('Create file parts');
	}//end getDisplayName()

	/**
	 * What the step does, in the palette.
	 *
	 * @return string The description.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getDescription(): string {
		return $this->l10n->t('Runs a configured file-parts rule against every record: the object\'s upload is split into parts, and each part is stored.');
	}//end getDescription()

	/**
	 * The palette icon.
	 *
	 * @return string The icon.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function getIcon(): string {
		return 'file-multiple';
	}//end getIcon()

	/**
	 * The config vocabulary of the step.
	 *
	 * @return array<int, string> The accepted top-level config keys.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function configKeys(): array {
		return ['rule', 'register', 'schema', 'objectIdPath', 'onError'];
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
				'label' => $this->l10n->t('File-parts rule'),
				'type' => 'select',
				'help' => $this->l10n->t('The configured rule saying where the size and file name are, and the schema of the parts.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/rule',
			],
			[
				'key' => 'register',
				'label' => $this->l10n->t('Register'),
				'type' => 'text',
				'help' => $this->l10n->t('The register of the object the file belongs to.'),
				'required' => true,
			],
			[
				'key' => 'schema',
				'label' => $this->l10n->t('Schema'),
				'type' => 'text',
				'help' => $this->l10n->t('The schema of the object the file belongs to.'),
				'required' => true,
			],
			[
				'key' => 'objectIdPath',
				'label' => $this->l10n->t('Object id path'),
				'type' => 'text',
				'help' => $this->l10n->t('Dot-path to the object\'s id on each record. Defaults to "id".'),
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
	 * @throws UnexpectedValueException When the rule, register or schema is missing.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	public function validateConfig(array $config): void {
		parent::validateConfig(config: $config);
		if (trim((string)($config['register'] ?? '')) === '' || trim((string)($config['schema'] ?? '')) === '') {
			throw new UnexpectedValueException(
				$this->l10n->t('A file-parts step needs the "register" and "schema" of the object the file belongs to.')
			);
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
		return 'fileparts_create';
	}//end ruleType()

	/**
	 * Create the parts for one record.
	 *
	 * @param array $json The record.
	 * @param array $ruleConfig The rule's `fileparts_create` configuration.
	 * @param array $config The step's configuration.
	 *
	 * @return array The record with its parts.
	 *
	 * @throws Exception When the record names no object or a part is refused.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md
	 */
	protected function runOne(array $json, array $ruleConfig, array $config): array {
		$result = $this->fileParts->createParts(
			config: $ruleConfig,
			data: $json,
			objectId: $this->objectId(json: $json, config: $config),
			registerId: trim((string)$config['register']),
			superSchemaId: trim((string)$config['schema']),
			present: static fn ($mapper, ObjectEntity $part): array => $part->jsonSerialize()
		);

		if ($result instanceof JSONResponse) {
			$data = (array)$result->getData();
			throw new Exception((string)($data['message'] ?? $this->l10n->t('A file part was refused.')));
		}

		return $result;

	}//end runOne()
}//end class

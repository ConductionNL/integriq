<?php

/**
 * Integriq flow node `integriq.source-webhook-ensure`.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Kernel\FlowNodeIds;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\WebhookRegistration;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\Flow\FlowNodeCall;
use OCA\OpenRegister\Service\Flow\ICallFlowNode;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigForm;
use OCA\OpenRegister\Service\Flow\IFlowNodeConfigKeys;
use OCP\IL10N;
use OCP\IURLGenerator;
use Throwable;
use UnexpectedValueException;

/**
 * Brings a source's webhook registration in line with its configuration, once per item.
 *
 * The outcome (`registered`, `kept`, `refreshed`, `removed`, `absent`, `dry-run` or why
 * nothing was done) is written onto the item; a failure is an outcome too, so a daily
 * ensure run over several sources goes on. Nothing secret is written to the item.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) FlowTemplate and FlowNodeSupport are the shared, pure helpers every node uses.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
class SourceWebhookEnsureNode implements ICallFlowNode, IFlowNodeConfigKeys, IFlowNodeConfigForm {
	use FlowNodePaletteDefaults;

	/**
	 * Palette icon: app and image path.
	 */
	private const PALETTE_ICON = ['integriq', 'flow-source-probe.svg'];

	/**
	 * The step type this node answers to.
	 *
	 * @var string
	 */
	public const NODE_ID = FlowNodeIds::SOURCE_WEBHOOK_ENSURE;

	/**
	 * The item key an unset `output` writes the outcome under.
	 *
	 * @var string
	 */
	private const DEFAULT_OUTPUT_KEY = 'webhook';

	/**
	 * Constructor.
	 *
	 * @param WebhookRegistration      $registration The registration lifecycle.
	 * @param ConnectionStoreInterface $store        Resolves the source.
	 * @param IL10N                    $l10n         Translations.
	 * @param IURLGenerator            $urlGenerator For the palette icon.
	 */
	public function __construct(
		private readonly WebhookRegistration $registration,
		private readonly ConnectionStoreInterface $store,
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {
	}//end __construct()

	/**
	 * Palette name.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function getDisplayName(): string {
		return $this->l10n->t('Register a source webhook');
	}//end getDisplayName()

	/**
	 * Palette description.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function getDescription(): string {
		return $this->l10n->t(
			'Register, keep, refresh or remove the webhook a source declares at its provider. '
			. 'It is removed when the source or its flow is switched off.'
		);
	}//end getDescription()

	/**
	 * The config vocabulary.
	 *
	 * @return array<int, string>
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function configKeys(): array {
		return ['source', 'active', 'variables', 'output'];
	}//end configKeys()

	/**
	 * The fields this node is edited through.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function configForm(): array {
		return [
			[
				'key' => 'source',
				'label' => $this->l10n->t('Source'),
				'type' => 'select',
				'help' => $this->l10n->t('The source whose webhook is registered. A template such as {{ json.source }} picks the source per item.'),
				'required' => true,
				'optionsFrom' => '/apps/openregister/api/objects/integriq/source',
			],
			[
				'key' => 'active',
				'label' => $this->l10n->t('Keep the webhook registered'),
				'type' => 'boolean',
				'help' => $this->l10n->t('Switch off to remove the webhook at the provider. On unless switched off.'),
			],
			[
				'key' => 'output',
				'label' => $this->l10n->t('Field to store the outcome in'),
				'type' => 'text',
				'help' => $this->l10n->t('The outcome is added to the item under this field. webhook when empty.'),
			],
		];
	}//end configForm()

	/**
	 * Reject a configuration the author cannot have meant.
	 *
	 * @param array $config The step's authored configuration.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When the configuration is unusable.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function validateConfig(array $config): void {
		FlowNodeSupport::assertReference(config: $config, key: 'source', l10n: $this->l10n);
		if (array_key_exists('active', $config) === true && is_bool($config['active']) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "active" field must be true or false.'));
		}

		if (array_key_exists('variables', $config) === true && is_array($config['variables']) === false) {
			throw new UnexpectedValueException($this->l10n->t('The "variables" field must be an object.'));
		}
	}//end validateConfig()

	/**
	 * Ensure the webhook of each item's source and write the outcome onto the item.
	 *
	 * @param FlowNodeCall $call The items, the step's configuration and the run context.
	 *
	 * @return array The items, each carrying its outcome.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function execute(FlowNodeCall $call): array {
		$this->validateConfig(config: $call->config);
		$outputKey = trim((string) ($call->config['output'] ?? ''));
		if ($outputKey === '') {
			$outputKey = self::DEFAULT_OUTPUT_KEY;
		}

		$options = [
			'active' => (($call->config['active'] ?? true) !== false),
			'dryRun' => FlowNodeSupport::isDryRun(context: $call->context),
		];

		$output = [];
		foreach ($call->items as $item) {
			$json = (array) ($item['json'] ?? []);
			$reference = FlowTemplate::renderReference(template: (string) $call->config['source'], json: $json);
			$variables = self::variablesFor(config: $call->config, json: $json);
			$outcome   = ($this->ensure(reference: $reference, options: ($options + ['variables' => $variables])) + ['source' => $reference]);
			$item['json'] = FlowTemplate::write(json: $json, path: $outputKey, value: $outcome);
			$output[] = $item;
		}

		return $output;
	}//end execute()

	/**
	 * The step's template variables for one item, rendered against the item's record.
	 *
	 * A whole placeholder keeps its type, so `{{ settings.projects }}` hands over the
	 * list itself. A variable that resolves to nothing is left out, so the source's own
	 * value stays.
	 *
	 * @param array $config The step's configuration.
	 * @param array $json   The item's record.
	 *
	 * @return array<string, mixed> The rendered variables.
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#scenario-the-caller-supplies-the-projects
	 */
	private static function variablesFor(array $config, array $json): array {
		$rendered = (array) FlowTemplate::renderValue(value: (array) ($config['variables'] ?? []), json: ($json + ['json' => $json]));

		return array_filter(array: $rendered, callback: static fn (mixed $value): bool => $value !== null);
	}//end variablesFor()

	/**
	 * The outcome for one source; an unknown source or a failure is an outcome, not an exception.
	 *
	 * @param string               $reference The source's uuid or slug.
	 * @param array<string, mixed> $options   The ensure options.
	 *
	 * @return array{outcome: string, error?: string}
	 */
	private function ensure(string $reference, array $options): array {
		$source = $this->source(reference: $reference);
		if ($source === null) {
			return ['outcome' => 'unknown-source'];
		}

		try {
			return $this->registration->ensure(source: $source, options: $this->handedOver(source: $source, options: $options));
		} catch (Throwable $exception) {
			return ['outcome' => 'failed', 'error' => $exception->getMessage()];
		}
	}//end ensure()

	/**
	 * The options, inactive when the source hands its calls to a connected preferred source.
	 *
	 * The preferred source (an app) receives the provider's deliveries itself, so this
	 * source's own hooks are removed rather than kept beside it.
	 *
	 * @param ObjectEntity         $source  The source.
	 * @param array<string, mixed> $options The ensure options.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
	 */
	private function handedOver(ObjectEntity $source, array $options): array {
		$data      = (array) $source->getObject();
		$preferred = SourcePreference::preferred(sourceData: $data);
		if ($preferred === null) {
			return $options;
		}

		$other = $this->source(reference: $preferred);
		if ($other !== null && SourcePreference::connected(sourceData: $data, preferredData: (array) $other->getObject()) === true) {
			$options['active'] = false;
		}

		return $options;
	}//end handedOver()

	/**
	 * The source a reference names, read raw so its configuration is complete.
	 *
	 * @param string $reference The uuid or slug.
	 *
	 * @return ObjectEntity|null
	 */
	private function source(string $reference): ?ObjectEntity {
		try {
			$source = $this->store->findSourceRaw(uuid: $reference);
			if ($source !== null) {
				return $source;
			}
		} catch (Throwable) {
			// Not a uuid: try the slug.
		}

		$bySlug = $this->store->findSourceBySlug(slug: $reference);
		if ($bySlug === null) {
			return null;
		}

		return $this->store->readSourceRaw(source: $bySlug);
	}//end source()
}//end class

<?php

/**
 * Integriq ScriptRuleGuardListener
 *
 * A `script` rule runs in OpenRegister's `flow-code-runner` ExApp. The save of
 * such a rule is refused here, before OpenRegister writes it, when the runner
 * is not there (REQ-GTP-006), when it has no source, or when its limits are
 * above the instance ceilings (REQ-GTP-005). JSON Schema cannot express any of
 * these: they depend on the instance.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\Script\ScriptRule;
use OCA\Integriq\Service\Script\ScriptRunnerInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Refuses a `script` rule the instance cannot run.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
 */
class ScriptRuleGuardListener implements IEventListener {

	/**
	 * Constructor.
	 *
	 * @param ScriptRule      $scriptRule     The runner and the instance ceilings.
	 * @param RegisterMapper  $registerMapper Resolves the saved object's register slug.
	 * @param SchemaMapper    $schemaMapper   Resolves the saved object's schema slug.
	 * @param IL10N           $l10n           Translates the refusal.
	 * @param LoggerInterface $logger         The logger.
	 */
	public function __construct(
		private readonly ScriptRule $scriptRule,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Refuse the save of a `script` rule this instance cannot run.
	 *
	 * @param Event $event The creating or updating event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-without-the-runner-the-script-rule-is-not-offered-req-gtp-006
	 */
	public function handle(Event $event): void {
		if (($event instanceof ObjectCreatingEvent) === false && ($event instanceof ObjectUpdatingEvent) === false) {
			return;
		}

		$entity = $this->savedObject(event: $event);
		$object = (array)$entity->getObject();
		if (($object['type'] ?? null) !== 'script' || $this->isRule(object: $entity) === false) {
			return;
		}

		$refusal = $this->refusal(configuration: (array)($object['configuration'] ?? []));
		if ($refusal === null) {
			return;
		}

		$event->setErrors(
			[
				'code' => $refusal['code'],
				'message' => $refusal['message'],
				'status' => 422,
			]
		);
		$event->stopPropagation();
	}//end handle()

	/**
	 * Why this rule cannot be stored, or null when it can.
	 *
	 * @param array<string, mixed> $configuration The rule's configuration.
	 *
	 * @return array{code: string, message: string}|null The refusal.
	 *
	 * @spec openspec/specs/rule-pipeline/spec.md#requirement-a-script-that-exceeds-a-limit-fails-the-request-req-gtp-005
	 */
	public function refusal(array $configuration): ?array {
		if ($this->scriptRule->isAvailable() === false) {
			return [
				'code' => 'script_runner_absent',
				'message' => $this->l10n->t(
					'A script rule needs the %s app, and it is not installed, not enabled or not answering.',
					[ScriptRunnerInterface::APP_ID]
				),
			];
		}

		if (trim((string)($configuration['source'] ?? '')) === '') {
			return [
				'code' => 'script_source_missing',
				'message' => $this->l10n->t('A script rule needs a script.'),
			];
		}

		return $this->limitRefusal(configuration: $configuration);
	}//end refusal()

	/**
	 * Why the rule's time and memory limits cannot be stored, or null when they can.
	 *
	 * @param array<string, mixed> $configuration The rule's configuration.
	 *
	 * @return array{code: string, message: string}|null The refusal.
	 */
	private function limitRefusal(array $configuration): ?array {
		$ceilings = $this->scriptRule->ceilings();
		$limits = [
			'timeoutMs' => (int)($configuration['timeoutMs'] ?? ScriptRule::DEFAULT_TIMEOUT_MS),
			'memoryMb' => (int)($configuration['memoryMb'] ?? ScriptRule::DEFAULT_MEMORY_MB),
		];

		return ($this->ceilingRefusal(limit: $limits, max: $ceilings) ?? $this->floorRefusal(limits: $limits, ceilings: $ceilings));
	}//end limitRefusal()

	/**
	 * Why a time or memory limit above this instance's ceiling cannot be stored, or null when both fit.
	 *
	 * @param array{timeoutMs: int, memoryMb: int} $limit The rule's limits.
	 * @param array{timeoutMs: int, memoryMb: int} $max   This instance's ceilings.
	 *
	 * @return array{code: string, message: string}|null The refusal.
	 */
	private function ceilingRefusal(array $limit, array $max): ?array {
		if ($limit['timeoutMs'] > $max['timeoutMs']) {
			return [
				'code' => 'script_limit_above_ceiling',
				'message' => $this->l10n->t('The time limit of %1$s ms is above this instance\'s ceiling of %2$s ms.', [$limit['timeoutMs'], $max['timeoutMs']]),
			];
		}

		if ($limit['memoryMb'] > $max['memoryMb']) {
			return [
				'code' => 'script_limit_above_ceiling',
				'message' => $this->l10n->t('The memory limit of %1$s MB is above this instance\'s ceiling of %2$s MB.', [$limit['memoryMb'], $max['memoryMb']]),
			];
		}

		return null;
	}//end ceilingRefusal()

	/**
	 * Why a time or memory limit below the script runtime's floor cannot be stored, or null when both are high enough.
	 *
	 * @param array{timeoutMs: int, memoryMb: int} $limits   The rule's limits.
	 * @param array{timeoutMs: int, memoryMb: int} $ceilings This instance's ceilings.
	 *
	 * @return array{code: string, message: string}|null The refusal.
	 */
	private function floorRefusal(array $limits, array $ceilings): ?array {
		if ($this->scriptRule->refusalWithin(limits: $limits, ceilings: $ceilings) === null) {
			return null;
		}

		return [
			'code' => 'script_limit_too_low',
			'message' => $this->l10n->t('A script needs a time limit of at least 1 ms and a memory limit of at least 8 MB.'),
		];
	}//end floorRefusal()

	/**
	 * The object being saved.
	 *
	 * @param ObjectCreatingEvent|ObjectUpdatingEvent $event The event.
	 *
	 * @return ObjectEntity The object.
	 */
	private function savedObject(ObjectCreatingEvent|ObjectUpdatingEvent $event): ObjectEntity {
		if ($event instanceof ObjectCreatingEvent) {
			return $event->getObject();
		}

		return $event->getNewObject();
	}//end savedObject()

	/**
	 * Whether the object is an integriq `rule`.
	 *
	 * @param ObjectEntity $object The saved object.
	 *
	 * @return bool True for a rule.
	 */
	private function isRule(ObjectEntity $object): bool {
		try {
			$registerSlug = $this->registerMapper->find($object->getRegister())->getSlug();
			$schemaSlug = $this->schemaMapper->find($object->getSchema())->getSlug();
		} catch (Throwable $failure) {
			$this->logger->debug('[integriq] script rule check: could not resolve register/schema: '.$failure->getMessage());
			return false;
		}

		return $registerSlug === 'integriq' && $schemaSlug === 'rule';
	}//end isRule()
}//end class

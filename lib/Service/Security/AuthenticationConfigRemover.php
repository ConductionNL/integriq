<?php

/**
 * Operator-gated removal of the vestigial `source.authenticationConfig` (ocon#232).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THIS CLASS DELETES CREDENTIAL DATA. THE GATING IS THE POINT.
 * ─────────────────────────────────────────────────────────────────────────────
 * `authenticationConfig` is vestigial — no PHP code authenticates from it (the
 * full evidence, including the commit that orphaned it, is on
 * {@see AuthenticationConfigAuditor}). The correct treatment is removal, not a
 * credentialRef migration: a ref minted for it would never be resolved by
 * anything. But "no consumer" does not make deletion casual — the value is real
 * plaintext credential material, and a delete is irreversible.
 *
 * So removal is gated FOUR independent ways:
 *
 *  1. NOT A REPAIR STEP. This class is reachable only from
 *     {@see \OCA\Integriq\Command\AuthenticationConfig}, an occ command. It is
 *     NOT registered in `appinfo/info.xml`'s `<repair-steps>`, so
 *     `occ maintenance:repair` and an app upgrade CANNOT reach it. Contrast
 *     {@see \OCA\Integriq\Repair\RemoveMigratedSourceSecretFields}, which IS a
 *     repair step — and which this change deliberately does NOT extend (see the
 *     command's class docblock for the justification).
 *  2. AN EXPLICIT FLAG. The command writes nothing unless a human passes
 *     `--remove-authentication-config`; its default action is the read-only audit.
 *  3. THIS METHOD'S OWN OPT-IN. {@see removeAll()} throws unless `$optIn === true`,
 *     so the gate survives even if a future caller forgets it. Defence in depth:
 *     the command's flag check and this check are independent.
 *  4. A TWIG-REFERENCE REFUSAL. A source whose `configuration` references
 *     `source.authenticationConfig` from a Twig template is REFUSED — see below.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHY A REFERENCED SOURCE IS REFUSED
 * ─────────────────────────────────────────────────────────────────────────────
 * No PHP reads the field, but {@see \OCA\Integriq\Service\CallService::renderValue()}
 * renders `configuration` values as Twig with the RAW source as context
 * (`_render: false` since ocon#215). So
 * `{{ source.authenticationConfig.client_secret }}` in an operator's header DOES
 * resolve to a live secret. Clearing the value under such a source would break its
 * outbound authentication. Those sources are reported `blocked` and left EXACTLY as
 * they are, for a human to re-point at `configuration.authentication` first.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Security;

use LogicException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Clears `authenticationConfig` from source objects — only under an explicit opt-in.
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-removal
 */
class AuthenticationConfigRemover implements AuthenticationConfigRemoverInterface {

	/**
	 * Outcome: the value was cleared and the save persisted.
	 *
	 * @var string
	 */
	public const OUTCOME_REMOVED = 'removed';

	/**
	 * Outcome: the source was already clear — nothing to do (idempotency).
	 *
	 * @var string
	 */
	public const OUTCOME_SKIPPED = 'skipped';

	/**
	 * Outcome: a live Twig template references the field — REFUSED, value left intact.
	 *
	 * @var string
	 */
	public const OUTCOME_BLOCKED = 'blocked';

	/**
	 * Outcome: the read or the save threw — value left intact, batch continues.
	 *
	 * @var string
	 */
	public const OUTCOME_FAILED = 'failed';

	/**
	 * Constructor.
	 *
	 * @param AuthenticationConfigAuditor $auditor The read-only audit (states + Twig refs).
	 * @param OrObjectService $objectService The OpenRegister object service.
	 * @param LoggerInterface $logger Secret-free logging only.
	 */
	public function __construct(
		private readonly AuthenticationConfigAuditor $auditor,
		private readonly OrObjectService $objectService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Clear `authenticationConfig` across the fleet — ONLY when explicitly opted in.
	 *
	 * Per-source isolation: every source is read, decided and saved independently
	 * inside its own try/catch, so one failure can neither abort the batch nor leave
	 * another source half-written.
	 *
	 * @param integer $limit Maximum number of sources to inspect.
	 * @param boolean $optIn MUST be true. The caller has to say so explicitly.
	 *
	 * @return array<string, mixed> The per-source outcome report (no values, ever).
	 *
	 * @throws LogicException When $optIn is not true — the deletion gate.
	 *
	 * PHPMD's BooleanArgumentFlag rule normally has a point: a boolean argument usually
	 * means one method is doing two jobs and should be split. Not here. `$optIn` does not
	 * select a BEHAVIOUR — there is only one behaviour, and the flag is the CONSENT to
	 * perform it. Splitting it into `removeAll()` / `removeAllWithoutOptIn()` would create
	 * exactly the ungated entry point this design exists to prevent, and defaulting it to
	 * false is what makes "forgot to opt in" fail loudly instead of deleting credentials.
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-removal
	 */
	public function removeAll(int $limit = 1000, bool $optIn = false): array {
		if ($optIn !== true) {
			// GATE (defence in depth). This is deliberately a throw, not a silent
			// no-op: a caller that reached here without opting in is a BUG, and a
			// bug that deletes credentials must be loud.
			throw new LogicException(
				'AuthenticationConfigRemover::removeAll() refuses to run without an explicit opt-in. '
				. 'This method DELETES credential data and is reachable only from '
				. '`occ integriq:authentication-config --remove-authentication-config`.'
			);
		}

		$audit = $this->auditor->auditAll(limit: $limit);

		$sources = [];
		foreach ((array)($audit['sources'] ?? []) as $record) {
			$sources[] = $this->removeOne(record: $record);
		}

		return $this->summary(audit: $audit, sources: $sources);
	}//end removeAll()

	/**
	 * The batch report: totals per outcome plus every per-source outcome.
	 *
	 * @param array<string, mixed>             $audit   The audit the batch ran over.
	 * @param list<array<string, mixed>>       $sources The per-source outcomes, in audit order.
	 *
	 * @return array<string, mixed> The report (no values, ever).
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-removal
	 */
	private function summary(array $audit, array $sources): array {
		$counts = self::outcomeCounts(sources: $sources);

		return [
			'field' => AuthenticationConfigAuditor::FIELD,
			'totalSources' => (int)($audit['totalSources'] ?? 0),
			'removed' => $counts[self::OUTCOME_REMOVED],
			'skipped' => $counts[self::OUTCOME_SKIPPED],
			'blocked' => $counts[self::OUTCOME_BLOCKED],
			'failed' => $counts[self::OUTCOME_FAILED],
			'sources' => $sources,
		];
	}//end summary()

	/**
	 * How many sources ended in each outcome.
	 *
	 * @param list<array<string, mixed>> $sources The per-source outcomes.
	 *
	 * @return array<string, int> The count per outcome.
	 */
	private static function outcomeCounts(array $sources): array {
		$counts = array_fill_keys(
			[self::OUTCOME_REMOVED, self::OUTCOME_SKIPPED, self::OUTCOME_BLOCKED, self::OUTCOME_FAILED],
			0
		);
		foreach ($sources as $outcome) {
			$counts[$outcome['outcome']]++;
		}

		return $counts;
	}//end outcomeCounts()

	/**
	 * Decide and apply the removal for ONE audited source.
	 *
	 * @param array<string, mixed> $record One {@see AuthenticationConfigAuditor::auditSource()} record.
	 *
	 * @return array<string, mixed> The per-source outcome.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-removal
	 */
	private function removeOne(array $record): array {
		$uuid = (string)($record['uuid'] ?? '');
		$name = (string)($record['name'] ?? '');

		$refusal = $this->refusal(record: $record);
		if ($refusal !== null) {
			return $this->outcome(uuid: $uuid, name: $name, outcome: $refusal['outcome'], reason: $refusal['reason']);
		}

		$failure = $this->clearField(uuid: $uuid);
		if ($failure !== null) {
			return $this->outcome(uuid: $uuid, name: $name, outcome: self::OUTCOME_FAILED, reason: $failure);
		}

		// Secret-free by construction: key names were already reported by the audit.
		$keysCleared = count((array)($record['keys'] ?? []));
		$this->logger->info(
			'[integriq] authenticationConfig removed from source (vestigial field, ocon#232)',
			['uuid' => $uuid, 'keysCleared' => $keysCleared]
		);

		return $this->outcome(
			uuid: $uuid,
			name: $name,
			outcome: self::OUTCOME_REMOVED,
			reason: sprintf('cleared %d key(s)', $keysCleared)
		);
	}//end removeOne()

	/**
	 * Why an audited source must not be written, decided from the audit alone.
	 *
	 * @param array<string, mixed> $record One {@see AuthenticationConfigAuditor::auditSource()} record.
	 *
	 * @return array{outcome: string, reason: string}|null The refusal, or null when the source may be cleared.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-removal
	 */
	private function refusal(array $record): ?array {
		// A live Twig template still reads the field — refuse. Never delete a value
		// something can still resolve.
		if (($record['referenced'] ?? false) === true) {
			return [
				'outcome' => self::OUTCOME_BLOCKED,
				'reason' => 'a Twig template in `configuration` references source.authenticationConfig',
			];
		}

		return self::stateRefusal(state: ($record['state'] ?? ''));
	}//end refusal()

	/**
	 * Why a source in this audited state must not be written.
	 *
	 * @param mixed $state The audited state of the field.
	 *
	 * @return array{outcome: string, reason: string}|null The refusal, or null when the state allows a write.
	 */
	private static function stateRefusal(mixed $state): ?array {
		// Unknown state (raw read failed) — fail closed, never blind-write.
		if ($state === AuthenticationConfigAuditor::STATE_UNREADABLE) {
			return ['outcome' => self::OUTCOME_FAILED, 'reason' => 'raw read failed'];
		}

		// Idempotency: already clear ⇒ no write at all, so a second run is a true no-op.
		if ($state === AuthenticationConfigAuditor::STATE_CLEAR) {
			return ['outcome' => self::OUTCOME_SKIPPED, 'reason' => 'already clear'];
		}

		return null;
	}//end stateRefusal()

	/**
	 * Re-read one source raw and save it with `authenticationConfig` set to null.
	 *
	 * @param string $uuid The source uuid.
	 *
	 * @return string|null Null when the field was cleared, otherwise the failure reason.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-authentication-config-removal
	 */
	private function clearField(string $uuid): ?string {
		try {
			$data = $this->readRawEntity(uuid: $uuid)?->getObject();
			if (is_array($data) === false) {
				return 'raw read failed';
			}

			$this->saveCleared(uuid: $uuid, data: $data);
		} catch (Throwable $e) {
			return $this->leftUntouched(uuid: $uuid, error: $e);
		}

		return null;
	}//end clearField()

	/**
	 * Log a source whose save failed and give the failure reason.
	 *
	 * Isolation: the value is still persisted intact, the batch carries on.
	 * Secret-free: uuid + exception CLASS only, never the message (an upstream
	 * driver may interpolate the offending row into it).
	 *
	 * @param string    $uuid  The source uuid.
	 * @param Throwable $error The save failure.
	 *
	 * @return string The failure reason.
	 */
	private function leftUntouched(string $uuid, Throwable $error): string {
		$this->logger->warning(
			'[integriq] authenticationConfig removal: source left untouched',
			['uuid' => $uuid, 'errorClass' => get_class($error)]
		);
		return 'save failed';
	}//end leftUntouched()

	/**
	 * Save a source's raw body with the field set to null.
	 *
	 * @param string               $uuid The source uuid.
	 * @param array<string, mixed> $data The source's raw body.
	 *
	 * @return void
	 */
	private function saveCleared(string $uuid, array $data): void {
		// NULL, not unset: OpenRegister's saveObject is PUT-semantic and merges,
		// so an omitted key could silently retain the old plaintext. An explicit
		// null is the only shape that deterministically clears the field.
		$data[AuthenticationConfigAuditor::FIELD] = null;

		$this->objectService->saveObject(
			object: $data,
			options: $this->sourceSaveOptions(uuid: $uuid),
			_rbac: false,
			// Unscoped: a repair step removing legacy authentication config, run as the system.
			_multitenancy: false
		);
	}//end saveCleared()

	/**
	 * Read a source's raw ENTITY — secrets intact.
	 *
	 * `_render: false` is LOAD-BEARING; see {@see InlineSecretMigrationPlanner::readRawSource()}.
	 * Reading rendered here would hand `saveObject()` a credential-free body and
	 * PUT-merge the OTHER four writeOnly secrets away — a data-loss bug far worse
	 * than the one this command fixes.
	 *
	 * @param string $uuid The source uuid.
	 *
	 * @return ObjectEntity|null The raw entity, or null when unreadable.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-raw-secret-read
	 */
	private function readRawEntity(string $uuid): ?ObjectEntity {
		return $this->objectService->find(
			id: $uuid,
			options: $this->rawOptions(),
			_rbac: false,
			_multitenancy: false
		);
	}//end readRawEntity()

	/**
	 * The find options that leave the entity unrendered.
	 *
	 * @return ObjectFindOptions The options
	 */
	private function rawOptions(): ObjectFindOptions {
		return new ObjectFindOptions(
			register: InlineSecretMigrationPlanner::REGISTER,
			schema: InlineSecretMigrationPlanner::SCHEMA,
			render: false
		);
	}//end rawOptions()

	/**
	 * Build a per-source outcome record.
	 *
	 * @param string $uuid The source uuid.
	 * @param string $name The source name.
	 * @param string $outcome One of the OUTCOME_* constants.
	 * @param string $reason A secret-free explanation.
	 *
	 * @return array<string, string> The outcome record.
	 *
	 * @spec exclude Record-shape helper; no domain behavior.
	 */
	private function outcome(string $uuid, string $name, string $outcome, string $reason): array {
		return [
			'uuid' => $uuid,
			'name' => $name,
			'outcome' => $outcome,
			'reason' => $reason,
		];
	}//end outcome()

	/**
	 * Where a cleared source is saved: its register, schema and uuid.
	 *
	 * @param string $uuid The source's uuid.
	 *
	 * @return ObjectSaveOptions
	 */
	private function sourceSaveOptions(string $uuid): ObjectSaveOptions {
		return new ObjectSaveOptions(
			target: new ObjectFindTarget(register: InlineSecretMigrationPlanner::REGISTER, schema: InlineSecretMigrationPlanner::SCHEMA),
			uuid: $uuid
		);

	}//end sourceSaveOptions()
}//end class

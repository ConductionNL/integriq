<?php

/**
 * Integriq Inline Secret Migration Executor.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Phase C (executor half) of ocon#151 / ADR-064 §6. Where
 * {@see InlineSecretMigrationPlanner} only REPORTS what would migrate, this
 * class actually REWRITES LIVE CREDENTIALS: for every `source` object that
 * still holds an INLINE secret (`apikey`, `secret`, `password`, `jwt`) it mints
 * an OpenRegister broker credential, VERIFIES the secret round-trips, and only
 * then writes the `{credentialRef}` placeholder and nulls the inline value.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHY THIS EXISTS NOW (the Phase C blocker is resolved)
 * ─────────────────────────────────────────────────────────────────────────────
 * Phase C originally shipped WITHOUT an executor: ADR-064 Rule 4 requires a
 * source's credential to be `organisation`-scoped, and at the time an
 * organisation-scoped credential could not be resolved without a live user
 * session — so the mandatory verify step could never pass sessionlessly.
 * openregister#450 added the sessionless `actingOrganisationId` assertion to
 * {@see CredentialBrokerService::resolveInjectable()}, and or#440 added the
 * sessionless {@see CredentialBrokerService::mint()}. The organisation guard now
 * admits a trusted in-process caller iff the asserted `actingOrganisationId`
 * equals the credential's organisation. That is exactly this migration's
 * context (OR's own mint() docblock names "an openconnector migration repair
 * step folding an inline plaintext source secret into the broker"), so the
 * executor is now implementable — and safe.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * SAFETY CONTRACT (ADR-064 §6 — every line is load-bearing)
 * ─────────────────────────────────────────────────────────────────────────────
 *  - VERIFY BEFORE NULL. A field's inline value is nulled ONLY after the minted
 *    credential resolves back to a byte-for-byte identical secret. A mint
 *    failure, a verify mismatch, a verify exception, or a save failure all leave
 *    the inline value COMPLETELY INTACT — the source keeps working exactly as
 *    before.
 *  - PER-SOURCE AND PER-FIELD ISOLATION. One field's failure never aborts the
 *    batch and never half-writes another field or source. Each field is minted,
 *    verified and saved on its own working copy, committed only on success.
 *  - ORGANISATION-SCOPED, NEVER PERSONAL. A source with no organisation is
 *    BLOCKED (never minted at `personal` scope — that would couple infrastructure
 *    to one employee and mask the missing organisation), keeping the Phase D gate
 *    closed until a human fixes it.
 *  - IDEMPOTENT. Fields already carrying a `{credentialRef}` placeholder are
 *    skipped; a second run is a no-op. Every classification is re-derived from a
 *    FRESH raw read, so concurrent progress is respected.
 *  - FAIL CLOSED ON AN OLD BROKER. If the installed OpenRegister lacks
 *    {@see CredentialBrokerService::mint()} or the 4-argument
 *    {@see CredentialBrokerService::resolveInjectable()}, the run refuses with an
 *    upgrade hint and rewrites nothing — it NEVER leaves plaintext silently.
 *  - SECRETS NEVER LOGGED. No message, context array, or exception text ever
 *    carries a secret value.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V. <info@conduction.nl>
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Security;

use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use Throwable;

/**
 * Executes (mint → verify → write ref → null) the inline-secret → credentialRef migration.
 *
 * The class-length / complexity suppressions mirror the deliberately exhaustive,
 * single-purpose guard chain: each outcome (migrated / failed-* / blocked-* /
 * skipped-*) is its own small branch, and splitting the fail-closed flow across
 * classes would fragment the one write path without reducing real complexity.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 *
 * ExcessiveClassComplexity is suppressed rather than worked around. The class
 * measured 48 before `migrateEverything()` and 50 after, and phpmd's fleet
 * threshold fires at 50 — so the budget was already spent and any new method
 * would have tripped it. The alternatives were all worse than saying so here:
 * a `phpmd.baseline.xml` entry hides a NEW violation among 386 inherited ones,
 * raising the threshold in `phpmd.xml` diverges this repo from the shared
 * `conduction/hydra-gates` ruleset for one class, and moving the estate-wide
 * driver into a class of its own breaks the symmetry with
 * `InlineSecretMigrationPlanner::planEverything()`, which is what makes the
 * dry-run/real-run pairing readable. Splitting this class is worth doing and is
 * not worth doing inside a review-fix PR.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 *
 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
 */
class InlineSecretMigrationExecutor implements InlineSecretMigrationExecutorInterface {

	/**
	 * The app id the broker authorises against a credential's allowedApps, and
	 * the caller id asserted on the in-process resolveInjectable path.
	 *
	 * @var string
	 */
	public const APP_ID = BrokeredCallServiceInterface::APP_ID;

	/**
	 * FQCN of the OpenRegister credential broker, resolved lazily — the class
	 * only exists on OpenRegister versions that ship the credential broker.
	 *
	 * @var string
	 */
	public const BROKER_CLASS = 'OCA\OpenRegister\Service\Credential\CredentialBrokerService';

	/**
	 * The mint scope for a source credential: infrastructure, never one
	 * employee's property (ADR-064 Rule 4).
	 *
	 * @var string
	 */
	public const SCOPE_ORGANISATION = 'organisation';

	/**
	 * The broker parameter name that makes sessionless organisation resolution
	 * work (openregister#450). Feature-detected by reflection so an older broker
	 * fails closed with an upgrade hint instead of a TypeError.
	 *
	 * @var string
	 */
	private const ORG_RESOLUTION_PARAMETER = 'actingOrganisationId';

	/**
	 * The four count buckets of a run, at zero.
	 *
	 * @var array{migrated: int, failed: int, blocked: int, skipped: int}
	 */
	private const NO_COUNTS = [
		'migrated' => 0,
		'failed' => 0,
		'blocked' => 0,
		'skipped' => 0,
	];

	/**
	 * The record outcome and count bucket of each reason a field is left alone.
	 *
	 * @var array<string, string>
	 */
	private const REFUSAL_BUCKETS = [
		'already-migrated' => 'skipped',
		'needs-manual-review' => 'blocked',
		'nothing-to-do' => 'skipped',
		'no-organisation' => 'blocked',
		'empty-on-reread' => 'skipped',
	];

	/**
	 * Lazily resolved broker instance (per-process memo).
	 *
	 * @var object|null
	 */
	private ?object $broker = null;

	/**
	 * The schema the current run is migrating.
	 *
	 * Run-scoped state rather than a tenth parameter threaded through
	 * migrateSource → migrateField → mintVerifyNull → applyMigration; an extra
	 * argument would be passed unchanged the whole way down. Set once at the top of a run, read only by readRawEntity() and
	 * applyMigration(), and never mutated inside one.
	 *
	 * @var string
	 */
	private string $currentSchema = InlineSecretMigrationPlanner::SCHEMA;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $objectService The OpenRegister object service (raw reads + source saves).
	 * @param InlineSecretMigrationPlannerInterface $planner The read-safe planner reused for classification + the post-run gate.
	 * @param LoggerInterface $logger Secret-free logging only.
	 * @param ContainerInterface $container App container the OpenRegister credential broker is resolved from.
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
		private readonly InlineSecretMigrationPlannerInterface $planner,
		private readonly LoggerInterface $logger,
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * Migrate every source's inline secrets, then re-report the true Phase D gate.
	 *
	 * Fails closed BEFORE touching any source when the installed broker cannot
	 * mint or cannot resolve organisation-scoped credentials sessionlessly.
	 *
	 * @param int $limit Maximum number of sources to inspect.
	 *
	 * @return array{sources: array<int, array<string, mixed>>, totalSources: int, migrated: int, failed: int,
	 *     blocked: int, skipped: int, postRun: array{clean: bool, pending: int, manual: int}}
	 *
	 * @throws RuntimeException When the broker is unavailable or too old to migrate safely (nothing is rewritten).
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	public function migrateAll(int $limit = 1000): array {
		// Delegates to the generic run so the mint → verify → write → null loop
		// exists once. The `source` key names are preserved because
		// RemoveMigratedSourceSecretFields and the OCC command read them.
		$run = $this->migrateSchema(schema: InlineSecretMigrationPlanner::SCHEMA, limit: $limit);

		$report = ['sources' => $run['objects'], 'totalSources' => $run['totalObjects']];
		foreach (['migrated', 'failed', 'blocked', 'skipped', 'postRun'] as $key) {
			$report[$key] = $run[$key];
		}

		return $report;

	}//end migrateAll()

	/**
	 * Perform a REAL run across EVERY migratable schema.
	 *
	 * The counterpart of {@see InlineSecretMigrationPlanner::planEverything()},
	 * and the reason it exists: the dry-run planned every schema in `MIGRATABLE`
	 * while the real run called {@see migrateAll()}, which is hardcoded to
	 * `source`. `sender_identity` was therefore reported as `wouldMigrate: N` by
	 * `--dry-run` and migrated 0 by the real run — a divergence an operator sees
	 * as a migration that silently does nothing (integriq#2104 review
	 * 5264751700, blocker 2).
	 *
	 * `migrateAll()` stays as the `source` entry point, and its `postRun.clean`
	 * is still the SOURCE-only Phase D gate that
	 * {@see \OCA\Integriq\Repair\RemoveMigratedSourceSecretFields} reads —
	 * folding another schema into that number would block source's property
	 * removal on an unrelated schema's state. The per-schema runs are returned
	 * separately for exactly that reason.
	 *
	 * @param integer $limit Maximum objects to inspect per schema.
	 *
	 * @return array{schemas: array<string,mixed>, migrated: int, failed: int,
	 *         blocked: int, skipped: int} The per-schema runs and their totals.
	 *         Deliberately NO `clean` key: `migrateSchema()` already returns one
	 *         inside `postRun`, meaning the post-run RE-PLAN verdict (nothing
	 *         pending AND nothing needing manual review). A second `clean` here
	 *         would mean something narrower — no failures and no blocks, while a
	 *         manual-review field counts as `skipped` — and nothing read it
	 *         (integriq#2104 review 5266971176).
	 *
	 * @spec openspec/changes/archive/2026-11-20-enrol-sender-identity-in-credential-broker/specs/outbound-sender-identity/spec.md#requirement-req-osi-010-a-signing-key-is-held-in-the-broker-not-in-the-register
	 */
	public function migrateEverything(int $limit = 1000): array {
		$schemas  = [];
		$migrated = 0;
		$failed   = 0;
		$blocked  = 0;
		$skipped  = 0;

		foreach (array_keys(InlineSecretMigrationPlanner::MIGRATABLE) as $schema) {
			$run = $this->migrateSchema(schema: $schema, limit: $limit);
			$schemas[$schema] = $run;
			$migrated += (int)$run['migrated'];
			$failed   += (int)$run['failed'];
			$blocked  += (int)$run['blocked'];
			$skipped  += (int)$run['skipped'];
		}

		return [
			'schemas'  => $schemas,
			'migrated' => $migrated,
			'failed'   => $failed,
			'blocked'  => $blocked,
			'skipped'  => $skipped,
		];

	}//end migrateEverything()

	/**
	 * Migrate one schema's estate.
	 *
	 * The generic form of {@see migrateAll()}, which stays as the `source` entry
	 * point because its `postRun.clean` is the SOURCE Phase D gate that
	 * {@see \OCA\Integriq\Repair\RemoveMigratedSourceSecretFields} reads. Folding
	 * another schema into that number would block source's property removal on an
	 * unrelated schema's state.
	 *
	 * Every safety rule of migrateAll() applies unchanged: mint → verify
	 * byte-for-byte → write the reference → null the inline value, per object per
	 * field, with per-object isolation and no batch transaction.
	 *
	 * Re-plan from FRESH raw reads so the gate reflects the true post-run state — a field we
	 * could not migrate keeps it closed.
	 *
	 * @param string $schema The schema slug to migrate.
	 * @param int $limit Maximum objects to inspect.
	 *
	 * @return array{schema: string, objects: array<int, array<string, mixed>>, totalObjects: int,
	 *     migrated: int, failed: int, blocked: int, skipped: int, postRun: array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-20-enrol-sender-identity-in-credential-broker/specs/outbound-sender-identity/spec.md#requirement-req-osi-010-a-signing-key-is-held-in-the-broker-not-in-the-register
	 */
	public function migrateSchema(string $schema, int $limit = 1000): array {
		$broker = $this->assertBrokerCapable();
		$this->currentSchema = $schema;

		$prePlan = $this->planner->planSchema(schema: $schema, limit: $limit);
		$migration = $this->migrateObjects(broker: $broker, planned: (array)$prePlan['objects']);

		$postPlan = $this->planner->planSchema(schema: $schema, limit: $limit);

		return ['schema' => $schema, 'objects' => $migration['objects'], 'totalObjects' => (int)$prePlan['totalObjects']]
			+ $migration['totals']
			+ ['postRun' => $this->postRunGate(postPlan: $postPlan)];

	}//end migrateSchema()

	/**
	 * Migrate every planned object, each on its own.
	 *
	 * @param object $broker The resolved credential broker.
	 * @param array<int, array<string, mixed>> $planned The pre-plan's objects, each with `uuid` and `name`.
	 *
	 * @return array{objects: array<int, array<string, mixed>>, totals: array{migrated: int, failed: int, blocked: int, skipped: int}}
	 */
	private function migrateObjects(object $broker, array $planned): array {
		$objects = [];
		$totals = self::NO_COUNTS;

		foreach ($planned as $entry) {
			$run = new InlineSecretSourceRun(broker: $broker, uuid: (string)($entry['uuid'] ?? ''));
			$run->name = (string)($entry['name'] ?? $run->uuid);
			if ($run->uuid === '') {
				continue;
			}

			// Per-object isolation: one object's failure never aborts the batch.
			$result = $this->migrateSource(run: $run);

			$objects[] = $result['record'];
			$totals = $this->addCounts(totals: $totals, result: $result);
		}

		return ['objects' => $objects, 'totals' => $totals];
	}//end migrateObjects()

	/**
	 * Add one source's counts to the running totals.
	 *
	 * @param array{migrated: int, failed: int, blocked: int, skipped: int} $totals The totals so far.
	 * @param array{migrated: int, failed: int, blocked: int, skipped: int} $result The source's outcome.
	 *
	 * @return array{migrated: int, failed: int, blocked: int, skipped: int}
	 */
	private function addCounts(array $totals, array $result): array {
		foreach (array_keys($totals) as $bucket) {
			$totals[$bucket] += $result[$bucket];
		}

		return $totals;
	}//end addCounts()

	/**
	 * The post-run gate a fresh plan gives.
	 *
	 * @param array<string, mixed> $postPlan The plan read after the run.
	 *
	 * @return array{clean: bool, pending: int, manual: int}
	 */
	private function postRunGate(array $postPlan): array {
		return [
			'clean' => (bool)$postPlan['clean'],
			'pending' => (int)$postPlan['wouldMigrate'],
			'manual' => (int)$postPlan['needsReview'],
		];
	}//end postRunGate()

	/**
	 * Migrate one source. Reads the ENTITY raw (for organisation + owner, which
	 * live as columns and are NOT in getObject()) and re-classifies from the
	 * fresh raw data before touching any field.
	 *
	 * Re-classify from the fresh raw read: this is what makes the executor idempotent (a
	 * concurrently-migrated field now reads as a placeholder).
	 *
	 * @param InlineSecretSourceRun $run The object, with its broker, uuid and name.
	 *
	 * @return array{record: array<string, mixed>, migrated: int, failed: int, blocked: int, skipped: int}
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function migrateSource(InlineSecretSourceRun $run): array {
		$entity = $this->readRawEntity(uuid: $run->uuid);
		if ($entity instanceof ObjectEntity === false) {
			return $this->unreadSource(run: $run);
		}

		$run->organisation = trim((string)($entity->getOrganisation() ?? ''));
		$run->owner = trim((string)($entity->getOwner() ?? ''));
		$run->working = $entity->getObject();

		$freshPlan = $this->planner->planSource(uuid: $run->uuid, name: $run->name, rawData: $run->working, schema: $this->currentSchema);

		return $this->migrateFields(run: $run, fields: (array)$freshPlan['fields']);
	}//end migrateSource()

	/**
	 * The outcome of a source whose raw read failed: left untouched.
	 *
	 * Fail closed for the whole source; the post-run plan keeps the gate
	 * closed while its secret survives. Secret-free by construction.
	 *
	 * @param InlineSecretSourceRun $run The object.
	 *
	 * @return array{record: array<string, mixed>, migrated: int, failed: int, blocked: int, skipped: int}
	 */
	private function unreadSource(InlineSecretSourceRun $run): array {
		$this->logger->warning(
			'[integriq] inline-secret executor: raw source read failed; source left untouched',
			['uuid' => $run->uuid]
		);
		return ['record' => ['uuid' => $run->uuid, 'name' => $run->name, 'organisation' => null, 'fields' => [], 'readFailed' => true]]
			+ self::NO_COUNTS;
	}//end unreadSource()

	/**
	 * Migrate each freshly classified field of one source, in plan order.
	 *
	 * @param InlineSecretSourceRun $run The object.
	 * @param array<int, array<string, mixed>> $fields The fresh plan's field classifications.
	 *
	 * @return array{record: array<string, mixed>, migrated: int, failed: int, blocked: int, skipped: int}
	 */
	private function migrateFields(InlineSecretSourceRun $run, array $fields): array {
		$outcomes = [];
		$counts = self::NO_COUNTS;

		foreach ($fields as $classified) {
			$outcome = $this->migrateField(run: $run, classified: $classified);
			$outcomes[] = $outcome['record'];
			$counts[$outcome['bucket']] += 1;
		}

		$organisationOut = $run->organisation;
		if ($run->organisation === '') {
			$organisationOut = null;
		}

		return ['record' => ['uuid' => $run->uuid, 'name' => $run->name, 'organisation' => $organisationOut, 'fields' => $outcomes]] + $counts;
	}//end migrateFields()

	/**
	 * Classify-and-dispatch a single field: skip, block, or run mint→verify→null.
	 *
	 * `$run->working` is the source's in-progress data; on a successful migration
	 * it is mutated IN PLACE (the ref written, the inline value nulled) — but only
	 * after the save has persisted, so a half-written field never leaks into a
	 * later field's save.
	 *
	 * @param InlineSecretSourceRun $run The object.
	 * @param array<string, mixed> $classified The planner's `field`, `state` and `provider` for this field.
	 *
	 * @return array{record: array<string, mixed>, bucket: string}
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function migrateField(InlineSecretSourceRun $run, array $classified): array {
		$field = (string)$classified['field'];
		$reason = $this->classificationRefusal(classified: $classified) ?? $this->sourceRefusal(run: $run, field: $field);
		if ($reason !== null) {
			$bucket = self::REFUSAL_BUCKETS[$reason];
			return $this->fieldRecord(field: $field, provider: ($classified['provider'] ?? null), outcome: $bucket, reason: $reason, bucket: $bucket);
		}

		return $this->mintField(run: $run, classified: $classified);
	}//end migrateField()

	/**
	 * Why the planner's classification leaves a field alone, or null when it would migrate.
	 *
	 * @param array<string, mixed> $classified The planner's `state` and `provider` for this field.
	 *
	 * @return string|null `already-migrated`, `needs-manual-review` or `nothing-to-do`; null to continue.
	 */
	private function classificationRefusal(array $classified): ?string {
		// `authenticationConfig` (and any other unmappable field) is a multi-value
		// bag no single inject-only provider can hold — a human must split it.
		$state = (string)$classified['state'];
		if (in_array($state, ['already-migrated', 'needs-manual-review'], true) === true) {
			return $state;
		}

		if ($state !== 'would-migrate' || ($classified['provider'] ?? null) === null) {
			// Defensive: the planner already drops `empty`; anything else is a no-op.
			return 'nothing-to-do';
		}

		return null;
	}//end classificationRefusal()

	/**
	 * Why the source itself stops a would-migrate field, or null when it can be minted.
	 *
	 * @param InlineSecretSourceRun $run The object.
	 * @param string $field The inline secret field name.
	 *
	 * @return string|null `no-organisation` or `empty-on-reread`; null to mint.
	 */
	private function sourceRefusal(InlineSecretSourceRun $run, string $field): ?string {
		// ADR-064 Rule 4: NEVER mint infrastructure at personal scope. No
		// organisation ⇒ block, keeping the Phase D gate closed for a human.
		if ($run->organisation === '') {
			return 'no-organisation';
		}

		$secret = ($run->working[$field] ?? null);
		if (is_string($secret) === false || $secret === '') {
			// The fresh read no longer carries a plaintext secret here.
			return 'empty-on-reread';
		}

		return null;
	}//end sourceRefusal()

	/**
	 * Run mint → verify → null for a field every check admitted.
	 *
	 * @param InlineSecretSourceRun $run The object.
	 * @param array<string, mixed> $classified The planner's `field` and `provider` for this field.
	 *
	 * @return array{record: array<string, mixed>, bucket: string}
	 */
	private function mintField(InlineSecretSourceRun $run, array $classified): array {
		$field = (string)$classified['field'];

		return $this->mintVerifyNull(run: $run, field: $field, provider: $classified['provider']);
	}//end mintField()

	/**
	 * The safety-critical core: mint → VERIFY → (only then) write ref + null + save.
	 *
	 * The ordering is the whole contract. The inline value is nulled ONLY inside
	 * the `$verified === $secret` branch, and ONLY after the save persists. Break
	 * that ordering (null before/without verify) and the mutation test fails.
	 *
	 * @param InlineSecretSourceRun $run The source: broker, uuid, name, organisation, owner, and the
	 *                                   live inline secret in `working` (never logged); `working` is
	 *                                   replaced only on a persisted success.
	 * @param string $field The inline secret field name.
	 * @param string $provider The mapped inject-only broker provider.
	 *
	 * @return array{record: array<string, mixed>, bucket: string}
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function mintVerifyNull(InlineSecretSourceRun $run, string $field, string $provider): array {
		// 1) MINT, 2) VERIFY the round-trip; either step failing nulls nothing.
		$minted = $this->mintCredential(run: $run, field: $field, provider: $provider);
		if (is_array($minted) === true) {
			return $minted;
		}

		$verifyFailure = $this->verifyRoundTrip(run: $run, field: $field, provider: $provider, credentialId: $minted);
		if ($verifyFailure !== null) {
			return $verifyFailure;
		}

		// 3) VERIFIED — write the nested ref + null the inline value on a WORKING
		// COPY, then persist. Only a successful save commits the mutation.
		$candidate = $this->applyMigration(data: $run->working, field: $field, credentialId: $minted);
		$saveFailure = $this->saveCandidate(candidate: $candidate, run: $run, field: $field, provider: $provider);
		if ($saveFailure !== null) {
			return $saveFailure;
		}

		// Commit the working copy only now that the save has persisted.
		$run->working = $candidate;

		return $this->fieldRecord(
			field: $field,
			provider: $provider,
			outcome: 'migrated',
			reason: 'migrated',
			bucket: 'migrated',
			credentialId: $minted
		);
	}//end mintVerifyNull()

	/**
	 * Persist the migrated working copy of a source.
	 *
	 * @param array                 $candidate The working copy with the ref written and the inline value nulled.
	 * @param InlineSecretSourceRun $run       The source being migrated.
	 * @param string                $field     The inline secret field name.
	 * @param string                $provider  The mapped inject-only broker provider.
	 *
	 * @return array|null The failed field record, or null when the save persisted.
	 */
	private function saveCandidate(array $candidate, InlineSecretSourceRun $run, string $field, string $provider): ?array {
		try {
			$this->objectService->saveObject(
				object: $candidate,
				options: $this->migratedSourceOptions(uuid: $run->uuid),
				_rbac: false,
				// Unscoped: the inline secret migration runs as the system.
				_multitenancy: false
			);
		} catch (Throwable $e) {
			// Save failed => the inline value is still persisted intact (the source
			// keeps working); the minted credential is left resolvable for a retry.
			return $this->failedField(step: 'save', reason: 'save-failed', run: $run, field: $field, provider: $provider, e: $e);
		}

		return null;
	}//end saveCandidate()

	/**
	 * Mint the organisation-scoped credential for one inline secret.
	 *
	 * OpenRegister main mints through mintCredential(CredentialMint, CredentialMintOptions);
	 * older brokers through the positional mint(). BrokerMintCall picks the shape.
	 *
	 * @param InlineSecretSourceRun $run      The source being migrated.
	 * @param string                $field    The inline secret field name.
	 * @param string                $provider The mapped inject-only broker provider.
	 *
	 * @return string|array The minted credential id, or the failed field record.
	 */
	private function mintCredential(InlineSecretSourceRun $run, string $field, string $provider): string|array {
		try {
			$credentialId = (new BrokerMintCall())->mint(
				broker: $run->broker,
				mint: [
					'label'        => $run->name . ' — ' . $field,
					'provider'     => $provider,
					'owner'        => $run->owner,
					'secret'       => $run->working[$field],
					'organisation' => $run->organisation,
				]
			);
		} catch (Throwable $e) {
			return $this->failedField(step: 'mint', reason: 'mint-failed', run: $run, field: $field, provider: $provider, e: $e);
		}

		if ($credentialId === '') {
			return $this->failedField(step: 'mint-no-uuid', reason: 'mint-no-uuid', run: $run, field: $field, provider: $provider, e: null);
		}

		return $credentialId;
	}//end mintCredential()

	/**
	 * Resolve a minted credential back and require a byte-for-byte match.
	 *
	 * Resolved sessionlessly with the source's organisation asserted as
	 * actingOrganisationId (the whole point of openregister#450).
	 *
	 * @param InlineSecretSourceRun $run          The source being migrated.
	 * @param string                $field        The inline secret field name.
	 * @param string                $provider     The mapped inject-only broker provider.
	 * @param string                $credentialId The minted credential id.
	 *
	 * @return array|null The failed field record, or null when the round-trip matches.
	 */
	private function verifyRoundTrip(InlineSecretSourceRun $run, string $field, string $provider, string $credentialId): ?array {
		try {
			$verified = $run->broker->resolveInjectable($credentialId, self::APP_ID, null, $run->organisation);
		} catch (Throwable $e) {
			return $this->failedField(step: 'verify', reason: 'verify-exception', run: $run, field: $field, provider: $provider, e: $e);
		}

		if (is_string($verified) === false || hash_equals($run->working[$field], $verified) === false) {
			return $this->failedField(step: 'verify-mismatch', reason: 'verify-mismatch', run: $run, field: $field, provider: $provider, e: null);
		}

		return null;
	}//end verifyRoundTrip()

	/**
	 * Log a failed step and build the failed field record.
	 *
	 * @param string                $step     The step name for the log.
	 * @param string                $reason   The reason recorded on the field.
	 * @param InlineSecretSourceRun $run      The source being migrated.
	 * @param string                $field    The inline secret field name.
	 * @param string                $provider The mapped inject-only broker provider.
	 * @param Throwable|null        $e        The failure, when there was one.
	 *
	 * @return array The failed field record.
	 */
	private function failedField(string $step, string $reason, InlineSecretSourceRun $run, string $field, string $provider, ?Throwable $e): array {
		$this->logFailure(step: $step, uuid: $run->uuid, field: $field, provider: $provider, e: $e);

		return $this->fieldRecord(field: $field, provider: $provider, outcome: 'failed', reason: $reason, bucket: 'failed');
	}//end failedField()

	/**
	 * Write the nested `{credentialRef}` placeholder and null the inline value.
	 *
	 * The ref goes to the NESTED `configuration.authentication.<field>` (the
	 * app-side injection position BrokeredCallService hydrates), NOT the top-level
	 * proxy `authentication.credentialRef`. The inline value is set to null
	 * explicitly (never merely unset) so a merge-based save still overwrites the
	 * live secret.
	 *
	 * @param array<string, mixed> $data The source data to copy-and-mutate.
	 * @param string $field The inline secret field name.
	 * @param string $credentialId The minted credential UUID (the credentialRef).
	 *
	 * @return array<string, mixed> A new data array with the ref written and the inline value nulled.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function applyMigration(array $data, string $field, string $credentialId): array {
		// A schema may declare a SEPARATE, readable property to hold the
		// reference instead of writing a placeholder over the secret in place.
		// `sender_identity` does: the key becomes write-only while the reference
		// stays readable, because a signing failure nobody can diagnose is how an
		// operator ends up pasting the private key somewhere else.
		$referenceField = $this->planner->referenceFieldFor(
			schema: $this->currentSchema,
			field: $field
		);
		if ($referenceField !== null) {
			// The bare credential id, not a nested placeholder: the property is
			// declared `type: string` and SenderIdentityService passes it straight
			// to the broker's resolveInjectable().
			$data[$referenceField] = $credentialId;
			$data[$field] = null;

			return $data;
		}

		$configuration = ($data['configuration'] ?? []);
		if (is_array($configuration) === false) {
			$configuration = [];
		}

		$authentication = ($configuration['authentication'] ?? []);
		if (is_array($authentication) === false) {
			$authentication = [];
		}

		// Exactly `{"credentialRef": {"credentialId": "<uuid>"}}` — the sole key,
		// matching BrokeredCallService::isPlaceholder()/validateInnerRef().
		$authentication[$field] = ['credentialRef' => ['credentialId' => $credentialId]];
		$configuration['authentication'] = $authentication;
		$data['configuration'] = $configuration;

		// Null (not unset) the top-level inline secret so a merge-save cannot
		// silently retain the old plaintext.
		$data[$field] = null;

		return $data;
	}//end applyMigration()

	/**
	 * Read a source's raw ENTITY (secrets + organisation/owner columns intact).
	 *
	 * Uses `_render: false` — the ONLY read that survives the writeOnly render
	 * boundary (see {@see InlineSecretMigrationPlanner::readRawSource()}) — and
	 * returns the ENTITY (not just getObject()) because `organisation` and `owner`
	 * are entity columns, absent from the object data.
	 *
	 * @param string $uuid The source UUID.
	 *
	 * @return ObjectEntity|null The raw entity, or null when unreadable.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function readRawEntity(string $uuid): ?ObjectEntity {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: InlineSecretMigrationPlanner::REGISTER,
					schema: $this->currentSchema,
					render: false
				),
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[integriq] inline-secret executor: raw entity read threw',
				['uuid' => $uuid, 'errorClass' => get_class($e)]
			);
			return null;
		}

		if ($entity instanceof ObjectEntity === false) {
			return null;
		}

		return $entity;
	}//end readRawEntity()

	/**
	 * Assert the installed broker can mint AND resolve organisation-scoped
	 * credentials sessionlessly; otherwise refuse the whole run (fail closed).
	 *
	 * @return object The resolved, capable broker.
	 *
	 * @throws RuntimeException When the broker is unavailable or too old (nothing is rewritten).
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function assertBrokerCapable(): object {
		if ($this->isBrokerClassAvailable() === false) {
			throw new RuntimeException(
				message: 'The OpenRegister credential broker is unavailable. Enable the openregister app on a '
					. 'version that ships CredentialBrokerService before migrating inline secrets. '
					. 'Nothing was rewritten.'
			);
		}

		$broker = $this->resolveBroker();

		if ((new BrokerMintCall())->canMint(broker: $broker) === false) {
			throw new RuntimeException(
				message: 'The installed OpenRegister credential broker cannot mint credentials '
					. '(neither CredentialBrokerService::mintCredential() nor mint() is present). Upgrade OpenRegister to a version that ships '
					. 'sessionless minting (openregister#440) before migrating. Nothing was rewritten.'
			);
		}

		if ($this->brokerSupportsOrganisationResolution(broker: $broker) === false) {
			throw new RuntimeException(
				message: 'The installed OpenRegister credential broker cannot resolve organisation-scoped '
					. 'credentials sessionlessly (CredentialBrokerService::resolveInjectable() lacks the '
					. self::ORG_RESOLUTION_PARAMETER . ' parameter). Upgrade OpenRegister to a version that ships '
					. 'openregister#450 before migrating — an organisation-scoped mint could not be verified '
					. 'without it, and this migration never nulls an inline secret it cannot verify. Nothing was '
					. 'rewritten.'
			);
		}

		return $broker;
	}//end assertBrokerCapable()

	/**
	 * Feature-detect the 4-argument resolveInjectable (openregister#450) by reflection.
	 *
	 * @param object $broker The resolved broker instance.
	 *
	 * @return bool Whether resolveInjectable() accepts the actingOrganisationId parameter.
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function brokerSupportsOrganisationResolution(object $broker): bool {
		if (method_exists($broker, 'resolveInjectable') === false) {
			return false;
		}

		try {
			$method = new ReflectionMethod($broker, 'resolveInjectable');
		} catch (ReflectionException) {
			return false;
		}

		$names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters());

		return in_array(self::ORG_RESOLUTION_PARAMETER, $names, true);
	}//end brokerSupportsOrganisationResolution()

	/**
	 * Whether the broker class is loadable (protected seam for tests).
	 *
	 * @return bool Whether the OpenRegister credential broker class exists.
	 */
	protected function isBrokerClassAvailable(): bool {
		return class_exists(self::BROKER_CLASS);
	}//end isBrokerClassAvailable()

	/**
	 * Resolve the broker instance from the server container (protected seam for tests).
	 *
	 * @return object The CredentialBrokerService instance.
	 *
	 * @throws RuntimeException When the container cannot resolve the broker.
	 *
	 * @spec exclude Container-resolution seam — lazy cross-app service lookup, no domain behavior (overridden in tests).
	 */
	protected function resolveBroker(): object {
		if ($this->broker !== null) {
			return $this->broker;
		}

		try {
			$this->broker = $this->container->get(self::BROKER_CLASS);
		} catch (Throwable $e) {
			throw new RuntimeException(
				message: 'The OpenRegister credential broker could not be resolved: ' . $e->getMessage()
					. '. Nothing was rewritten.'
			);
		}

		return $this->broker;
	}//end resolveBroker()

	/**
	 * Log a per-field failure — step name + identity only, NEVER a secret.
	 *
	 * @param string $step The failing step (mint / verify / verify-mismatch / save / ...).
	 * @param string $uuid The source UUID (not a secret).
	 * @param string $field The field name (not a secret).
	 * @param string $provider The provider id (not a secret).
	 * @param \Throwable|null $e The optional cause (only its CLASS is logged, never its message).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function logFailure(string $step, string $uuid, string $field, string $provider, ?Throwable $e): void {
		$context = [
			'uuid' => $uuid,
			'field' => $field,
			'provider' => $provider,
			'step' => $step,
		];
		if ($e !== null) {
			// Only the exception CLASS — its message could interpolate a secret.
			$context['errorClass'] = get_class($e);
		}

		$this->logger->warning('[integriq] inline-secret executor: field left intact after failure', $context);
	}//end logFailure()

	/**
	 * Build one per-field outcome record + its counter bucket.
	 *
	 * @param string $field The field name.
	 * @param string|null $provider The provider id (or null).
	 * @param string $outcome The public outcome (migrated / failed / blocked / skipped).
	 * @param string $reason The machine reason code.
	 * @param string $bucket The counter bucket (migrated / failed / blocked / skipped).
	 * @param string|null $credentialId The minted credential id on success (never a secret).
	 *
	 * @return array{record: array<string, mixed>, bucket: string}
	 *
	 * @spec openspec/specs/source-credential-custody/spec.md#requirement-inline-secret-migration-executor
	 */
	private function fieldRecord(
		string $field,
		?string $provider,
		string $outcome,
		string $reason,
		string $bucket,
		?string $credentialId = null,
	): array {
		return [
			'record' => ['field' => $field, 'provider' => $provider, 'outcome' => $outcome, 'reason' => $reason, 'credentialId' => $credentialId],
			'bucket' => $bucket,
		];
	}//end fieldRecord()

	/**
	 * Where a migrated source is saved: its register, schema and uuid.
	 *
	 * @param string $uuid The source's uuid.
	 *
	 * @return ObjectSaveOptions
	 */
	private function migratedSourceOptions(string $uuid): ObjectSaveOptions {
		$target = new ObjectFindTarget(register: InlineSecretMigrationPlanner::REGISTER, schema: InlineSecretMigrationPlanner::SCHEMA);

		return new ObjectSaveOptions(target: $target, uuid: $uuid);

	}//end migratedSourceOptions()
}//end class

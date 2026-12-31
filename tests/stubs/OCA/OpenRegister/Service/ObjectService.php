<?php

/**
 * Stub for OCA\OpenRegister\Service\ObjectService.
 *
 * OpenRegister is a peer Nextcloud app that is not available in the standalone
 * composer dev-environment. This stub satisfies PHPUnit mock-builder calls for
 * ObjectService so unit tests can run without a full Nextcloud server.
 *
 * Only the methods actually called by integriq's lib/ are declared here.
 * PHPUnit's getMockBuilder() + disableOriginalConstructor() will then be able
 * to stub them via ->method('find')->willReturn(...) etc.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\OpenRegister\Kernel\Contracts\Value\BulkSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;

/**
 * Minimal stub for OCA\OpenRegister\Service\ObjectService.
 */
class ObjectService {
	/**
	 * Find a single object by id/uuid.
	 *
	 * The real OpenRegister ObjectService throws DoesNotExistException when the
	 * object is not found. PHPUnit mocks may stub ->willReturn(null) for tests
	 * that verify the "not found" path; the nullable return type preserves that
	 * compatibility. PHPStan sees the @throws annotation and treats any catch
	 * of DoesNotExistException as live.
	 *
	 * ─────────────────────────────────────────────────────────────────────────
	 * `$_render` PARITY (ocon#215 / ADR-060 test-reality) — READ BEFORE EDITING
	 * ─────────────────────────────────────────────────────────────────────────
	 * `$_render` was ABSENT from this stub until ocon#151 phase C. That absence
	 * was not cosmetic: it made it structurally IMPOSSIBLE for any unit test to
	 * express — or to catch the loss of — the `_render: false` raw-read
	 * contract. That blind spot is exactly how ocon#215 shipped.
	 *
	 * Why it matters: a `source`'s credential fields are `writeOnly: true`, and
	 * OpenRegister's render boundary strips `writeOnly` UNCONDITIONALLY — admins
	 * included, `_rbac: false` included, and the `@self.relations` mirror
	 * included (openregister#389/#429). `_render: false` is the ONLY read that
	 * still carries a secret. Code that needs a raw secret and forgets it gets a
	 * credential-free object and dispatches unauthenticated, silently.
	 *
	 * KNOWN, DELIBERATE REMAINING DRIFT from the real OpenRegister signature
	 * (`origin/development` lib/Service/ObjectService.php::find()), which is:
	 *
	 *     find($id, $_extend, $files, $register, $schema, $_rbac, $_multitenancy, $_render)
	 *
	 * This stub omits `$_extend` and `$files` and therefore orders its
	 * parameters differently. That is TOLERATED, not endorsed: every
	 * integriq caller invokes find() with NAMED arguments, so parameter
	 * ORDER is not load-bearing for them, whereas a dozen existing tests use
	 * POSITIONAL `willReturnCallback(function ($id, $register, $schema) {...})`
	 * closures written against this shape. Restoring true parity would break
	 * those 38 assertions and is a separate, mechanical change — filed rather
	 * than smuggled into a credential-migration PR. `$_render` is appended LAST
	 * so it is reachable by name without disturbing any existing positional
	 * callback.
	 *
	 * ─────────────────────────────────────────────────────────────────────────
	 * WHY THIS DRIFT IS NOT FREE — IT BROKE 20 TESTS ON 2026-08-13
	 * ─────────────────────────────────────────────────────────────────────────
	 * The note above tolerates the missing `$_extend` and `$files` on the
	 * grounds that ORDER is not load-bearing for named callers. True — but it
	 * reads the risk one step short. A named argument does not need the right
	 * POSITION; it needs the parameter to EXIST. So the moment openregister
	 * added `$_audit` and integriq started passing `_audit: false`, PHP
	 * raised `Error: Unknown named parameter $_audit` at the call site and 20
	 * tests across five suites went red at once — every one of them reporting a
	 * type or exception mismatch that named nothing about a stub.
	 *
	 * 🔑 THE FAILURE DOES NOT LOOK LIKE A STUB PROBLEM. It surfaces as
	 * `Failed asserting that exception of type "Error" matches expected
	 * exception "DoesNotExistException"` — a message about the test's subject,
	 * pointing at production line numbers, with the actual cause four frames
	 * down in a file under tests/stubs/. That is why it sat red across at least
	 * three CI runs while being read as "the sync tests are flaky".
	 *
	 * So parameters are APPENDED LAST as they are needed — the same technique
	 * `$_render` used — which keeps every positional `willReturnCallback`
	 * closure working while making the name resolvable. What is added is driven
	 * by what integriq's lib/ actually passes BY NAME, not by mirroring the
	 * whole signature: `_audit` (3 call sites), `_extend` (2), and on
	 * saveObject() `silent` (2) and `_validation` (2).
	 *
	 * ⚠️ This will happen again on the next parameter openregister adds, and
	 * nothing here will warn anyone. A stub of a peer app's API is a copy that
	 * drifts silently, and the only thing that would catch it is a check that
	 * compares this file against the real signature. Filed as ocon#1241.
	 *
	 * @param string|int $id
	 * @param string|null $register
	 * @param string|null $schema
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @param bool $_render Render before returning; false yields the RAW entity (secrets intact).
	 * @param bool $_audit Record an audit-trail row for the read; false for machine-to-machine reads.
	 * @param array|null $_extend Properties to expand on the returned object.
	 * @return ObjectEntity|null
	 *
	 * @throws DoesNotExistException When the object is not found.
	 */
	public function find(
		$id,
		?ObjectFindOptions $options = null,
		bool $_rbac = true,
		bool $_multitenancy = true
	): ?ObjectEntity {
		$register = $options?->register;
		$schema = $options?->schema;
		$_render = $options?->render ?? true;
		$_audit = $options?->audit ?? true;
		$_extend = $options?->extend ?? [];
		return new ObjectEntity();
	}

	/**
	 * Render an entity (signature as OpenRegister #9077).
	 *
	 * @param ObjectEntity $entity The entity to render.
	 * @param \OCA\OpenRegister\Kernel\Contracts\RenderSelection|null $selection The extend, filter, fields and unset lists.
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @return array
	 */
	public function renderEntity(
		ObjectEntity $entity,
		?\OCA\OpenRegister\Kernel\Contracts\RenderSelection $selection = null,
		bool $_rbac = true,
		bool $_multitenancy = true,
	): array {
		return $entity->jsonSerialize();
	}

	/**
	 * Delete objects by uuid (signature as OpenRegister development 4abd834344).
	 *
	 * @param array $uuids Object uuids.
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @return array{deleted_uuids: array<int, string>, skipped_uuids: array<int, string>}
	 */
	public function deleteObjects(array $uuids = [], bool $_rbac = true, bool $_multitenancy = true): array {
		return ['deleted_uuids' => [], 'skipped_uuids' => []];
	}

	/**
	 * Find all objects matching the given config/filters.
	 *
	 * @param array $config
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @return array{results: ObjectEntity[], total: int}
	 */
	public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
		return ['results' => [], 'total' => 0];
	}

	/**
	 * Search objects of a register and schema named by slug, as stored rows.
	 *
	 * @param \OCA\OpenRegister\Contract\RegisterSchemaSlugs $target The register and schema slugs.
	 * @param array $filters Filters on the object data.
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @return ObjectEntity[]|int
	 */
	public function searchObjectsBySlug($target, array $filters = [], bool $_rbac = true, bool $_multitenancy = true): array|int {
		return [];
	}

	/**
	 * Get a mapper for the given register/schema (ADR-008 register/schema
	 * targetType dispatch, e.g. NRPS roster reads).
	 *
	 * Loosely typed (no strict return type) so unit tests can substitute any
	 * double exposing the subset of the real
	 * `OCA\OpenRegister\Service\ObjectServiceMapperAdapter` API a caller
	 * actually uses (typically `findAllPaginated()`), without needing to
	 * replicate that class's full surface here.
	 *
	 * @param int|string|null $register
	 * @param int|string|null $schema
	 * @return mixed
	 */
	public function getMapper($register = null, $schema = null) {
		return null;
	}

	/**
	 * Save (create or update) an object.
	 *
	 * `$_rbac`/`$_multitenancy` appended after `$uuid` — mirrors the real
	 * OpenRegister `ObjectService::saveObject()`'s trust-bypass params
	 * (needed by `LtiIdentityLinkService::createLink()`, which — like this
	 * same service's `findLink()`/`findPlatformData()` reads — writes with
	 * no interactive NC session in play, since the caller is a consuming
	 * app resolving an already-validated external LTI launch).
	 *
	 * IMPORTANT for anyone adding a `willReturnCallback()` closure against
	 * this mocked method: PHPUnit forwards the FULL positionally-resolved
	 * parameter list of THIS signature (explicit values + defaults for
	 * anything not touched at the real call site) to the closure — it does
	 * NOT preserve the real call's named-argument shape. A closure with
	 * fewer or differently-ordered parameters than declared here will
	 * silently receive shifted values. Every closure mocking this method
	 * MUST either declare parameters in this exact order
	 * (`$object, $register, $schema, $uuid, $_rbac, $_multitenancy`) or
	 * capture the tail with `...$rest`.
	 *
	 * @param array|ObjectEntity $object
	 * @param string|null $register
	 * @param string|null $schema
	 * @param string|null $uuid
	 * @param bool $_rbac Apply RBAC checks when true.
	 * @param bool $_multitenancy Apply multitenancy scoping when true.
	 * @return ObjectEntity
	 */
	public function saveObject(
		$object,
		ObjectSaveOptions $options = new ObjectSaveOptions(),
		bool $_rbac = true,
		bool $_multitenancy = true
	): ObjectEntity {
		$register = $options->target->register;
		$schema = $options->target->schema;
		$uuid = $options->uuid;
		$silent = $options->policy->silent ?? false;
		$_validation = $options->policy->validation ?? true;
		return new ObjectEntity();
	}

	/**
	 * Bulk-save objects in one round trip.
	 *
	 * Added because `perf(sync)` moved the sync engine off one `saveObject()`
	 * per record and onto this, and the stub did not have it — so two
	 * EndoflifeDateSyncTest cases died on
	 * `Call to undefined method MockObject_ObjectService::saveObjects()`.
	 *
	 * Returns an empty array rather than a fabricated result set: every caller
	 * that cares stubs the return with `->willReturn(...)`, and inventing rows
	 * here would let a test that forgot to stub it assert against data this file
	 * made up.
	 *
	 * @param array $objects The objects to save.
	 * @param string|null $register The register.
	 * @param string|null $schema The schema.
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @param bool $validation Validate each object against its schema.
	 * @param bool $events Dispatch object events.
	 * @param bool $deduplicateIds Drop duplicate ids within the batch.
	 * @param bool $enrich Enrich the saved objects before returning them.
	 * @param bool $_audit Record audit-trail rows for the batch.
	 *
	 * @return array The saved objects.
	 */
	public function saveObjects(
		array $objects,
		BulkSaveOptions $options = new BulkSaveOptions(),
		bool $_rbac = true,
		bool $_multitenancy = true
	): array {
		$register = $options->defaults->register;
		$schema = $options->defaults->schema;
		$validation = $options->validation ?? false;
		$events = $options->events ?? false;
		$deduplicateIds = true;
		$enrich = true;
		$_audit = $options->audit ?? true;
		return [];
	}

	/**
	 * Delete an object by uuid.
	 *
	 * `$register` / `$schema` are widened to `string|int|null` to mirror the
	 * real signature, which is
	 * `deleteObject(string $uuid, Register|string|int|null $register = null, Schema|string|int|null $schema = null, ...)`.
	 * They are routinely passed as INTEGER row ids (`$register->getId()`), and
	 * the previous `?string` declaration TypeError'd on exactly that call — a
	 * stub disagreeing with the class it stands in for.
	 *
	 * NOTE FOR ANYONE LOOKING FOR `delete()`: there is no such method on the
	 * real OCA\OpenRegister\Service\ObjectService, and no __call() either. This
	 * stub deliberately does not invent one.
	 *
	 * The trailing parameters follow openregister development 98a3469c0f; a
	 * permanent delete (`permanent: true`) removes the object and its files.
	 *
	 * @param string|null $uuid
	 * @param string|int|null $register
	 * @param string|int|null $schema
	 * @param bool $_rbac
	 * @param bool $_multitenancy
	 * @param bool $_retentionSweep
	 * @param mixed $currentUser
	 * @param bool $permanent
	 * @return bool
	 */
	public function deleteObject(
		ObjectDeletion $deletion,
		bool $_rbac = true,
		bool $_multitenancy = true,
		bool $_retentionSweep = false
	): bool {
		$uuid = $deletion->uuid;
		$register = $deletion->target->register;
		$schema = $deletion->target->schema;
		$currentUser = $deletion->currentUser;
		$permanent = $deletion->permanent ?? false;
		return true;
	}

	/**
	 * Set the active register context (fluent interface).
	 *
	 * @param string $register
	 * @return static
	 */
	/**
	 * Count the objects matching a query.
	 *
	 * @param array $config The query, with its `filters`.
	 * @return int
	 */
	public function count(array $config = []): int {
		return 0;
	}

	/**
	 * The audit-trail rows of an object (signature as OpenRegister ObjectService::getLogs()).
	 *
	 * @param string $uuid The object uuid.
	 * @param array $filters Row filters.
	 * @param bool $_rbac Apply RBAC filters when true.
	 * @param bool $_multitenancy Apply multitenancy filters when true.
	 * @return array
	 */
	public function getLogs(string $uuid, array $filters = [], bool $_rbac = true, bool $_multitenancy = true): array {
		return [];
	}

	/**
	 * Turn a validation failure into its JSON answer (as OpenRegister ObjectService::handleValidationException()).
	 *
	 * @param \Exception $exception The validation failure.
	 * @return \OCP\AppFramework\Http\JSONResponse
	 */
	public function handleValidationException(\Exception $exception): \OCP\AppFramework\Http\JSONResponse {
		return new \OCP\AppFramework\Http\JSONResponse(['message' => $exception->getMessage()], 400);
	}

	public function setRegister(string $register): static {
		return $this;
	}

	/**
	 * Set the active schema context (fluent interface).
	 *
	 * @param string $schema
	 * @return static
	 */
	public function setSchema(string $schema): static {
		return $this;
	}

	/**
	 * Lock an object by identifier.
	 *
	 * @param string $identifier Object identifier.
	 * @param string|null $process Lock process identifier.
	 * @param int|null $duration Lock duration in seconds.
	 * @return array<string, mixed>
	 */
	public function lockObject(LockRequest $request): array {
		$identifier = $request->identifier;
		$process = $request->process;
		$duration = $request->duration;
		return ['id' => $identifier, 'process' => $process, 'duration' => $duration];
	}

	/**
	 * Unlock an object by identifier.
	 *
	 * @param string|int $identifier Object identifier.
	 * @return bool
	 */
	public function unlockObject(UnlockRequest $request): bool {
		$identifier = $request->identifier;
		return true;
	}

	/**
	 * The user session runAs() swaps. OpenRegister's real class takes it in
	 * its constructor (`private readonly IUserSession $userSession`); a test
	 * sets it by reflection under the same name, so the same test runs
	 * against this stub and against the real class.
	 *
	 * @var \OCP\IUserSession|null
	 */
	private $userSession = null;

	/**
	 * Run a callable as a named user. Copied from openregister development
	 * dd67a6a044 (`ObjectService::runAs()`), so a caller is tested against the
	 * real scoping: setVolatileActiveUser(), restored in a finally.
	 *
	 * @param \OCP\IUser $user      The user to act as.
	 * @param callable    $operation The operation.
	 *
	 * @return mixed Whatever the callable returns.
	 */
	public function runAs(\OCP\IUser $user, callable $operation) {
		$previousUser = $this->userSession->getUser();
		$this->userSession->setVolatileActiveUser($user);

		try {
			return $operation();
		} finally {
			$this->userSession->setVolatileActiveUser($previousUser);
		}
	}
}

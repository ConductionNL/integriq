<?php

/**
 * The read that answers who owns a record, and the guarded delete.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use InvalidArgumentException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Ownership\DisappearancePolicy;
use OCA\Integriq\Service\Ownership\LocalDeleteGuardInterface;
use OCA\Integriq\Service\Ownership\RecordOwnershipServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Throwable;

/**
 * A consuming app reads ownership here rather than reading a contract, a
 * synchronisation or a source. A delete of a source-owned record is refused
 * here rather than by convention.
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-the-consuming-app-reads-ownership-through-one-contract-req-sor-006
 */
class OwnershipController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string $appName App id.
	 * @param IRequest $request The request.
	 * @param RecordOwnershipServiceInterface $ownership The ownership read.
	 * @param LocalDeleteGuardInterface $deleteGuard The delete guard.
	 * @param OrObjectService $objectService OpenRegister's object-service facade.
	 * @param IUserSession $userSession The current session.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly RecordOwnershipServiceInterface $ownership,
		private readonly LocalDeleteGuardInterface $deleteGuard,
		private readonly OrObjectService $objectService,
		private readonly IUserSession $userSession,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Who owns the record behind this reference.
	 *
	 * An object no synchronisation maintains answers `local` and the call
	 * succeeds. It is not an error to ask about a record nobody follows.
	 *
	 * SCOPED TO THE CALLER, WITHOUT BREAKING THE UNKNOWN-ANSWERS-LOCAL CONTRACT.
	 *
	 * The ownership answer names the synchronisation, the source id and when the
	 * record was last seen — facts about a record, not about the asker — and this
	 * used to answer for any id at all.
	 *
	 * A 404 for an unreadable id would have contradicted the scenario this
	 * method is tagged with: an object nobody follows answers `local` and the
	 * call succeeds. So an id the caller cannot read answers `local` too. That
	 * is the same answer an unknown id gets, which is the point — the two are
	 * indistinguishable, so the endpoint cannot be used to discover that a
	 * record exists or who maintains it.
	 *
	 * @param string $id The object's id.
	 * @param string $register The register the object lives in.
	 * @param string $schema The schema the object lives in.
	 *
	 * @return JSONResponse The ownership answer.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-an-unknown-object-answers-local-rather-than-failing
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(string $id, string $register = 'integriq', string $schema = ''): JSONResponse {
		if ($this->readObject(id: $id, register: $register, schema: $schema) === []) {
			return new JSONResponse($this->ownership->localState()->toArray());
		}

		return new JSONResponse($this->ownership->forObject($id)->toArray());
	}//end show()

	/**
	 * Delete a record, refusing when an external source owns it.
	 *
	 * `#[NoAdminRequired]` with the authorization decision in the method body:
	 * the refusal is about who maintains the record, not about who is asking,
	 * and an anonymous request is refused outright.
	 *
	 * @param string $id The object's id.
	 * @param string $register The register the object lives in.
	 * @param string $schema The schema the object lives in.
	 * @param string|null $reason The typed override reason, when overriding.
	 *
	 * @return JSONResponse The outcome.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function destroy(string $id, string $register = 'integriq', string $schema = '', ?string $reason = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
		}

		$ownership = $this->ownership->forObject($id);

		try {
			$override = $this->deleteGuard->guard($ownership, $reason, $user->getUID());
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(
				[
					'error' => $e->getMessage(),
					'ownership' => $ownership->toArray(),
				],
				Http::STATUS_FORBIDDEN
			);
		}

		if ($schema === '') {
			return new JSONResponse(['error' => 'A schema is required to delete an object.'], Http::STATUS_BAD_REQUEST);
		}

		try {
			if ($override !== null) {
				// Written onto the object before it goes, so the statement
				// survives in the audit trail rather than only in a log line.
				$this->objectService->saveObject(
					object: [LocalDeleteGuardInterface::OVERRIDE_KEY => $override] + $this->readObject(id: $id, register: $register, schema: $schema),
					options: RegisterSave::options(register: $register, schema: $schema, uuid: $id)
				);
			}

			$this->objectService->deleteObject(new ObjectDeletion(uuid: $id, target: new ObjectFindTarget(register: $register, schema: $schema)));
		} catch (Throwable $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse(['deleted' => true, 'override' => $override]);
	}//end destroy()

	/**
	 * Check a synchronisation's disappearance policy before it is saved.
	 *
	 * The synchronisation itself is written through OpenRegister's objects
	 * API, so this is the refusal integriq can own: the edit screen asks here
	 * first, and a value this engine does not know is named as such rather
	 * than stored and silently read as `delete`.
	 *
	 * @param array<string,mixed> $sourceConfig The sourceConfig about to be saved.
	 *
	 * @return JSONResponse The verdict.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-a-misspelled-policy-is-refused-at-save
	 *
	 * @no-admin-idor-exempt Pure computation over the caller's own argument. The sourceConfig
	 *   arrives in the request and the answer is whether its policy value is one this engine
	 *   knows; no storage is read and no object is named, so there is nothing to scope.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function validatePolicy(array $sourceConfig = []): JSONResponse {
		try {
			$policy = DisappearancePolicy::fromSourceConfig($sourceConfig);
		} catch (InvalidArgumentException $e) {
			return $this->invalidPolicy(message: $e->getMessage());
		}

		return new JSONResponse(['valid' => true, 'policy' => $policy]);
	}//end validatePolicy()

	/**
	 * The refusal answer for a policy that does not parse.
	 *
	 * @param string $message The parse error.
	 *
	 * @return JSONResponse The 400 answer naming the key and the accepted values.
	 */
	private function invalidPolicy(string $message): JSONResponse {
		return new JSONResponse(
			['valid' => false, 'error' => $message, 'key' => DisappearancePolicy::CONFIG_KEY, 'accepted' => DisappearancePolicy::ACCEPTED],
			Http::STATUS_BAD_REQUEST
		);
	}//end invalidPolicy()

	/**
	 * Read an object's data, or an empty array when it cannot be read.
	 *
	 * @param string $id The object's id.
	 * @param string $register The register.
	 * @param string $schema The schema.
	 *
	 * @return array<string,mixed> The object's data.
	 */
	private function readObject(string $id, string $register, string $schema): array {
		try {
			$entity = $this->objectService->find(id: $id, options: new ObjectFindOptions(register: $register, schema: $schema));
		} catch (Throwable $e) {
			return [];
		}

		if ($entity === null) {
			return [];
		}

		$data = $entity->getObject();

		if (is_array($data) === true) {
			return $data;
		}

		return [];
	}//end readObject()
}//end class

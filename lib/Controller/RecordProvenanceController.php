<?php

/**
 * Integriq RecordProvenanceController: where an OpenRegister record came from.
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
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\ContractLinks;
use OCA\Integriq\Service\RecordProvenanceServiceInterface;
use OCA\OpenRegister\Exception\NotAuthorizedException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Answers only for a record the caller may read: the read is checked first, under OpenRegister's rights.
 *
 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
 */
class RecordProvenanceController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param string                  $appName       The app id.
	 * @param IRequest                $request       The request.
	 * @param RecordProvenanceServiceInterface $provenance    Reads the provenance.
	 * @param OrObjectService         $objectService Checks the caller may read the record.
	 * @param IL10N                   $l             Translations.
	 * @param LoggerInterface         $logger        Records a failed read that is not a plain miss.
	 * @param ContractLinks           $links         Reads a core object's outside links.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly RecordProvenanceServiceInterface $provenance,
		private readonly OrObjectService $objectService,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly ContractLinks $links,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * The provenance of `?register=&schema=&id=`.
	 *
	 * @return JSONResponse The provenance, 400 without the three, 404 for a record the caller cannot read.
	 *
	 * @spec openspec/specs/synced-from-tab/spec.md#requirement-a-record-says-where-it-was-synchronized-from
	 */
	#[NoAdminRequired]
	public function show(): JSONResponse {
		$register = trim((string)$this->request->getParam('register', ''));
		$schema = trim((string)$this->request->getParam('schema', ''));
		$id = trim((string)$this->request->getParam('id', ''));
		if ($register === '' || $schema === '' || $id === '') {
			return new JSONResponse(['error' => $this->l->t('Name the register, the schema and the record.')], Http::STATUS_BAD_REQUEST);
		}

		$uuid = $this->readable(id: $id, options: new ObjectFindOptions(register: $register, schema: $schema));
		if ($uuid === null) {
			return new JSONResponse(['error' => $this->l->t('There is no such record.')], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse($this->provenance->provenance(recordId: $uuid));
	}//end show()

	/**
	 * The outside links of one core object, read from the contracts that link it.
	 *
	 * @param string $uuid The core object's uuid.
	 *
	 * @return JSONResponse The links (an empty list for an unlinked object), 404 for an object the caller cannot read.
	 *
	 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
	 */
	#[NoAdminRequired]
	public function links(string $uuid): JSONResponse {
		$readable = $this->readable(id: trim($uuid), options: null);
		if ($readable === null) {
			return new JSONResponse(['error' => $this->l->t('There is no such record.')], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(['results' => $this->links->forTarget(targetId: $readable)]);
	}//end links()

	/**
	 * The core objects a caller may read that a contract holding the outside key links.
	 *
	 * @param string $key The outside key, for example CON-1845.
	 *
	 * @return JSONResponse `results`: the uuids; an empty list for a key no contract holds or only for objects the caller cannot read.
	 *
	 * @spec openspec/changes/contract-key-lookup/specs/contract-links/spec.md#requirement-a-core-object-is-found-by-the-outside-key-its-contract-holds
	 */
	#[NoAdminRequired]
	public function byKey(string $key): JSONResponse {
		$readable = [];
		foreach ($this->links->objectsForKey(key: $key) as $uuid) {
			$found = $this->readable(id: $uuid, options: null);
			if ($found !== null) {
				$readable[] = $found;
			}
		}

		return new JSONResponse(['results' => array_values(array_unique($readable))]);
	}//end byKey()

	/**
	 * The uuid of a record the caller may read under OpenRegister's rights, or null for a miss, a refusal or a failed read.
	 *
	 * @param string                 $id      The uuid.
	 * @param ObjectFindOptions|null $options The register and schema, when known.
	 *
	 * @return string|null The record's uuid.
	 */
	private function readable(string $id, ?ObjectFindOptions $options): ?string {
		if ($id === '') {
			return null;
		}

		try {
			$record = $this->objectService->find(id: $id, options: $options, _rbac: true, _multitenancy: true);
			return $record?->getUuid();
		} catch (DoesNotExistException | NotAuthorizedException) {
			// A miss and a refused read look the same to the caller: the record does not exist for them.
			return null;
		} catch (Throwable $exception) {
			// Fail closed, but leave a trace: a database or OpenRegister error is not a missing record.
			$this->logFailedRead(id: $id, exception: $exception);
			return null;
		}
	}//end readable()

	/**
	 * Log a record read that failed for another reason than a miss or a refusal.
	 *
	 * @param string    $id        The uuid.
	 * @param Throwable $exception The failure.
	 *
	 * @return void
	 */
	private function logFailedRead(string $id, Throwable $exception): void {
		$this->logger->error(
			'RecordProvenanceController: reading the record failed: ' . $exception->getMessage(),
			['exception' => $exception, 'id' => $id]
		);
	}//end logFailedRead()
}//end class

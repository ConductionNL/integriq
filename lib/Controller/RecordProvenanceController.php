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
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly RecordProvenanceServiceInterface $provenance,
		private readonly OrObjectService $objectService,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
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

		try {
			$record = $this->objectService->find(
				id: $id,
				options: new ObjectFindOptions(register: $register, schema: $schema),
				_rbac: true,
				_multitenancy: true
			);
		} catch (DoesNotExistException | NotAuthorizedException) {
			// A miss and a refused read look the same to the caller: the record does not exist for them.
			$record = null;
		} catch (Throwable $exception) {
			// Fail closed, but leave a trace: a database or OpenRegister error is not a missing record.
			$this->logger->error(
				'RecordProvenanceController: reading the record failed: ' . $exception->getMessage(),
				['exception' => $exception, 'register' => $register, 'schema' => $schema, 'id' => $id]
			);
			$record = null;
		}

		if ($record === null) {
			return new JSONResponse(['error' => $this->l->t('There is no such record.')], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse($this->provenance->provenance(recordId: (string)$record->getUuid()));
	}//end show()
}//end class

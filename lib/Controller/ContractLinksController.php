<?php

/**
 * Integriq ContractLinksController: the outside records a core object is linked to.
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
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Service\ContractLinks;
use OCA\OpenRegister\Exception\NotAuthorizedException;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Answers only for an object the caller may read: the read is checked first, under OpenRegister's rights.
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */
class ContractLinksController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param string          $appName       The app id.
	 * @param IRequest        $request       The request.
	 * @param ContractLinks   $links         Reads the links.
	 * @param OrObjectService $objectService Checks the caller may read the object.
	 * @param IL10N           $l             Translations.
	 * @param LoggerInterface $logger        Records a failed read that is not a plain miss.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly ContractLinks $links,
		private readonly OrObjectService $objectService,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * The outside links of one core object.
	 *
	 * @param string $uuid The core object's uuid.
	 *
	 * @return JSONResponse The links (an empty list for an unlinked object), 404 for an object the caller cannot read.
	 *
	 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function show(string $uuid): JSONResponse {
		$uuid = trim($uuid);
		$object = null;
		try {
			if ($uuid !== '') {
				$object = $this->objectService->find(id: $uuid, _rbac: true, _multitenancy: true);
			}
		} catch (DoesNotExistException | NotAuthorizedException) {
			// A miss and a refused read look the same to the caller: the object does not exist for them.
			$object = null;
		} catch (Throwable $exception) {
			// Fail closed, but leave a trace: a database or OpenRegister error is not a missing object.
			$this->logger->error(
				'ContractLinksController: reading the object failed: ' . $exception->getMessage(),
				['exception' => $exception, 'id' => $uuid]
			);
			$object = null;
		}

		if ($object === null) {
			return new JSONResponse(['error' => $this->l->t('There is no such record.')], Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(['results' => $this->links->forTarget(targetId: (string)$object->getUuid())]);
	}//end show()
}//end class

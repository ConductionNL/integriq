<?php

/**
 * Reads and deletes the OpenRegister object behind an ownership answer.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Ownership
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

namespace OCA\Integriq\Service\Ownership;

use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Throwable;

/**
 * The object store the ownership endpoints read from and delete in.
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-the-consuming-app-reads-ownership-through-one-contract-req-sor-006
 */
class OwnedObjectStore {
	/**
	 * Constructor.
	 *
	 * @param OrObjectService $objectService OpenRegister's object service.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * The object's data, or an empty array when it cannot be read.
	 *
	 * @param string $id       The object's uuid.
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 *
	 * @return array<string, mixed> The object's data.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-the-consuming-app-reads-ownership-through-one-contract-req-sor-006
	 */
	public function read(string $id, string $register, string $schema): array {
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
	}//end read()

	/**
	 * Delete the object, first writing an override statement onto it when one is given.
	 *
	 * The statement is saved before the delete so it survives in the audit
	 * trail rather than only in a log line.
	 *
	 * @param string                    $id       The object's uuid.
	 * @param string                    $register The register slug.
	 * @param string                    $schema   The schema slug.
	 * @param array<string, mixed>|null $override The override statement, or null.
	 *
	 * @return void
	 *
	 * @throws Throwable When OpenRegister refuses the save or the delete.
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-local-delete-of-a-source-owned-record-is-refused-unless-somebody-says-why-req-sor-005
	 */
	public function delete(string $id, string $register, string $schema, ?array $override): void {
		if ($override !== null) {
			$this->objectService->saveObject(
				object: [LocalDeleteGuardInterface::OVERRIDE_KEY => $override] + $this->read(id: $id, register: $register, schema: $schema),
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $register, schema: $schema), uuid: $id)
			);
		}

		$this->objectService->deleteObject(new ObjectDeletion(uuid: $id, target: new ObjectFindTarget(register: $register, schema: $schema)));
	}//end delete()
}//end class

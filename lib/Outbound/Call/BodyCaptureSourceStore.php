<?php

/**
 * Integriq BodyCaptureSourceStore.
 *
 * Reads a source for its investigation window and saves the window fields
 * back through OpenRegister's audited save, so the source's audit trail names
 * the administrator and the reason. Woo row 13.23, decision D5.
 *
 * @category Outbound
 * @package  OCA\Integriq\Outbound\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
 */

declare(strict_types=1);

namespace OCA\Integriq\Outbound\Call;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use Throwable;

/**
 * Finds and saves the source an investigation window belongs to.
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
 */
class BodyCaptureSourceStore {

	/**
	 * The register the sources live in.
	 *
	 * @var string
	 */
	private const REGISTER = 'integriq';

	/**
	 * The schema of a source.
	 *
	 * @var string
	 */
	private const SCHEMA = 'source';

	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService Reads and saves the source.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
	) {

	}//end __construct()

	/**
	 * Read the source.
	 *
	 * @param string $id The source uuid.
	 *
	 * @return ObjectEntity|null The source, or null when there is none.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
	 */
	public function find(string $id): ?ObjectEntity {
		try {
			$source = $this->objectService->find(
				id: $id,
				options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA),
				_rbac: false
			);
		} catch (DoesNotExistException) {
			return null;
		}

		if (($source instanceof ObjectEntity) === false) {
			return null;
		}

		return $source;

	}//end find()

	/**
	 * Save the source with its window fields through the audited path.
	 *
	 * Not silent: the audit trail entry is how opening and closing are
	 * recorded with the principal and the reason.
	 *
	 * @param ObjectEntity $source The source.
	 * @param array<string,mixed> $data The source with its window fields set.
	 *
	 * @return string|null The saved source's uuid, or null when the save failed.
	 *
	 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
	 */
	public function save(ObjectEntity $source, array $data): ?string {
		try {
			$saved = $this->objectService->saveObject(
				object: $data,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA),
					uuid: $source->getUuid()
				),
				_rbac: false
			);
		} catch (Throwable) {
			return null;
		}

		return $saved->getUuid();

	}//end save()
}//end class

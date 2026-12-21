<?php

/**
 * Integriq OpenRegister App Import
 *
 * Hands a register definition to OpenRegister's importer through the import
 * value object (importApp(AppImport)) when the installed OpenRegister has it,
 * and through the older importFromApp(..., force) call when it does not.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Kernel\Contracts\Value\AppImport;

/**
 * Calls OpenRegister's app import with the API the installed version offers.
 *
 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-register-descriptor-import-via-or-configurationservice-on-install-upgrade-req-001
 */
final class OpenRegisterAppImport {

	/**
	 * Import one app configuration into OpenRegister.
	 *
	 * @param object                                                               $importer OpenRegister's ConfigurationService.
	 * @param array{appId: string, data: array, version: string, force: bool} $import   The import, named as AppImport names it.
	 *
	 * @return array The importer's result, or an empty array when it answered nothing.
	 *
	 * @spec openspec/specs/repair-and-app-boot/spec.md#requirement-register-descriptor-import-via-or-configurationservice-on-install-upgrade-req-001
	 */
	public function run(object $importer, array $import): array {
		$hasValueObject = class_exists(AppImport::class) === true && method_exists($importer, 'importApp') === true;
		$result         = match ($hasValueObject) {
			true => $importer->importApp(import: new AppImport(...$import)),
			false => $importer->importFromApp(...$import),
		};

		// A test double or an older importer may answer nothing; callers read an array.
		if (is_array($result) === false) {
			return [];
		}

		return $result;
	}//end run()
}//end class

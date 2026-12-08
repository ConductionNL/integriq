<?php

/**
 * Integriq DeliveryPackageBuild.
 *
 * Checks that every version a delivery package references is sealed (change publication-regime-mappings-from-decidiq).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);


namespace OCA\Integriq\Service\Publication;

/**
 * The build step of a delivery package: the validation errors of its versions.
 *
 * A package builds only from versions that exist in the register and schema
 * the package names and sit in one of its sealed states. Every version that
 * does not is named in its own error; a package without versions is one error.
 * Where the versions live and which states count as sealed is package data,
 * so nothing here knows the app that holds them.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
 */
class DeliveryPackageBuild {

	/**
	 * The package schema.
	 */
	public const SCHEMA = 'publication_delivery_package';

	/**
	 * Defaults for the package fields that say where versions live.
	 */
	private const DEFAULTS = [
		'versionRegister' => 'decidiq',
		'versionSchema' => 'governing-document-versie',
		'versionStatusField' => 'status',
		'sealedStates' => ['in-effect', 'replaced', 'lapsed'],
	];

	/**
	 * Constructor.
	 *
	 * @param EngineObjectReader $reader Reads the versions.
	 */
	public function __construct(
		private readonly EngineObjectReader $reader,
	) {

	}//end __construct()

	/**
	 * The validation errors of a package; empty when it builds.
	 *
	 * @param array<string,mixed> $package The package data.
	 *
	 * @return list<array{code: string, version: string, message: string}>
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
	 */
	public function errors(array $package): array {
		$versions = array_values(array_filter(array_map('strval', (array)($package['versions'] ?? [])), static fn (string $v): bool => trim($v) !== ''));
		if ($versions === []) {
			return [['code' => 'no-versions', 'version' => '', 'message' => 'The package references no version.']];
		}

		$setting = $this->settings(package: $package);
		$errors = [];
		foreach (array_unique($versions) as $version) {
			$error = $this->versionError(version: $version, setting: $setting);
			if ($error !== null) {
				$errors[] = $error;
			}
		}

		return $errors;

	}//end errors()

	/**
	 * Where the versions live and which states are sealed, defaults filled in.
	 *
	 * @param array<string,mixed> $package The package data.
	 *
	 * @return array{versionRegister: string, versionSchema: string, versionStatusField: string, sealedStates: list<string>}
	 */
	private function settings(array $package): array {
		$setting = self::DEFAULTS;
		foreach (['versionRegister', 'versionSchema', 'versionStatusField'] as $key) {
			$value = trim((string)($package[$key] ?? ''));
			if ($value !== '') {
				$setting[$key] = $value;
			}
		}

		$states = array_values(array_map('strval', (array)($package['sealedStates'] ?? [])));
		if ($states !== []) {
			$setting['sealedStates'] = $states;
		}

		return $setting;

	}//end settings()

	/**
	 * The error for one version, or null when it is sealed.
	 *
	 * @param string                                                                                                    $version The version reference.
	 * @param array{versionRegister: string, versionSchema: string, versionStatusField: string, sealedStates: list<string>} $setting Where versions live.
	 *
	 * @return array{code: string, version: string, message: string}|null
	 */
	private function versionError(string $version, array $setting): ?array {
		$row = $this->reader->one(register: $setting['versionRegister'], schema: $setting['versionSchema'], uuid: $version);
		if ($row === null) {
			return ['code' => 'version-not-found', 'version' => $version, 'message' => sprintf('Version %s does not exist.', $version)];
		}

		$state = (string)($row[$setting['versionStatusField']] ?? '');
		if (in_array($state, $setting['sealedStates'], true) === false) {
			return [
				'code' => 'version-not-sealed',
				'version' => $version,
				'message' => sprintf('Version %s is not sealed (its state is "%s").', $version, $state),
			];
		}

		return null;

	}//end versionError()
}//end class

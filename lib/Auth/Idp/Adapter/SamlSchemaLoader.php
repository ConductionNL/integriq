<?php

/**
 * Integriq SamlSchemaLoader.
 *
 * Nextcloud installs a libxml external entity loader that answers null for
 * every resource (its XXE hardening). The SAML toolkit validates a Response
 * against its bundled XSDs, which import one another by file, so under that
 * loader every schema load fails and every Response is refused as "Not match
 * the saml-schema-protocol-2.0.xsd". For the length of one check this lets
 * libxml load the files inside the toolkit's own schema directory, and
 * nothing else, then puts the previous loader back. A Response can still
 * reach no file and no URL: the toolkit refuses a DOCTYPE outright, and any
 * other resource still resolves to nothing.
 *
 * @category Service
 * @package  OCA\Integriq\Auth\Idp\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Auth\Idp\Adapter;

/**
 * Admits the toolkit's bundled schemas to libxml, and puts the loader back.
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
 */
final class SamlSchemaLoader {

	/**
	 * Let libxml load the files inside one schema directory, and only those.
	 *
	 * @param string $schemaDirectory The toolkit's schema directory.
	 *
	 * @return callable(): void Puts the previous loader back.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
	 */
	public function allowBundledSchemas(string $schemaDirectory): callable {
		$previous = libxml_get_external_entity_loader();
		$root = realpath($schemaDirectory);

		// The loader is called with (publicId, systemId, context); only the last two matter.
		libxml_set_external_entity_loader(
			static fn (mixed ...$arguments): ?string => self::resolve(
				root: $root,
				systemId: (string)($arguments[1] ?? ''),
				context: (array)($arguments[2] ?? [])
			)
		);

		return static function () use ($previous): void {
			libxml_set_external_entity_loader($previous);
		};

	}//end allowBundledSchemas()

	/**
	 * The path of a schema file inside the root, or null for anything else.
	 *
	 * A relative system id (an `xs:import` schemaLocation) is resolved against
	 * the directory of the schema that names it.
	 *
	 * @param string|false        $root     The real path of the schema directory, false when it is missing.
	 * @param string              $systemId The resource libxml asks for.
	 * @param array<string,mixed> $context  libxml's context: `directory` of the referring document.
	 *
	 * @return string|null The real path, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
	 */
	public static function resolve(string|false $root, string $systemId, array $context = []): ?string {
		if (str_starts_with($systemId, 'file://') === true) {
			$systemId = substr($systemId, strlen('file://'));
		}

		if ($root === false || self::isLocalId(systemId: $systemId) === false) {
			return null;
		}

		$candidate = $systemId;
		if (str_starts_with($systemId, '/') === false) {
			$candidate = rtrim((string)($context['directory'] ?? $root), '/').'/'.$systemId;
		}

		$real = realpath($candidate);
		if ($real === false || is_file($real) === false || str_starts_with($real, $root.DIRECTORY_SEPARATOR) === false) {
			return null;
		}

		return $real;

	}//end resolve()

	/**
	 * Whether a system id is a local path: not empty and without a URL scheme.
	 *
	 * @param string $systemId The resource libxml asks for.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
	 */
	private static function isLocalId(string $systemId): bool {
		return $systemId !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', $systemId) !== 1;
	}//end isLocalId()
}//end class

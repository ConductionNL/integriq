<?php

/**
 * Who a GitHub App is created for, and its name.
 *
 * @category Service
 * @package  OCA\Integriq\Service\GitHubApp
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

namespace OCA\Integriq\Service\GitHubApp;

/**
 * The owner the administrator picked on the Connections tab: an organisation login or the personal
 * account ('user'), plus the App name (empty means the default name).
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
 */
final class GitHubAppOwner {
	/**
	 * Constructor.
	 *
	 * @param string $type         'organization' or 'user'.
	 * @param string $organization The organisation login (ignored for 'user').
	 * @param string $name         The App name, or '' for the default.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $organization,
		public readonly string $name,
	) {
	}//end __construct()

	/**
	 * The owner from the start form; a missing owner type means an organisation.
	 *
	 * @param array<string, mixed> $form The form: ownerType, organization and name.
	 *
	 * @return self
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function fromForm(array $form): self {
		$type = self::text(value: ($form['ownerType'] ?? ''));
		if ($type === '') {
			$type = 'organization';
		}

		return new self(
			type: $type,
			organization: self::text(value: ($form['organization'] ?? '')),
			name: self::text(value: ($form['name'] ?? ''))
		);
	}//end fromForm()

	/**
	 * A form value as trimmed text; anything but a scalar is ''.
	 *
	 * @param mixed $value The form value.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-creates-the-github-app-with-one-click-req-gha-005
	 */
	public static function text(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string) $value);
	}//end text()
}//end class

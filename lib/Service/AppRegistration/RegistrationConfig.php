<?php

/**
 * Reads a source's `configuration.registration`.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AppRegistration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\AppRegistration;

use InvalidArgumentException;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The parts of `configuration.registration` the start and the callback read.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
final class RegistrationConfig {
	/**
	 * The registration configuration.
	 *
	 * @var array<string, mixed>
	 */
	private readonly array $registration;

	/**
	 * Read the registration of a source.
	 *
	 * @param ObjectEntity $source The source.
	 *
	 * @throws InvalidArgumentException When the source declares no registration.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function __construct(ObjectEntity $source) {
		$registration = (((array) $source->getObject())['configuration']['registration'] ?? null);
		if (is_array($registration) === false || is_array($registration['manifestTemplate'] ?? null) === false) {
			throw new InvalidArgumentException(message: 'This source declares no app registration.');
		}

		$this->registration = $registration;
	}//end __construct()

	/**
	 * An object section, [] when absent.
	 *
	 * @param string $name The key.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function section(string $name): array {
		$value = ($this->registration[$name] ?? []);
		if (is_array($value) === false) {
			return [];
		}

		return $value;
	}//end section()

	/**
	 * A list of texts, [] when absent.
	 *
	 * @param string $name The key.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function list(string $name): array {
		return array_values(array_map('strval', (array) ($this->registration[$name] ?? [])));
	}//end list()

	/**
	 * A text value.
	 *
	 * @param string $name    The key.
	 * @param string $default The value when absent.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function text(string $name, string $default): string {
		$value = ($this->registration[$name] ?? $default);
		if (is_scalar($value) === false) {
			return $default;
		}

		return (string) $value;
	}//end text()

	/**
	 * The value at a dot path of a decoded answer.
	 *
	 * @param array<mixed> $data The answer.
	 * @param string       $path The dot path.
	 *
	 * @return mixed The value, or null.
	 *
	 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
	 */
	public function valueAt(array $data, string $path): mixed {
		$value = $data;
		foreach (explode('.', $path) as $segment) {
			if (is_array($value) === false || array_key_exists($segment, $value) === false) {
				return null;
			}

			$value = $value[$segment];
		}

		return $value;
	}//end valueAt()
}//end class

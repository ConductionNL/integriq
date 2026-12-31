<?php

/**
 * Reads the message rows an exchange adapter keeps in OpenRegister.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;

/**
 * Used by the ROD, Verzuimloket, iWmo/iJw, OSO and UWLR adapters: their retry
 * sweeps and their lookups by kenmerk or ref read the same register/schema rows,
 * without RBAC (a background job has no user).
 *
 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
 */
final class MessageRows {
	/**
	 * Constructor.
	 *
	 * @param ObjectService $objectService OpenRegister's object service.
	 * @param string        $register      The adapter's register slug.
	 * @param string        $schema        The message schema slug.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly string $register,
		private readonly string $schema,
	) {
	}//end __construct()

	/**
	 * Every message row matching the filters.
	 *
	 * @param array<string, mixed> $filters Filters besides register and schema.
	 *
	 * @return array The rows.
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 */
	public function all(array $filters): array {
		return $this->read(config: ['filters' => $this->withTarget(filters: $filters)]);
	}//end all()

	/**
	 * The first message row matching the filters, or null.
	 *
	 * @param array<string, mixed> $filters Filters besides register and schema.
	 *
	 * @return ObjectEntity|null The row.
	 *
	 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
	 */
	public function first(array $filters): ?ObjectEntity {
		$rows = $this->read(config: ['filters' => $this->withTarget(filters: $filters), 'limit' => 1]);

		return ($rows[0] ?? null);
	}//end first()

	/**
	 * The filters with the register and schema in front.
	 *
	 * @param array<string, mixed> $filters The other filters.
	 *
	 * @return array<string, mixed>
	 */
	private function withTarget(array $filters): array {
		return (['register' => $this->register, 'schema' => $this->schema] + $filters);
	}//end withTarget()

	/**
	 * The rows of one findAll() call, unwrapped from `{results}` when wrapped.
	 *
	 * @param array<string, mixed> $config The findAll() configuration.
	 *
	 * @return array The rows.
	 */
	private function read(array $config): array {
		$matches = $this->objectService->findAll(config: $config, _rbac: false);

		return ($matches['results'] ?? $matches);
	}//end read()
}//end class

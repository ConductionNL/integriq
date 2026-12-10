<?php

/**
 * Stub for OCA\OpenRegister\Db\Schema: only what integriq's unit tests read.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Db;

/**
 * A schema with a slug and its required field names.
 */
class Schema {

	/**
	 * The slug.
	 *
	 * @var string
	 */
	private string $slug = '';

	/**
	 * The slug.
	 *
	 * @return string
	 */
	public function getSlug(): string {
		return $this->slug;
	}//end getSlug()

	/**
	 * Set the slug.
	 *
	 * @param string $slug The slug.
	 *
	 * @return void
	 */
	public function setSlug(string $slug): void {
		$this->slug = $slug;
	}//end setSlug()

	/**
	 * Required field names.
	 *
	 * @var array
	 */
	private array $required = [];

	/**
	 * The required field names, never null (as openregister main).
	 *
	 * @return array
	 */
	public function getRequired(): array {
		return $this->required;
	}//end getRequired()

	/**
	 * Set the required field names; a JSON string is decoded, anything else
	 * unreadable becomes the empty list (as openregister main).
	 *
	 * @param array|string|null $required The required field names (array or JSON string).
	 *
	 * @return void
	 */
	public function setRequired(array|string|null $required): void {
		if (is_string($required) === true) {
			$decoded        = json_decode($required, true);
			$this->required = [];
			if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) === true) {
				$this->required = $decoded;
			}

			return;
		}

		$this->required = ($required ?? []);
	}//end setRequired()
}//end class

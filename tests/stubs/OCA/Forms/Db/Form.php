<?php

/**
 * Stub for OCA\Forms\Db\Form.
 *
 * `forms` is an optional Nextcloud App Store app not present in the
 * standalone composer dev-environment (and not installed in the checked
 * server checkout either — see discovery.md). This minimal stub exposes
 * only the accessors this app's `NextcloudFormsEventListener` reads
 * (`getId()`, `getTitle()`), verified against the public `nextcloud/forms`
 * source (`lib/Db/Form.php`, `main` branch, fetched during
 * nextcloud-event-hub's implementation) — the real class extends NC's
 * `OCP\AppFramework\Db\Entity` and gets `getId()`/`getTitle()` via magic
 * `@method` accessors; this stub declares them directly for a dependency-free
 * test double.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Forms\Db;

/**
 * Minimal stub for OCA\Forms\Db\Form.
 */
class Form {

	/**
	 * Constructor.
	 *
	 * @param integer $id The form id.
	 * @param string $title The form title.
	 */
	public function __construct(
		private int $id,
		protected string $title = '',
	) {

	}//end __construct()

	/**
	 * Get the form id.
	 *
	 * @return integer
	 */
	public function getId(): int {
		return $this->id;
	}//end getId()

	/**
	 * Get the form title.
	 *
	 * @return string
	 */
	/**
	 * Forms' Form is a Nextcloud Entity: getTitle() and the other column getters are
	 * `@method`s served by Entity::__call, not declared methods. The stub does the same,
	 * so code that probes them with method_exists() fails here as it does live.
	 *
	 * @param string            $name      The method.
	 * @param array<int, mixed> $arguments The arguments.
	 *
	 * @return mixed The column value.
	 */
	public function __call(string $name, array $arguments): mixed {
		$property = lcfirst(substr($name, 3));
		if (str_starts_with($name, 'get') === true && $property !== 'id' && property_exists($this, $property) === true) {
			return $this->$property;
		}

		throw new \BadFunctionCallException($name . ' is not a valid attribute');
	}//end __call()

	/**
	 * Read the form as a plain array (mirrors the real class's `read()`).
	 *
	 * @return array
	 */
	public function read(): array {
		return [
			'id' => $this->id,
			'title' => $this->title,
		];

	}//end read()
}//end class

<?php

/**
 * Stub for OCA\OpenRegister\Exception\ObjectExistsException.
 *
 * What OpenRegister's saveObject() throws when the save policy sets
 * `failIfExists` and the identifier is already taken. The sync engine claims a
 * new synchronization contract with it (REQ-021, contract first); this stub
 * keeps that catchable in the bare, no-server test mode, like the exceptions
 * beside it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Exception;

use Exception;
use Throwable;

/**
 * Minimal stub for OCA\OpenRegister\Exception\ObjectExistsException.
 */
class ObjectExistsException extends Exception {

	/**
	 * The identifier that already existed.
	 *
	 * @var string|null
	 */
	private ?string $uuid = null;

	/**
	 * Whether a soft-deleted object holds the identifier.
	 *
	 * @var bool
	 */
	private bool $deleted = false;

	/**
	 * Constructor.
	 *
	 * @param string         $message  The message.
	 * @param string|null    $uuid     The identifier that already existed.
	 * @param int            $code     The code.
	 * @param Throwable|null $previous The previous throwable.
	 */
	public function __construct(
		string $message = 'An object with this identifier already exists',
		?string $uuid = null,
		int $code = 409,
		?Throwable $previous = null,
	) {
		$this->uuid = $uuid;
		parent::__construct($message, $code, $previous);
	}

	/**
	 * The identifier that already existed.
	 *
	 * @return string|null The uuid.
	 */
	public function getUuid(): ?string {
		return $this->uuid;
	}

	/**
	 * The refusal of a claim on an identifier that a soft-deleted object still holds.
	 *
	 * @param string $uuid The identifier the deleted object holds.
	 *
	 * @return self
	 */
	public static function heldByDeletedObject(string $uuid): self {
		$refusal = new self(
			message: sprintf('The identifier "%s" is held by a deleted object.', $uuid),
			uuid: $uuid
		);
		$refusal->deleted = true;

		return $refusal;
	}

	/**
	 * Whether the identifier is held by a soft-deleted object rather than a live one.
	 *
	 * @return bool
	 */
	public function isHeldByDeletedObject(): bool {
		return $this->deleted;
	}
}

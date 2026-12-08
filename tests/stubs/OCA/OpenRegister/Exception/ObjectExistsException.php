<?php

/**
 * Stub for OCA\OpenRegister\Exception\ObjectExistsException.
 *
 * What OpenRegister's saveObject() throws when `failIfExists` is set and the
 * identifier is already taken (openregister#2215). The sync engine claims a new
 * synchronization contract with it (REQ-021, contract first); this stub keeps
 * that catchable in the bare, no-server test mode, like the exceptions beside it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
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

	public function __construct(
		string $message = 'An object with this identifier already exists',
		?string $uuid = null,
		int $code = 409,
		?Throwable $previous = null,
	) {
		$this->uuid = $uuid;
		parent::__construct($message, $code, $previous);
	}

	public function getUuid(): ?string {
		return $this->uuid;
	}
}

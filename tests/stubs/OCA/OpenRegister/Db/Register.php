<?php

/**
 * Stub for OCA\OpenRegister\Db\Register.
 *
 * OpenRegister is a peer Nextcloud app that is not available in the
 * standalone composer dev-environment. This stub gives static analysis and
 * unit tests the register entity that save options and file lookups name in
 * their signatures. It uses the real Entity base so the magic __call-based
 * accessors resolve the way they do in production.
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

use OCP\AppFramework\Db\Entity;

/**
 * Minimal stub for OCA\OpenRegister\Db\Register.
 */
class Register extends Entity {
}//end class

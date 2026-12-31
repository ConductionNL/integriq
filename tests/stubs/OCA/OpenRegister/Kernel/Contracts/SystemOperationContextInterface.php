<?php

/**
 * Stub of OpenRegister's system-operation scope contract (openregister lib/Kernel/Contracts).
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Kernel\Contracts;

interface SystemOperationContextInterface {

	public function run(callable $operation);

	public function suspend(callable $operation);

	public function assertSystem(string $what, callable $operation);

	public function isActive(): bool;
}

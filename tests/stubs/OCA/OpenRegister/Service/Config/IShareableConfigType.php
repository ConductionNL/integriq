<?php

/**
 * Stub for OCA\OpenRegister\Service\Config\IShareableConfigType.
 *
 * Mirrors OpenRegister's contract for a shareable configuration type.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Service\Config;

/**
 * The contract every shareable configuration type implements.
 */
interface IShareableConfigType {
	public function getId(): string;

	public function getDisplayName(): string;

	public function getTopic(): string;

	public function serialise(array $selection): array;

	public function deserialise(array $bundle): array;
}//end interface

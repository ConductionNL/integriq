<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Exception;

use OCA\Integriq\Exception\IdpMetadataUnavailableException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Exception\IdpMetadataUnavailableException::class)]
final class IdpMetadataUnavailableExceptionTest extends TestCase {

	public function testTheDetailIsTheMessage(): void {
		$exception = new IdpMetadataUnavailableException('registration r1: signing certificate');
		$this->assertSame('registration r1: signing certificate', $exception->getMessage());
	}
}

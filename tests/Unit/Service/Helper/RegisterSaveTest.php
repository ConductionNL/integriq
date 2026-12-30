<?php

/**
 * RegisterSaveTest
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Service\Helper
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction b.v.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT:auto
 * @link      https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\RegisterSave;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RegisterSave::class)]
final class RegisterSaveTest extends TestCase {

	/**
	 * The options carry the register, the schema and the uuid it was given.
	 */
	public function testTheOptionsCarryTheTargetAndTheUuid(): void {
		$options = (new RegisterSave())->saveOptions(register: 'integriq', schema: 'source', uuid: 'abc');

		$this->assertSame('abc', $options->uuid);
		$this->assertSame('integriq', $options->target->register);
		$this->assertSame('source', $options->target->schema);
	}

	/**
	 * Without a uuid the options describe a new object.
	 */
	public function testNoUuidMeansANewObject(): void {
		$options = (new RegisterSave())->saveOptions(register: 'integriq', schema: 'source');

		$this->assertNull($options->uuid);
	}

	/**
	 * The static form answers the same options as the instance form.
	 */
	public function testTheStaticFormAnswersTheSameOptions(): void {
		$this->assertEquals(
			(new RegisterSave())->saveOptions(register: 'a', schema: 'b', uuid: 'c'),
			RegisterSave::options(register: 'a', schema: 'b', uuid: 'c')
		);
	}
}

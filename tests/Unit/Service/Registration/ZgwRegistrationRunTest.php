<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Registration;

use OCA\Integriq\Service\Registration\ZgwRegistrationRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A registration run remembers the steps done so a retry skips them.
 */
#[CoversClass(\OCA\Integriq\Service\Registration\ZgwRegistrationRun::class)]
class ZgwRegistrationRunTest extends TestCase {

	/**
	 * A recorded step is found by name, an unknown one is null, and the order is kept.
	 *
	 * @return void
	 */
	public function testStepsAreRecordedAndFoundByName(): void {
		$run = new ZgwRegistrationRun(settings: ['zaaktype' => 'zt-1'], steps: [['step' => 'zaak', 'url' => 'z/1'], ['no' => 'name']]);

		$this->assertSame(['zaaktype' => 'zt-1'], $run->settings);
		$this->assertSame(['step' => 'zaak', 'url' => 'z/1'], $run->done('zaak'));
		$this->assertNull($run->done('document'));

		$run->record(['step' => 'document', 'url' => 'd/1']);

		$this->assertSame(['step' => 'document', 'url' => 'd/1'], $run->done('document'));
		$this->assertSame([['step' => 'zaak', 'url' => 'z/1'], ['no' => 'name'], ['step' => 'document', 'url' => 'd/1']], $run->steps());
	}//end testStepsAreRecordedAndFoundByName()
}//end class

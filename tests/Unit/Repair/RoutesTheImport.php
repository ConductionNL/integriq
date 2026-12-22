<?php

/**
 * Stubs the register import on a ConfigurationService mock, whichever call the installed OpenRegister has.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\OpenRegister\Kernel\Contracts\Value\AppImport;
use OCA\OpenRegister\Service\ConfigurationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;

/**
 * OpenRegister builds that have importApp(AppImport) receive the import there; older ones through
 * importFromApp(appId, data, version). The repair step picks the call the same way, so a test hands the
 * handler over once and this trait puts it on the call the step will make.
 */
trait RoutesTheImport {

	/**
	 * Stub the import call the repair step makes with a handler taking the app id, the descriptor and the version.
	 *
	 * @param MockObject         $service The ConfigurationService mock.
	 * @param callable           $handler Receives (string $appId, array $data, string $version) and answers the import's result.
	 * @param InvocationOrder|null $times   How often the import is expected, any number when null.
	 *
	 * @return void
	 */
	private function routeImport(MockObject $service, callable $handler, ?InvocationOrder $times = null): void {
		$hasValueObject = class_exists(AppImport::class) === true && method_exists(ConfigurationService::class, 'importApp') === true;
		$method         = ['importFromApp', 'importApp'][(int)$hasValueObject];
		$builder        = $service->expects($times ?? $this->any())->method($method);
		if ($hasValueObject === true) {
			$builder->willReturnCallback(static fn (AppImport $import): mixed => $handler($import->appId, $import->data, $import->version));
			return;
		}

		$builder->willReturnCallback($handler);
	}//end routeImport()
}//end trait

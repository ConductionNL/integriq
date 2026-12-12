<?php

/**
 * An unreadable php://input is read as an empty body, never as false.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\IntakeChannelsController;
use OCA\Integriq\Controller\NotifyNlController;
use OCA\Integriq\Controller\PaymentsController;
use OCA\Integriq\Controller\PeppolController;
use OCA\Integriq\Controller\RawRequestBody;
use OCA\Integriq\Controller\SmsStatusController;
use OCA\Integriq\Controller\SourceDestroyedController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/Fixtures/PhpInputShadow.php';

/**
 * Every raw-body reader answers '' when php://input cannot be read, and the body when it can.
 */
final class UnreadableRequestBodyTest extends TestCase {

	/**
	 * Drop the test's php://input.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset($GLOBALS['integriqControllerPhpInput']);
		parent::tearDown();
	}//end tearDown()

	/**
	 * The readers: class and method.
	 *
	 * @return array<string, array{class-string, string}>
	 */
	public static function readers(): array {
		return [
			'RawRequestBody'            => [RawRequestBody::class, 'read'],
			'PaymentsController'        => [PaymentsController::class, 'getRawContent'],
			'PeppolController'          => [PeppolController::class, 'getRawContent'],
			'NotifyNlController'        => [NotifyNlController::class, 'getRawContent'],
			'IntakeChannelsController'  => [IntakeChannelsController::class, 'getRawContent'],
			'SmsStatusController'       => [SmsStatusController::class, 'getRawContent'],
			'SourceDestroyedController' => [SourceDestroyedController::class, 'getRawContent'],
		];
	}//end readers()

	/**
	 * Read the body through the class's own reader, built without its dependencies.
	 *
	 * @param class-string $class  The class.
	 * @param string       $method The reader.
	 *
	 * @return mixed
	 */
	private function read(string $class, string $method): mixed {
		$reflection = new ReflectionClass($class);

		return $reflection->getMethod($method)->invoke($reflection->newInstanceWithoutConstructor());
	}//end read()

	/**
	 * An unreadable body is '', a readable one is passed through unchanged.
	 *
	 * @param class-string $class  The class.
	 * @param string       $method The reader.
	 *
	 * @return void
	 */
	#[DataProvider('readers')]
	public function testAnUnreadableBodyIsEmpty(string $class, string $method): void {
		$GLOBALS['integriqControllerPhpInput'] = false;
		$this->assertSame('', $this->read(class: $class, method: $method));

		$GLOBALS['integriqControllerPhpInput'] = '{"a":1}';
		$this->assertSame('{"a":1}', $this->read(class: $class, method: $method));
	}//end testAnUnreadableBodyIsEmpty()
}//end class

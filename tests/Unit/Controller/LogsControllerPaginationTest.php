<?php

/**
 * Pagination block of the logs listing.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://integriq.app
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\LogsController;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversMethod(\OCA\Integriq\Controller\LogsController::class, 'paginationFor')]
#[CoversMethod(\OCA\Integriq\Controller\LogsController::class, 'buildFilters')]
class LogsControllerPaginationTest extends TestCase {

	private function call(string $method, array $args): array {
		$controller = (new \ReflectionClass(LogsController::class))->newInstanceWithoutConstructor();
		$reflection = new ReflectionMethod(LogsController::class, $method);

		return $reflection->invokeArgs($controller, $args);
	}//end call()

	public function testSecondPageOfThree(): void {
		$result = $this->call('paginationFor', [20, 50, 20, 20]);

		$this->assertSame(2.0, (float) $result['page']);
		$this->assertSame(3.0, (float) $result['pages']);
		$this->assertSame(20, $result['results']);
		$this->assertSame(50, $result['total']);
	}//end testSecondPageOfThree()

	public function testZeroLimitIsOnePage(): void {
		$this->assertSame(['page' => 1, 'pages' => 1, 'results' => 4, 'total' => 4], $this->call('paginationFor', [4, 4, 0, 0]));
	}//end testZeroLimitIsOnePage()

	public function testFiltersKeepOnlySetParameters(): void {
		$result = $this->call('buildFilters', ['warn', null, 'abc', null, '2026-01-01']);

		$this->assertSame(['level' => 'warn', 'synchronization_id' => 'abc', 'date_to' => '2026-01-01'], $result);
	}//end testFiltersKeepOnlySetParameters()

}//end class

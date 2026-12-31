<?php

/**
 * Unit tests for the LogPageListing trait: one page of log objects with its paging figures.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\LogPageListing;
use OCA\Integriq\Service\SearchServiceInterface;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Paging arithmetic, the fixed register/schema filter and the error answer.
 */
class LogPageListingTest extends TestCase {

	/**
	 * The config the object service received.
	 *
	 * @var array<string,mixed>
	 */
	private array $config = [];

	/**
	 * Run the trait with the given query parameters and object-service answer.
	 *
	 * @param array<string,mixed> $params The request parameters.
	 * @param mixed               $answer What findAll returns, or a Throwable to throw.
	 *
	 * @return array{int, array<string,mixed>} The status and data of the response.
	 */
	private function page(array $params, mixed $answer): array {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$objects = $this->createMock(ObjectService::class);
		$objects->method('findAll')->willReturnCallback(
			function (array $config) use ($answer): array {
				$this->config = $config;
				if ($answer instanceof \Throwable) {
					throw $answer;
				}

				return $answer;
			}
		);
		$search = $this->createMock(SearchServiceInterface::class);
		$search->method('unsetSpecialQueryParams')->willReturnCallback(
			static fn (array $filters): array => array_diff_key($filters, ['_search' => true])
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params=[]): string => vsprintf($text, $params));

		$controller = new class($request, $objects, $l) {
			use LogPageListing;

			public function __construct(
				private IRequest $request,
				private ObjectService $orObjectService,
				private IL10N $l,
			) {
			}

			public function run(SearchServiceInterface $search): \OCP\AppFramework\Http\JSONResponse {
				return $this->logPage($search, 'callLog');
			}
		};

		$response = $controller->run($search);
		return [$response->getStatus(), $response->getData()];

	}//end page()

	public function testDefaultsAreTheFirstPageOfTwenty(): void {
		[$status, $data] = $this->page([], ['results' => [['id' => 1]], 'total' => 1]);
		$this->assertSame(200, $status);
		$this->assertSame(20, $this->config['limit']);
		$this->assertSame(0, $this->config['offset']);
		$this->assertSame(['register' => 'integriq', 'schema' => 'callLog'], $this->config['filters']);
		$this->assertSame(['results' => [['id' => 1]], 'page' => 1.0, 'pages' => 1.0, 'results_count' => 1, 'total' => 1], $data);

	}//end testDefaultsAreTheFirstPageOfTwenty()

	/**
	 * The page and limit parameters become an offset and the page number, and are not passed on as filters.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-pagination-computes-page-and-offset-from-query-params
	 *
	 * @return void
	 */
	public function testPageAndLimitBecomeAnOffsetAndAreNotFilters(): void {
		[, $data] = $this->page(['_page' => '3', '_limit' => '10', 'status' => 'failed', '_search' => 'x'], ['results' => [], 'total' => 45]);
		$this->assertSame(10, $this->config['limit']);
		$this->assertSame(20, $this->config['offset']);
		$this->assertSame(['register' => 'integriq', 'schema' => 'callLog', 'status' => 'failed'], $this->config['filters']);
		$this->assertSame(3.0, $data['page']);
		$this->assertSame(5.0, $data['pages']);
		$this->assertSame(45, $data['total']);

	}//end testPageAndLimitBecomeAnOffsetAndAreNotFilters()

	public function testAPlainListAnswerIsCountedAsItsOwnTotal(): void {
		[, $data] = $this->page([], [['id' => 1], ['id' => 2]]);
		$this->assertSame(2, $data['total']);
		$this->assertSame(2, $data['results_count']);

	}//end testAPlainListAnswerIsCountedAsItsOwnTotal()

	public function testAZeroLimitKeepsOnePage(): void {
		[, $data] = $this->page(['_limit' => '0'], ['results' => [], 'total' => 9]);
		$this->assertSame(1, $data['pages']);
		$this->assertSame(1, $data['page']);

	}//end testAZeroLimitKeepsOnePage()

	/**
	 * A failing lookup answers 500 with the reason in the error.
	 *
	 * @spec openspec/specs/job-scheduling/spec.md#scenario-exception-path-returns-500-with-localised-error
	 *
	 * @return void
	 */
	public function testAFailureIsAServerErrorWithTheReason(): void {
		[$status, $data] = $this->page([], new RuntimeException('db down'));
		$this->assertSame(500, $status);
		$this->assertSame(['error' => 'Failed to retrieve logs: db down'], $data);

	}//end testAFailureIsAServerErrorWithTheReason()
}//end class

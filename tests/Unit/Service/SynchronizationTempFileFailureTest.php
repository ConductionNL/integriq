<?php

/**
 * SynchronizationService when no temporary file can be made for a download.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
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

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Synchronization\FileFetchRequest;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * The JSONL bulk download fails its batch, a raw file download falls back to the buffered path.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(FileFetchRequest::class)]
final class SynchronizationTempFileFailureTest extends TestCase {

	/**
	 * The service, built without its constructor.
	 *
	 * @var SynchronizationService
	 */
	private SynchronizationService $service;

	/**
	 * The error lines logged, as [message, context].
	 *
	 * @var list<array{0: string, 1: array}>
	 */
	private array $errors = [];

	/**
	 * A service with a recording logger; tempnam fails for every prefix.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->service = (new ReflectionClass(SynchronizationService::class))->newInstanceWithoutConstructor();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(
			function (string $message, array $context = []): void {
				$this->errors[] = [$message, $context];
			}
		);
		(function (LoggerInterface $logger): void {
			$this->logger = $logger;
		})->call($this->service, $logger);

		FunctionShadow::override('tempnam', static fn (): bool => false);
	}//end setUp()

	/**
	 * Drop the tempnam override.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		FunctionShadow::reset();
	}//end tearDown()

	/**
	 * Without a temp file nothing is downloaded: the batch fails on its page, keeping the stored version.
	 *
	 * @return void
	 */
	public function testAJsonLinesDownloadWithoutATempFileFailsItsBatch(): void {
		$batch = (new ReflectionMethod(SynchronizationService::class, 'fetchJsonLinesBatch'))->invoke(
			$this->service,
			['location' => 'https://bulk.example'],
			'/dump.jsonl.gz',
			[],
			['sourceConfig' => [], 'currentPageVersion' => 'v7'],
			3,
			false
		);

		self::assertSame(
			[
				'objects' => [],
				'complete' => false,
				'failureReason' => 'page_fetch_failed',
				'pagesFetched' => 1,
				'resumePage' => 3,
				'sourceVersion' => 'v7',
			],
			$batch
		);
		self::assertSame(
			[['SynchronizationService: no temporary file for a JSONL download from {endpoint}.', ['endpoint' => '/dump.jsonl.gz']]],
			$this->errors
		);
	}//end testAJsonLinesDownloadWithoutATempFileFailsItsBatch()

	/**
	 * A raw file download that cannot get a temp file is fetched buffered instead of streamed.
	 *
	 * @return void
	 */
	public function testARawFileDownloadWithoutATempFileIsBuffered(): void {
		$request = new FileFetchRequest(
			source: ['location' => 'https://files.example'],
			config: ['sourceConfiguration' => []],
			endpoint: 'https://files.example/docs/a.pdf',
			objectId: null,
			ruleId: 1
		);

		$prepared = (new ReflectionMethod(SynchronizationService::class, 'prepareFileFetch'))->invoke($this->service, $request, 'https://files.example/docs/a.pdf');

		self::assertFalse($prepared['useSink']);
		self::assertNull($prepared['sinkPath']);
		self::assertSame('/docs/a.pdf', $prepared['endpoint']);
	}//end testARawFileDownloadWithoutATempFileIsBuffered()
}//end class

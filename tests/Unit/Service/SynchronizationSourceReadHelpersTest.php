<?php

/**
 * SynchronizationService: the edge cases of the source-read helpers.
 *
 * Rate-limit reset parsing, the GitHub `Link` header, zip detection, HTML
 * extraction, RFC 5987 filenames, the Forms and Tables sources, the raw source
 * read, outcome write-back, attachment cleanup, fetch concurrency and the
 * timing statistics. Each case here is a branch the run-level tests do not take.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Exception\FormsFeatureDisabledException;
use OCA\Integriq\Exception\TablesFeatureDisabledException;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Forms\FormsSyncAdapter;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\Synchronization\BrokerSigningGuard;
use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\Synchronization\OutcomeWriteBack;
use OCA\Integriq\Service\Synchronization\SourcePage;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Tables\TablesSyncAdapter;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Edge cases of the source-read helpers.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(OutcomeWriteBack::class)]
#[UsesClass(SourcePage::class)]
class SynchronizationSourceReadHelpersTest extends TestCase {

	/**
	 * The OpenRegister object service double.
	 *
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * Services the container hands out, keyed by id.
	 *
	 * @var array<string, mixed>
	 */
	private array $containerServices = [];

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->logger = $this->createMock(LoggerInterface::class);

	}//end setUp()

	/**
	 * A service, optionally with the Tables and Forms adapters.
	 *
	 * @param TablesSyncAdapter|null $tables The Tables adapter.
	 * @param FormsSyncAdapter|null  $forms  The Forms adapter.
	 *
	 * @return SynchronizationService
	 */
	private function service(?TablesSyncAdapter $tables = null, ?FormsSyncAdapter $forms = null): SynchronizationService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => ($this->containerServices[$id] ?? null)
		);
		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		return new SynchronizationService(
			$callService,
			$this->createMock(MappingService::class),
			$container,
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
			$tables,
			$forms
		);

	}//end service()

	/**
	 * Call a private method.
	 *
	 * @param SynchronizationService $service The service.
	 * @param string                 $method  The method.
	 * @param array                  $args    The arguments.
	 *
	 * @return mixed
	 */
	private function call(SynchronizationService $service, string $method, array $args): mixed {
		$reflection = new ReflectionMethod(SynchronizationService::class, $method);
		$reflection->setAccessible(true);

		return $reflection->invokeArgs($service, $args);

	}//end call()

	/**
	 * The reset header wins; Retry-After is seconds or an HTTP date; anything else is null.
	 *
	 * @return void
	 */
	public function testRateLimitResetAt(): void {
		$service = $this->service();

		$this->assertSame(1700000000, $this->call($service, 'rateLimitResetAt', [' 1700000000 ', '30']));
		$this->assertNull($this->call($service, 'rateLimitResetAt', [null, null]));

		$before = time();
		$inThirty = $this->call($service, 'rateLimitResetAt', ['soon', '30']);
		$this->assertGreaterThanOrEqual($before + 30, $inThirty);
		$this->assertLessThanOrEqual(time() + 30, $inThirty);

		$this->assertSame(
			strtotime('Wed, 21 Oct 2026 07:28:00 GMT'),
			$this->call($service, 'rateLimitResetAt', [null, 'Wed, 21 Oct 2026 07:28:00 GMT'])
		);
		$this->assertNull($this->call($service, 'rateLimitResetAt', [null, 'not a date at all']));

	}//end testRateLimitResetAt()

	/**
	 * Link headers without a usable `last` page are null.
	 *
	 * @return array<string, array{0: array, 1: int|null}>
	 */
	public static function linkHeaders(): array {
		return [
			'no link header' => [['Content-Type' => ['application/json']], null],
			'empty link header' => [['link' => ''], null],
			'only next' => [['Link' => '<https://api.example.test/x?page=2>; rel="next"'], null],
			'last page zero' => [['LINK' => ['<https://api.example.test/x?page=0>; rel="last"']], null],
			'last page four' => [['Link' => ['<https://api.example.test/x?page=2>; rel="next"', '<https://api.example.test/x?per_page=5&page=4>; rel="last"']], 4],
		];

	}//end linkHeaders()

	/**
	 * The last page read from a Link header.
	 *
	 * @param array    $headers  The headers.
	 * @param int|null $expected The last page.
	 *
	 * @return void
	 */
	#[DataProvider('linkHeaders')]
	public function testParseLastPageFromLinkHeader(array $headers, ?int $expected): void {
		$this->assertSame($expected, $this->call($this->service(), 'parseLastPageFromLinkHeader', [$headers]));

	}//end testParseLastPageFromLinkHeader()

	/**
	 * A non-string body is never a zip; `decompress: zip` always is.
	 *
	 * @return void
	 */
	public function testZipDetection(): void {
		$service = $this->service();

		$decoded = new SourcePage(source: [], endpoint: '/x.zip');
		$decoded->body = ['already' => 'decoded'];
		$this->assertFalse($this->call($service, 'isZipPayload', [$decoded]));

		$declared = new SourcePage(source: ['configuration' => ['decompress' => 'ZIP']], endpoint: '/feed');
		$declared->body = 'plain text, not a zip';
		$this->assertTrue($this->call($service, 'isZipPayload', [$declared]));

		$plain = new SourcePage(source: [], endpoint: '/feed');
		$plain->body = 'plain text, not a zip';
		$this->assertFalse($this->call($service, 'isZipPayload', [$plain]));

	}//end testZipDetection()

	/**
	 * HTML extraction: no selector, non-array fields, invalid selectors and missing nodes.
	 *
	 * @return void
	 */
	public function testHtmlExtractionEdgeCases(): void {
		$service = $this->service();
		$html = '<html><body><div class="item"><a href="/one">One</a></div><div class="item"><span>Two</span></div></body></html>';

		$this->assertSame([], $this->call($service, 'parseHtmlResponse', [$html, []]));
		$this->assertSame([[], []], $this->call($service, 'parseHtmlResponse', [$html, ['htmlSelector' => '.item', 'htmlFields' => 'title']]));

		$records = $this->call(
			$service,
			'parseHtmlResponse',
			[$html, ['htmlSelector' => '.item', 'htmlFields' => ['link' => 'a@href', 'text' => 'a', 'broken' => '[[[', 'missing' => 'em']]]
		);
		$this->assertSame(
			[
				['link' => '/one', 'text' => 'One', 'broken' => null, 'missing' => null],
				['link' => null, 'text' => null, 'broken' => null, 'missing' => null],
			],
			$records
		);

	}//end testHtmlExtractionEdgeCases()

	/**
	 * An invalid container selector yields nothing and a warning.
	 *
	 * @return void
	 */
	public function testInvalidHtmlSelectorIsLogged(): void {
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('invalid htmlSelector'),
			$this->callback(fn (array $context): bool => $context['selector'] === '[[[')
		);

		$this->assertSame([], $this->call($this->service(), 'parseHtmlResponse', ['<p>x</p>', ['htmlSelector' => '[[[']]));

	}//end testInvalidHtmlSelectorIsLogged()

	/**
	 * A malformed RFC 5987 value is ignored, with an info log.
	 *
	 * @return void
	 */
	public function testMalformedExtendedFilenameIsIgnored(): void {
		$this->logger->expects($this->once())->method('info')->with(
			$this->stringContains('malformed Content-Disposition filename*'),
			['extValueLength' => 8]
		);

		$this->assertNull($this->call($this->service(), 'decodeRfc5987ExtendedValue', ['UTF-8x.p']));

	}//end testMalformedExtendedFilenameIsIgnored()

	/**
	 * Without the Forms adapter a form source is refused.
	 *
	 * @return void
	 */
	public function testFormSourceWithoutAdapterIsRefused(): void {
		$this->expectException(FormsFeatureDisabledException::class);

		$this->service()->getAllObjectsFromForm(['sourceConfig' => ['formId' => 1]]);

	}//end testFormSourceWithoutAdapterIsRefused()

	/**
	 * A form source without a form id is refused.
	 *
	 * @return void
	 */
	public function testFormSourceWithoutFormIdIsRefused(): void {
		$forms = $this->createMock(FormsSyncAdapter::class);
		$forms->expects($this->once())->method('assertEnabled');
		$forms->expects($this->never())->method('fetchAllSubmissions');

		$this->expectExceptionMessage('nextcloud-form source is missing a required sourceConfig.formId');

		$this->service(null, $forms)->getAllObjectsFromForm(['sourceConfig' => []]);

	}//end testFormSourceWithoutFormIdIsRefused()

	/**
	 * A form source, dispatched by source type, hands every submission the
	 * Forms adapter returned to the run unchanged, as the api branch does.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-source-fetch-dispatches-to-the-forms-adapter
	 */
	public function testFormSourceDispatchesToTheFormsAdapter(): void {
		$source = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'forms'], 'src-forms');
		$this->orObjectService->method('find')->willReturn($source);
		$submissions = [['id' => 1, 'answers' => ['naam' => 'Anja']], ['id' => 2, 'answers' => ['naam' => 'Bram']]];
		$forms = $this->createMock(FormsSyncAdapter::class);
		$forms->expects($this->once())->method('assertEnabled');
		$forms->expects($this->once())->method('fetchAllSubmissions')->with($source, 12)->willReturn($submissions);

		$objects = $this->service(null, $forms)->getAllObjectsFromSource(
			['sourceType' => 'nextcloud-form', 'sourceId' => 'src-forms', 'sourceConfig' => ['formId' => '12']]
		);

		$this->assertSame($submissions, $objects);

	}//end testFormSourceDispatchesToTheFormsAdapter()

	/**
	 * A test run of a form source, dispatched by source type, returns only the first submission.
	 *
	 * @return void
	 */
	public function testFormSourceTestRunReturnsOneSubmission(): void {
		$source = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'forms'], 'src-forms');
		$this->orObjectService->method('find')->willReturn($source);
		$forms = $this->createMock(FormsSyncAdapter::class);
		$forms->expects($this->once())->method('fetchAllSubmissions')->with($source, 12)
			->willReturn([['id' => 1], ['id' => 2]]);

		$objects = $this->service(null, $forms)->getAllObjectsFromSource(
			['sourceType' => 'nextcloud-form', 'sourceId' => 'src-forms', 'sourceConfig' => ['formId' => '12']],
			true
		);

		$this->assertSame([['id' => 1]], $objects);

	}//end testFormSourceTestRunReturnsOneSubmission()

	/**
	 * Without the Tables adapter a table source is refused.
	 *
	 * @return void
	 */
	public function testTableSourceWithoutAdapterIsRefused(): void {
		$this->expectException(TablesFeatureDisabledException::class);

		$this->service()->getAllObjectsFromTable(['sourceConfig' => ['tableId' => 1]]);

	}//end testTableSourceWithoutAdapterIsRefused()

	/**
	 * A table source reads its view, and a test run keeps only the first row.
	 *
	 * @return void
	 */
	public function testTableSourceReadsTheViewAndTestRunKeepsOneRow(): void {
		$source = ObjectServiceMockBuilder::objectEntity($this, ['name' => 'tables'], 'src-tab');
		$this->orObjectService->method('find')->willReturn($source);
		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->expects($this->once())->method('fetchAllRows')->with($source, 3, 9)
			->willReturn([['id' => 'r1'], ['id' => 'r2']]);

		$rows = $this->service($tables)->getAllObjectsFromTable(
			['sourceId' => 'src-tab', 'sourceConfig' => ['tableId' => 3, 'viewId' => '9']],
			true
		);

		$this->assertSame([['id' => 'r1']], $rows);

	}//end testTableSourceReadsTheViewAndTestRunKeepsOneRow()

	/**
	 * A register/schema source is not fetched: it is pushed out elsewhere. The
	 * empty list is no basis for deletion, so the fetch is incomplete (#1051).
	 *
	 * @return void
	 */
	public function testRegisterSchemaSourceFetchesNothing(): void {
		$this->orObjectService->expects($this->never())->method('find');
		$fetchInfo = null;

		$objects = $this->service()->getAllObjectsFromSource(['sourceType' => 'register/schema'], false, [], $fetchInfo);

		$this->assertSame([], $objects);
		$this->assertFalse($fetchInfo['complete']);
		$this->assertSame('no_fetch_for_source_type:register/schema', $fetchInfo['failureReason']);

	}//end testRegisterSchemaSourceFetchesNothing()

	/**
	 * A source type the switch does not know matches no case: nothing is
	 * looked up, no adapter is asked, and an empty list comes back.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-an-unrecognised-source-type-remains-a-silent-no-op-unchanged
	 *
	 * @return void
	 */
	public function testAnUnrecognisedSourceTypeIsASilentNoOp(): void {
		$this->orObjectService->expects($this->never())->method('find');
		$forms = $this->createMock(FormsSyncAdapter::class);
		$forms->expects($this->never())->method($this->anything());
		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->expects($this->never())->method($this->anything());
		$fetchInfo = null;

		$objects = $this->service($tables, $forms)->getAllObjectsFromSource(
			['sourceType' => 'some-future-type', 'sourceId' => 'src-1', 'sourceConfig' => ['formId' => '12', 'tableId' => 3]],
			false,
			[],
			$fetchInfo
		);

		$this->assertSame([], $objects);
		$this->assertFalse($fetchInfo['complete'], 'An unknown type read nothing, so it is no basis for deletion');
		$this->assertSame('no_fetch_for_source_type:some-future-type', $fetchInfo['failureReason']);

	}//end testAnUnrecognisedSourceTypeIsASilentNoOp()

	/**
	 * A raw source read that fails falls back to the rendered source, with a warning.
	 *
	 * @return void
	 */
	public function testRawSourceReadFallsBackToTheRenderedSource(): void {
		$calls = 0;
		$this->orObjectService->method('find')->willReturnCallback(
			function (...$args) use (&$calls) {
				$calls++;
				if ($calls === 1) {
					throw new RuntimeException('render=false refused');
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://rendered.example.test'], 'src-1');
			}
		);
		$this->logger->expects($this->once())->method('warning')->with(
			'Raw source read failed; using the rendered source.',
			['sourceId' => 'src-1', 'exception' => 'render=false refused']
		);

		$source = $this->call($this->service(), 'rawSourceObject', [['id' => 'sync-1'], 'src-1']);

		$this->assertSame('https://rendered.example.test', $source['location']);
		$this->assertSame(2, $calls);

	}//end testRawSourceReadFallsBackToTheRenderedSource()

	/**
	 * A write-back that cannot be saved is logged, not thrown.
	 *
	 * @return void
	 */
	public function testOutcomeWriteBackFailureIsLogged(): void {
		$this->orObjectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['title' => 't'], 'origin-1'));
		$this->orObjectService->expects($this->once())->method('saveObject')
			->with($this->callback(fn ($object): bool => $object === ['title' => 't', 'processingStatus' => 'done']))
			->willThrowException(new RuntimeException('locked'));
		$this->logger->expects($this->once())->method('warning')->with(
			'Could not write the push outcome back onto object origin-1 for synchronization push-1: locked'
		);

		$this->call(
			$this->service(),
			'writeOutcomeBack',
			[
				['id' => 'push-1', 'sourceType' => 'register/schema', 'sourceId' => 'reg/schema', 'writeBack' => ['onSuccess' => ['processingStatus' => 'done']]],
				['originId' => 'origin-1'],
				'onSuccess',
				[],
			]
		);

	}//end testOutcomeWriteBackFailureIsLogged()

	/**
	 * A file.
	 *
	 * @param string $name The name.
	 *
	 * @return File
	 */
	private function file(string $name): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);

		return $file;

	}//end file()

	/**
	 * Files no attachment names are deleted; a failing delete is logged and not counted.
	 *
	 * @return void
	 */
	public function testAttachmentCleanupDeletesOnlyUnnamedFiles(): void {
		$object = ObjectServiceMockBuilder::objectEntity($this, [], 'obj-1');
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('find')->willReturn($object);
		$keep = $this->file('keep.pdf');
		$orphan = $this->file('orphan.pdf');
		$stuck = $this->file('stuck.pdf');
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFiles')->with($object)->willReturn([$keep, $orphan, $stuck]);
		$fileService->expects($this->exactly(2))->method('deleteFile')->willReturnCallback(
			function ($file) use ($stuck) {
				if ($file === $stuck) {
					throw new Exception('permission denied');
				}

				return true;
			}
		);
		$this->containerServices['OCA\OpenRegister\Service\ObjectService'] = $objectService;
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $fileService;
		$this->logger->expects($this->once())->method('error')->with($this->stringContains('FAILED to delete orphaned file stuck.pdf: permission denied'));

		$deleted = $this->service()->cleanupFilesFromAttachments(
			'obj-1',
			[['filename' => 'keep.pdf', 'label' => 'a'], ['filename' => 'keep.pdf', 'label' => 'b'], ['filename' => ''], ['label' => 'no file']]
		);

		$this->assertSame(1, $deleted);

	}//end testAttachmentCleanupDeletesOnlyUnnamedFiles()

	/**
	 * An object that does not exist yet has nothing to clean up.
	 *
	 * @return void
	 */
	public function testAttachmentCleanupOfAnUnsavedObjectIsZero(): void {
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('find')->willThrowException(new DoesNotExistException('not yet'));
		$this->containerServices['OCA\OpenRegister\Service\ObjectService'] = $objectService;

		$this->assertSame(0, $this->service()->cleanupFilesFromAttachments('obj-new', []));

	}//end testAttachmentCleanupOfAnUnsavedObjectIsZero()

	/**
	 * A failure listing the files is logged as critical and nothing is deleted.
	 *
	 * @return void
	 */
	public function testAttachmentCleanupFailureIsCritical(): void {
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('find')->willReturn(ObjectServiceMockBuilder::objectEntity($this, [], 'obj-2'));
		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFiles')->willThrowException(new Exception('storage offline'));
		$this->containerServices['OCA\OpenRegister\Service\ObjectService'] = $objectService;
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $fileService;
		$this->logger->expects($this->once())->method('critical')->with($this->stringContains('FATAL ERROR during file cleanup for object obj-2: storage offline'));

		$this->assertSame(0, $this->service()->cleanupFilesFromAttachments('obj-2', [['filename' => 'a.pdf']]));

	}//end testAttachmentCleanupFailureIsCritical()

	/**
	 * Fetch concurrency: a non-array configuration takes the defaults, and a value below one is one.
	 *
	 * @return void
	 */
	public function testFetchConcurrencyBounds(): void {
		$service = $this->service();

		$defaults = $this->call($service, 'resolveFetchConcurrency', [['configuration' => 'not-an-array']]);
		$this->assertSame(5, $defaults['concurrency']);

		$floored = $this->call($service, 'resolveFetchConcurrency', [['configuration' => ['maxConcurrentFetches' => -3]]]);
		$this->assertSame(1, $floored['concurrency']);

		$zero = $this->call($service, 'resolveFetchConcurrency', [['configuration' => ['maxConcurrentFetches' => 0]]]);
		$this->assertSame(1, $zero['concurrency']);

	}//end testFetchConcurrencyBounds()

	/**
	 * The timing statistics of an empty or zero-length run are zero.
	 *
	 * @return void
	 */
	public function testTimingStatisticsOfAnEmptyRun(): void {
		$service = $this->service();

		$this->assertSame(0.0, $this->call($service, 'calculateMedian', [[]]));
		$this->assertSame(0.0, $this->call($service, 'calculateEfficiencyRatio', [[]]));
		$this->assertSame(0.0, $this->call($service, 'calculateEfficiencyRatio', [['fetch' => ['duration_ms' => 0.0], 'process_objects' => ['duration_ms' => 0.0]]]));
		$this->assertSame(0.25, $this->call($service, 'calculateEfficiencyRatio', [['fetch' => ['duration_ms' => 30.0], 'process_objects' => ['duration_ms' => 10.0]]]));

	}//end testTimingStatisticsOfAnEmptyRun()
	/**
	 * A single object read: an explicit source wins, the source's location is stripped
	 * and the configured headers and query go along.
	 *
	 * @return void
	 */
	public function testObjectFromSourceUsesTheGivenSourceAndStripsItsLocation(): void {
		$found = [];
		$this->orObjectService->method('find')->willReturnCallback(
			function (...$args) use (&$found) {
				$found[] = (string)($args['id'] ?? $args[0]);
				return ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://api.example.test'], 'src-explicit');
			}
		);
		$callLog = ObjectServiceMockBuilder::objectEntity($this, ['response' => ['body' => '{"id":1,"name":"one"}']], 'log-1');
		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);
		$callService->expects($this->once())->method('call')->with(
			$this->anything(),
			'/items/1',
			'GET',
			['headers' => ['Accept' => 'application/json'], 'query' => ['expand' => 'all']],
			false,
			true,
			false,
			true
		)->willReturn($callLog);

		$service = new SynchronizationService(
			$callService,
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class)
		);

		$object = $service->getObjectFromSource(
			['sourceId' => 'src-default', 'sourceConfig' => ['headers' => ['Accept' => 'application/json'], 'query' => ['expand' => 'all']]],
			'https://api.example.test/items/1',
			'src-explicit'
		);

		$this->assertSame(['id' => 1, 'name' => 'one'], $object);
		$this->assertSame('src-explicit', $found[0]);

	}//end testObjectFromSourceUsesTheGivenSourceAndStripsItsLocation()

	/**
	 * A synchronization without a source id, or with a source that does not resolve, has no source.
	 *
	 * @return void
	 */
	public function testMissingSourceDoesNotExist(): void {
		$this->orObjectService->method('find')->willReturn(null);
		$service = $this->service();

		foreach ([null, 'src-gone'] as $sourceId) {
			try {
				$this->call($service, 'findSynchronizationSource', [['id' => 's'], $sourceId]);
				$this->fail('A missing source resolved.');
			} catch (DoesNotExistException $exception) {
				$this->assertSame('The source you are looking for does not exist', $exception->getMessage());
			}
		}

	}//end testMissingSourceDoesNotExist()

	/**
	 * A signing requirement without the signing guard cancels the run.
	 *
	 * @return void
	 */
	public function testSigningRequirementWithoutGuardCancels(): void {
		$refusal = $this->call($this->service(), 'signingRefusal', [[BrokerSigningGuard::KEY => true]]);

		$this->assertStringStartsWith('Canceled: this synchronization needs the credential broker to sign', $refusal);

	}//end testSigningRequirementWithoutGuardCancels()

	/**
	 * With `resultsPosition: _object` a single object becomes a one-item list.
	 *
	 * @return void
	 */
	public function testSingleObjectResultBecomesAList(): void {
		$run = new ExternSyncRun();
		$run->sourceConfig = ['resultsPosition' => '_object'];
		$run->objectList = ['id' => 1, 'name' => 'only'];

		$this->call($this->service(), 'prepareExternObjectList', [$run]);

		$this->assertSame([['id' => 1, 'name' => 'only']], $run->objectList);
		$this->assertSame(1, $run->result['objects']['found']);
		$this->assertSame(1, $run->result['timing']['stages']['object_preparation']['final_object_count']);

	}//end testSingleObjectResultBecomesAList()

	/**
	 * A zero retention never expires; an empty list of condition groups holds.
	 *
	 * @return void
	 */
	public function testZeroRetentionAndEmptyConditionGroups(): void {
		$service = $this->service();

		$this->assertNull($this->call($service, 'calculateExpires', [3600, 0]));
		$this->assertTrue($this->call($service, 'conditionsHold', [[['==' => [1, 1]], ['==' => [2, 2]]], []]));
		$this->assertFalse($this->call($service, 'conditionsHold', [[['==' => [1, 1]], ['==' => [1, 2]]], []]));
		$this->assertNull($this->call($service, 'internOriginId', ['not-an-array']));

	}//end testZeroRetentionAndEmptyConditionGroups()
}//end class

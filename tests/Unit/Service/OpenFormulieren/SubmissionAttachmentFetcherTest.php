<?php

/**
 * Tests for SubmissionAttachmentFetcher.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OpenFormulieren
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-08-open-formulieren-attachments-onto-the-case/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\Service\OpenFormulieren\SubmissionAttachmentFetcher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\UploadMalwareCheckInterface;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Files\File;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Each attachment onto the created object, one failure isolated, no second copy.
 */
#[CoversClass(SubmissionAttachmentFetcher::class)]
class SubmissionAttachmentFetcherTest extends TestCase {

	/**
	 * The files added: name, content, tags and the object they went onto.
	 *
	 * @var list<array{name: string, content: mixed, tags: array, object: mixed}>
	 */
	private array $added = [];

	/**
	 * The URLs downloaded.
	 *
	 * @var list<string>
	 */
	private array $downloaded = [];

	/**
	 * File names the malware check scanned.
	 *
	 * @var list<string>
	 */
	private array $scanned = [];

	/**
	 * Verdicts recorded per stored file id.
	 *
	 * @var array<int, string>
	 */
	private array $recorded = [];

	/**
	 * The fetcher over these downloads and these files already on the object.
	 *
	 * @param array<string, array{0: int, 1: string}> $answers     URL => [status, body].
	 * @param list<string>                            $present     File names the object already has.
	 * @param bool                                    $withService False when OpenRegister has no FileService.
	 * @param string                                  $scan        The malware check's verdict.
	 * @param LoggerInterface|null                    $logger      The logger, a null logger when none is given.
	 *
	 * @return SubmissionAttachmentFetcher
	 */
	private function fetcher(array $answers, array $present = [], bool $withService = true, string $scan = 'clean', ?LoggerInterface $logger = null): SubmissionAttachmentFetcher {
		$case = new ObjectEntity();
		$case->setUuid('case-1');
		$objects = $this->getMockBuilder(className: ObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn($case);
		$objects->expects($this->never())->method('saveObject');
		$objects->expects($this->never())->method('deleteObject');

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		if ($withService === true) {
			$container->method('get')->willReturnMap(
				[
					[FileService::class, $this->fileService(present: $present)],
					[UploadMalwareCheckInterface::class, $this->scanner(scan: $scan)],
				]
			);
		} else {
			$container->method('get')->willThrowException(new RuntimeException(message: 'no such service'));
		}

		return new SubmissionAttachmentFetcher(
			objectService: $objects,
			clientService: $this->clients(answers: $answers),
			container: $container,
			logger: ($logger ?? new NullLogger())
		);
	}//end fetcher()

	/**
	 * An HTTP client service answering these URLs; any other URL is refused.
	 *
	 * @param array<string, array{0: int, 1: string}> $answers URL => [status, body].
	 *
	 * @return IClientService
	 */
	private function clients(array $answers): IClientService {
		$client = $this->createMock(originalClassName: IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $url, array $options) use ($answers): IResponse {
				$this->downloaded[] = $url;
				$this->assertSame(expected: ['https'], actual: $options['allow_redirects']['protocols']);
				if (isset($answers[$url]) === false) {
					throw new RuntimeException(message: 'Connection refused');
				}

				$response = $this->createMock(originalClassName: IResponse::class);
				$response->method('getStatusCode')->willReturn($answers[$url][0]);
				$response->method('getHeader')->willReturn((string)($answers[$url][2] ?? ''));
				$response->method('getBody')->willReturn($answers[$url][1]);

				return $response;
			}
		);
		$clients = $this->createMock(originalClassName: IClientService::class);
		$clients->method('newClient')->willReturn($client);

		return $clients;
	}//end clients()

	/**
	 * A malware check: `clean` passes, `infected` refuses, `absent` is not a check at all.
	 *
	 * @param string $scan The scan's behaviour.
	 *
	 * @return mixed The check, or a non-check object for `absent`.
	 */
	private function scanner(string $scan): mixed {
		if ($scan === 'absent') {
			return new \stdClass();
		}

		$scanner = $this->createMock(originalClassName: UploadMalwareCheckInterface::class);
		$scanner->method('scanBytes')->willReturnCallback(
			function (string $fileName, string $bytes) use ($scan): array {
				$this->scanned[] = $fileName;
				if ($scan === 'infected' || $bytes === 'EICAR') {
					throw new RuntimeException(message: 'The file "' . $fileName . '" is infected.');
				}

				return ['verdict' => 'clean', 'engine' => 'test', 'scannedAt' => '2026-12-08T11:00:00Z', 'members' => 0];
			}
		);
		$scanner->method('record')->willReturnCallback(
			function (int $fileId, array $verdict): bool {
				$this->recorded[$fileId] = $verdict['verdict'];
				return true;
			}
		);

		return $scanner;
	}//end scanner()

	/**
	 * A FileService whose object has these files and records each one added.
	 *
	 * @param list<string> $present File names the object already has.
	 *
	 * @return FileService
	 */
	private function fileService(array $present): FileService {
		$fileService = $this->getMockBuilder(className: FileService::class)->disableOriginalConstructor()->getMock();
		$nodes = [];
		foreach ($present as $name) {
			$node = $this->createMock(originalClassName: File::class);
			$node->method('getName')->willReturn($name);
			$nodes[] = $node;
		}

		$fileService->method('getFiles')->willReturn($nodes);
		$fileService->method('addFile')->willReturnCallback(
			function (FileTarget $target, FileUpload $upload): File {
				$this->added[] = ['name' => $upload->fileName, 'content' => $upload->content, 'tags' => $upload->tags, 'object' => $target->object];
				$file = $this->createMock(originalClassName: File::class);
				$file->method('getId')->willReturn(100 + count($this->added));
				return $file;
			}
		);

		return $fileService;
	}//end fileService()

	/**
	 * A stored attachment is a file on the created object, tagged; an
	 * unreachable one is recorded failed and the next is still stored.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-attachment-that-cannot-be-fetched-does-not-stop-the-others
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-the-attachments-are-stored-on-the-created-case-after-the-answer
	 *
	 * @return void
	 */
	public function testAFailedAttachmentDoesNotStopTheOthers(): void {
		$fetcher = $this->fetcher(
			answers: [
				'https://of.example.nl/files/1' => [200, 'JPEGBYTES'],
				'https://of.example.nl/files/3' => [200, 'PDFBYTES'],
			]
		);

		$outcomes = $fetcher->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [
				['key' => 'foto', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg'],
				['key' => 'kapot', 'url' => 'https://of.example.nl/files/2', 'filename' => 'kapot.pdf'],
				['key' => 'plan', 'url' => 'https://of.example.nl/files/3', 'filename' => 'plan.pdf'],
			]
		);

		$this->assertSame(expected: ['stored', 'failed', 'stored'], actual: array_column($outcomes, 'status'));
		$this->assertSame(expected: [101, 102], actual: array_values(array_filter(array_column($outcomes, 'fileId'))));
		$this->assertSame(expected: 'Connection refused', actual: $outcomes[1]['error']);
		$this->assertSame(expected: ['foto.jpg', 'plan.pdf'], actual: array_column($this->added, 'name'));
		$this->assertSame(expected: 'JPEGBYTES', actual: $this->added[0]['content']);
		$this->assertSame(expected: [SubmissionAttachmentFetcher::TAG], actual: $this->added[0]['tags']);
		$this->assertSame(expected: 'case-1', actual: $this->added[0]['object']->getUuid());
	}//end testAFailedAttachmentDoesNotStopTheOthers()

	/**
	 * A submission whose only attachment is unreachable: the job stores nothing,
	 * leaves the created case as it was (no object write or delete), records the
	 * attachment `failed` with the transport's reason, and logs that outcome.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-attachment-that-cannot-be-fetched-does-not-fail-the-submission
	 *
	 * @return void
	 */
	public function testAnUnreachableOnlyAttachmentIsLoggedFailedAndLeavesTheCase(): void {
		$logged = [];
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$capture = static function (string $message, array $context = []) use (&$logged): void {
			$logged[] = $message . ' ' . json_encode($context);
		};
		$logger->method('warning')->willReturnCallback($capture);
		$logger->method('info')->willReturnCallback($capture);

		$outcomes = $this->fetcher(answers: [], logger: $logger)->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'foto', 'url' => 'https://unreachable.of.example.nl/files/1', 'filename' => 'foto.jpg']]
		);

		$this->assertSame(expected: ['failed'], actual: array_column($outcomes, 'status'));
		$this->assertSame(expected: 'Connection refused', actual: $outcomes[0]['error']);
		$this->assertSame(expected: [], actual: $this->added, message: 'nothing is written onto the case');
		$this->assertCount(expectedCount: 2, haystack: $logged);
		$this->assertStringContainsString(needle: 'attachment not stored', haystack: $logged[0]);
		$this->assertStringContainsString(needle: 'unreachable.of.example.nl', haystack: $logged[0]);
		$this->assertStringContainsString(needle: '{"failed":1}', haystack: $logged[1]);
	}//end testAnUnreachableOnlyAttachmentIsLoggedFailedAndLeavesTheCase()

	/**
	 * A non-2xx answer is a failure with the status, not an empty file.
	 *
	 * @return void
	 */
	public function testANon2xxAnswerIsRecordedFailed(): void {
		$outcomes = $this->fetcher(answers: ['https://of.example.nl/gone' => [404, 'nope']])->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'a', 'url' => 'https://of.example.nl/gone', 'filename' => 'a.txt']]
		);

		$this->assertSame(expected: 'failed', actual: $outcomes[0]['status']);
		$this->assertStringContainsString(needle: '404', haystack: $outcomes[0]['error']);
		$this->assertSame(expected: [], actual: $this->added);
	}//end testANon2xxAnswerIsRecordedFailed()

	/**
	 * A redelivered submission adds no second copy: a file the object has is skipped.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-a-redelivered-submission-adds-no-second-copy
	 *
	 * @return void
	 */
	public function testAFileTheObjectAlreadyHasIsSkipped(): void {
		$outcomes = $this->fetcher(answers: ['https://of.example.nl/files/1' => [200, 'x']], present: ['foto.jpg'])->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'foto', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg']]
		);

		$this->assertSame(expected: 'skipped', actual: $outcomes[0]['status']);
		$this->assertSame(expected: [], actual: $this->downloaded);
		$this->assertSame(expected: [], actual: $this->added);
	}//end testAFileTheObjectAlreadyHasIsSkipped()

	/**
	 * Only https is fetched, never with credentials in the URL, and nothing without a URL.
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-only-https-attachment-urls-are-fetched
	 *
	 * @return void
	 */
	public function testOnlyPlainHttpsUrlsAreFetched(): void {
		$outcomes = $this->fetcher(answers: [])->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [
				['key' => 'a', 'url' => 'http://of.example.nl/a', 'filename' => 'a'],
				['key' => 'b', 'url' => 'file:///etc/passwd', 'filename' => 'b'],
				['key' => 'c', 'url' => 'https://user:pw@of.example.nl/c', 'filename' => 'c'],
				['key' => 'd', 'filename' => 'd'],
			]
		);

		$this->assertSame(expected: ['failed', 'failed', 'failed', 'failed'], actual: array_column($outcomes, 'status'));
		$this->assertSame(expected: [], actual: $this->downloaded);
		$this->assertNull(actual: SubmissionAttachmentFetcher::refusalOf(url: 'https://of.example.nl/files/1?token=x'));
	}//end testOnlyPlainHttpsUrlsAreFetched()

	/**
	 * A file name is never a path: the base name is kept, a missing one is derived from the key.
	 *
	 * @return void
	 */
	public function testTheFileNameIsSafe(): void {
		$this->assertSame(
			expected: ['key' => 'k', 'filename' => 'passwd'],
			actual: SubmissionAttachmentFetcher::entryOf(ref: ['key' => 'k', 'filename' => '../../etc/passwd'], index: 0)
		);
		$this->assertSame(
			expected: ['key' => 'k', 'filename' => 'x.pdf'],
			actual: SubmissionAttachmentFetcher::entryOf(ref: ['key' => 'k', 'filename' => 'C:\\temp\\x.pdf'], index: 0)
		);
		$this->assertSame(
			expected: ['key' => 'bijlage', 'filename' => 'bijlage-2'],
			actual: SubmissionAttachmentFetcher::entryOf(ref: ['key' => 'bijlage', 'filename' => '..'], index: 1)
		);
		$this->assertSame(
			expected: ['key' => '', 'filename' => 'bijlage-1'],
			actual: SubmissionAttachmentFetcher::entryOf(ref: 'not-a-ref', index: 0)
		);
	}//end testTheFileNameIsSafe()

	/**
	 * Without OpenRegister's FileService, or without the object, nothing is downloaded.
	 *
	 * @return void
	 */
	public function testNothingIsDownloadedWithoutFileServiceOrObject(): void {
		$refs = [['key' => 'a', 'url' => 'https://of.example.nl/a', 'filename' => 'a']];
		$withoutService = $this->fetcher(answers: ['https://of.example.nl/a' => [200, 'x']], withService: false);

		$this->assertSame(expected: [], actual: $withoutService->storeOnto(objectId: 'case-1', register: 'dossiq', schema: 'case', refs: $refs));

		$objects = $this->getMockBuilder(className: ObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn(null);
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($this->fileService(present: []));
		$withoutObject = new SubmissionAttachmentFetcher(
			objectService: $objects,
			clientService: $this->clients(answers: []),
			container: $container,
			logger: new NullLogger()
		);

		$this->assertSame(expected: [], actual: $withoutObject->storeOnto(objectId: 'case-1', register: 'dossiq', schema: 'case', refs: $refs));
		$this->assertSame(expected: [], actual: $this->downloaded);
	}//end testNothingIsDownloadedWithoutFileServiceOrObject()

	/**
	 * More refs than the cap: the rest is recorded skipped, not downloaded.
	 *
	 * @return void
	 */
	public function testRefsBeyondTheCapAreSkipped(): void {
		$refs = [];
		$answers = [];
		for ($i = 0; $i <= SubmissionAttachmentFetcher::MAX_ATTACHMENTS; $i++) {
			$url = 'https://of.example.nl/f/' . $i;
			$refs[] = ['key' => 'f', 'url' => $url, 'filename' => 'f' . $i];
			$answers[$url] = [200, 'x'];
		}

		$outcomes = $this->fetcher(answers: $answers)->storeOnto(objectId: 'case-1', register: 'dossiq', schema: 'case', refs: $refs);

		$this->assertSame(expected: 'skipped', actual: $outcomes[SubmissionAttachmentFetcher::MAX_ATTACHMENTS]['status']);
		$this->assertCount(expectedCount: SubmissionAttachmentFetcher::MAX_ATTACHMENTS, haystack: $this->added);
	}//end testRefsBeyondTheCapAreSkipped()

	/**
	 * Fifty-one refs, one of them oversized: the oversized one fails and is not written, the
	 * 51st is skipped, and every stored file lands on the created case object itself.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-attachments-beyond-the-limits-are-not-stored
	 */
	public function testTheCountAndSizeLimitsTogether(): void {
		$refs = [];
		$answers = [];
		for ($i = 0; $i <= SubmissionAttachmentFetcher::MAX_ATTACHMENTS; $i++) {
			$url = 'https://of.example.nl/f/' . $i;
			$refs[] = ['key' => 'f', 'url' => $url, 'filename' => 'f' . $i];
			$answers[$url] = [200, 'x'];
		}

		$answers['https://of.example.nl/f/3'] = [200, 'x', (string)(SubmissionAttachmentFetcher::MAX_FILE_SIZE + 1)];

		$outcomes = $this->fetcher(answers: $answers)->storeOnto(objectId: 'case-1', register: 'dossiq', schema: 'case', refs: $refs);

		$this->assertCount(expectedCount: (SubmissionAttachmentFetcher::MAX_ATTACHMENTS + 1), haystack: $outcomes, message: 'every ref is logged');
		$this->assertSame(expected: 'failed', actual: $outcomes[3]['status']);
		$this->assertStringContainsString(needle: 'larger than', haystack: $outcomes[3]['error']);
		$this->assertSame(expected: 'skipped', actual: $outcomes[SubmissionAttachmentFetcher::MAX_ATTACHMENTS]['status']);
		$this->assertCount(expectedCount: (SubmissionAttachmentFetcher::MAX_ATTACHMENTS - 1), haystack: $this->added, message: 'the first fifty but the oversized one are stored');
		$this->assertNotContains(needle: 'f3', haystack: array_column($this->added, 'name'));
		$this->assertNotContains(needle: 'f' . SubmissionAttachmentFetcher::MAX_ATTACHMENTS, haystack: array_column($this->added, 'name'));
		foreach ($this->added as $stored) {
			$this->assertSame(expected: 'case-1', actual: $stored['object']->getUuid(), message: 'stored on the created object');
		}
	}//end testTheCountAndSizeLimitsTogether()
	/**
	 * Each attachment is scanned before it is written, and the verdict is kept on the stored file.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function testAnAttachmentIsScannedBeforeItIsStored(): void {
		$outcomes = $this->fetcher(
			answers: [
				'https://of.example.nl/files/1' => [200, 'JPEGBYTES'],
				'https://of.example.nl/files/2' => [200, 'EICAR'],
			]
		)->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [
				['key' => 'foto', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg'],
				['key' => 'virus', 'url' => 'https://of.example.nl/files/2', 'filename' => 'virus.pdf'],
			]
		);

		$this->assertSame(expected: ['stored', 'failed'], actual: array_column($outcomes, 'status'));
		$this->assertSame(expected: ['foto.jpg', 'virus.pdf'], actual: $this->scanned);
		$this->assertSame(expected: ['foto.jpg'], actual: array_column($this->added, 'name'));
		$this->assertSame(expected: [101 => 'clean'], actual: $this->recorded);
		$this->assertStringContainsString(needle: 'infected', haystack: $outcomes[1]['error']);
	}//end testAnAttachmentIsScannedBeforeItIsStored()

	/**
	 * Without OpenRegister's malware check nothing is downloaded or written, and each attachment is failed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	public function testWithoutAMalwareCheckNothingIsStored(): void {
		$outcomes = $this->fetcher(answers: ['https://of.example.nl/files/1' => [200, 'x']], scan: 'absent')->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'foto', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg']]
		);

		$this->assertSame(expected: 'failed', actual: $outcomes[0]['status']);
		$this->assertSame(expected: SubmissionAttachmentFetcher::NO_SCAN, actual: $outcomes[0]['error']);
		$this->assertSame(expected: [], actual: $this->downloaded);
		$this->assertSame(expected: [], actual: $this->added);
	}//end testWithoutAMalwareCheckNothingIsStored()
	/**
	 * An attachment that announces more than the size cap is not scanned or written.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/open-formulieren-intake/spec.md#scenario-attachments-beyond-the-limits-are-not-stored
	 */
	public function testAnOversizedAttachmentIsNotStored(): void {
		$outcomes = $this->fetcher(
			answers: ['https://of.example.nl/big' => [200, 'x', (string)(SubmissionAttachmentFetcher::MAX_FILE_SIZE + 1)]]
		)->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'big', 'url' => 'https://of.example.nl/big', 'filename' => 'big.zip']]
		);

		$this->assertSame(expected: 'failed', actual: $outcomes[0]['status']);
		$this->assertStringContainsString(needle: 'larger than', haystack: $outcomes[0]['error']);
		$this->assertSame(expected: [], actual: $this->scanned);
		$this->assertSame(expected: [], actual: $this->added);
	}//end testAnOversizedAttachmentIsNotStored()
	/**
	 * A fetcher whose container answers the given FileService and malware check.
	 *
	 * @param mixed           $fileService What the container answers for the FileService.
	 * @param \Throwable|null $scanError   Thrown when the malware check is asked for.
	 * @param array           $answers     URL => [status, body, length].
	 *
	 * @return SubmissionAttachmentFetcher
	 */
	private function fetcherOver(mixed $fileService, ?\Throwable $scanError = null, array $answers = []): SubmissionAttachmentFetcher {
		$case = new ObjectEntity();
		$case->setUuid('case-1');
		$objects = $this->getMockBuilder(className: ObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn($case);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) use ($fileService, $scanError): mixed {
				if ($id === UploadMalwareCheckInterface::class) {
					if ($scanError !== null) {
						throw $scanError;
					}

					return $this->scanner(scan: 'clean');
				}

				return $fileService;
			}
		);

		return new SubmissionAttachmentFetcher(
			objectService: $objects,
			clientService: $this->clients(answers: $answers),
			container: $container,
			logger: new NullLogger()
		);
	}//end fetcherOver()

	/**
	 * A FileService resolved to something else stores nothing.
	 *
	 * @return void
	 */
	public function testAContainerEntryThatIsNoFileServiceStoresNothing(): void {
		$outcomes = $this->fetcherOver(fileService: new \stdClass(), answers: ['https://of.example.nl/a' => [200, 'x']])->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'a', 'url' => 'https://of.example.nl/a', 'filename' => 'a']]
		);

		$this->assertSame(expected: [], actual: $outcomes);
		$this->assertSame(expected: [], actual: $this->downloaded);
	}//end testAContainerEntryThatIsNoFileServiceStoresNothing()

	/**
	 * A malware check the container cannot build fails every attachment without a download.
	 *
	 * @return void
	 */
	public function testAMalwareCheckThatCannotBeResolvedStoresNothing(): void {
		$outcomes = $this->fetcherOver(
			fileService: $this->fileService(present: []),
			scanError: new RuntimeException(message: 'not registered'),
			answers: ['https://of.example.nl/a' => [200, 'x']]
		)->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'a', 'url' => 'https://of.example.nl/a', 'filename' => 'a']]
		);

		$this->assertSame(expected: 'failed', actual: $outcomes[0]['status']);
		$this->assertSame(expected: SubmissionAttachmentFetcher::NO_SCAN, actual: $outcomes[0]['error']);
		$this->assertSame(expected: [], actual: $this->added);
	}//end testAMalwareCheckThatCannotBeResolvedStoresNothing()

	/**
	 * An object whose files cannot be listed has none, and a streamed body is read and stored.
	 *
	 * @return void
	 */
	public function testAnUnlistableObjectStillGetsAStreamedAttachment(): void {
		$fileService = $this->getMockBuilder(className: FileService::class)->disableOriginalConstructor()->getMock();
		$fileService->method('getFiles')->willThrowException(new RuntimeException(message: 'no folder'));
		$fileService->expects($this->once())->method('addFile')->willReturnCallback(
			function (FileTarget $target, FileUpload $upload): File {
				$this->added[] = ['name' => $upload->fileName, 'content' => $upload->content, 'tags' => $upload->tags, 'object' => $target->object];
				$file = $this->createMock(originalClassName: File::class);
				$file->method('getId')->willReturn(7);
				return $file;
			}
		);

		$stream = fopen('php://memory', 'r+');
		fwrite($stream, 'STREAMED');
		rewind($stream);

		$outcomes = $this->fetcherOver(fileService: $fileService, answers: ['https://of.example.nl/s' => [200, $stream]])->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 's', 'url' => 'https://of.example.nl/s', 'filename' => 's.txt']]
		);

		$this->assertSame(expected: 'stored', actual: $outcomes[0]['status']);
		$this->assertSame(expected: 'STREAMED', actual: $this->added[0]['content']);
	}//end testAnUnlistableObjectStillGetsAStreamedAttachment()

	/**
	 * A body over the cap without a Content-Length is still refused once read.
	 *
	 * @return void
	 */
	public function testAnOversizedBodyWithoutALengthIsNotStored(): void {
		$outcomes = $this->fetcher(
			answers: ['https://of.example.nl/big' => [200, str_repeat('x', SubmissionAttachmentFetcher::MAX_FILE_SIZE + 1)]]
		)->storeOnto(
			objectId: 'case-1',
			register: 'dossiq',
			schema: 'case',
			refs: [['key' => 'big', 'url' => 'https://of.example.nl/big', 'filename' => 'big.zip']]
		);

		$this->assertSame(expected: 'failed', actual: $outcomes[0]['status']);
		$this->assertStringContainsString(needle: 'larger than', haystack: $outcomes[0]['error']);
		$this->assertSame(expected: [], actual: $this->added);
	}//end testAnOversizedBodyWithoutALengthIsNotStored()
}//end class

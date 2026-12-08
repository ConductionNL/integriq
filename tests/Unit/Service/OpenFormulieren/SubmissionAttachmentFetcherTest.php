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
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/tasks.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OpenFormulieren;

use OCA\Integriq\Service\OpenFormulieren\SubmissionAttachmentFetcher;
use OCA\OpenRegister\Db\ObjectEntity;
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
	 * The fetcher over these downloads and these files already on the object.
	 *
	 * @param array<string, array{0: int, 1: string}> $answers     URL => [status, body].
	 * @param list<string>                            $present     File names the object already has.
	 * @param bool                                    $withService False when OpenRegister has no FileService.
	 * @param ObjectEntity|null                       $object      What find() answers.
	 *
	 * @return SubmissionAttachmentFetcher
	 */
	private function fetcher(array $answers, array $present = [], bool $withService = true, ?ObjectEntity $object = null): SubmissionAttachmentFetcher {
		$object ??= $this->caseObject();
		$objects = $this->getMockBuilder(ObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn($object);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $url, array $options) use ($answers): IResponse {
				$this->downloaded[] = $url;
				$this->assertSame(['https'], $options['allow_redirects']['protocols']);
				if (isset($answers[$url]) === false) {
					throw new RuntimeException('Connection refused');
				}

				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($answers[$url][0]);
				$response->method('getHeader')->willReturn('');
				$response->method('getBody')->willReturn($answers[$url][1]);

				return $response;
			}
		);
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);

		$fileService = $this->getMockBuilder(FileService::class)->disableOriginalConstructor()->getMock();
		$fileService->method('getFiles')->willReturn(
			array_map(
				function (string $name): File {
					$node = $this->createMock(File::class);
					$node->method('getName')->willReturn($name);
					return $node;
				},
				$present
			)
		);
		$fileService->method('addFile')->willReturnCallback(
			function (FileTarget $target, FileUpload $upload): File {
				$this->added[] = ['name' => $upload->fileName, 'content' => $upload->content, 'tags' => $upload->tags, 'object' => $target->object];
				$file = $this->createMock(File::class);
				$file->method('getId')->willReturn(100 + count($this->added));
				return $file;
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		if ($withService === true) {
			$container->method('get')->willReturn($fileService);
		} else {
			$container->method('get')->willThrowException(new RuntimeException('no such service'));
		}

		return new SubmissionAttachmentFetcher($objects, $clients, $container, new NullLogger());
	}//end fetcher()

	/**
	 * The created case.
	 *
	 * @return ObjectEntity
	 */
	private function caseObject(): ObjectEntity {
		$case = new ObjectEntity();
		$case->setUuid('case-1');

		return $case;
	}//end caseObject()

	/**
	 * A stored attachment is a file on the created object, tagged; an
	 * unreachable one is recorded failed and the next is still stored.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-that-cannot-be-fetched-does-not-stop-the-others
	 *
	 * @return void
	 */
	public function testAFailedAttachmentDoesNotStopTheOthers(): void {
		$fetcher = $this->fetcher(
			[
				'https://of.example.nl/files/1' => [200, 'JPEGBYTES'],
				'https://of.example.nl/files/3' => [200, 'PDFBYTES'],
			]
		);

		$outcomes = $fetcher->storeOnto(
			'case-1',
			'dossiq',
			'case',
			[
				['key' => 'foto', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg'],
				['key' => 'kapot', 'url' => 'https://of.example.nl/files/2', 'filename' => 'kapot.pdf'],
				['key' => 'plan', 'url' => 'https://of.example.nl/files/3', 'filename' => 'plan.pdf'],
			]
		);

		$this->assertSame(['stored', 'failed', 'stored'], array_column($outcomes, 'status'));
		$this->assertSame([101, 102], array_values(array_filter(array_column($outcomes, 'fileId'))));
		$this->assertSame('Connection refused', $outcomes[1]['error']);
		$this->assertSame(['foto.jpg', 'plan.pdf'], array_column($this->added, 'name'));
		$this->assertSame('JPEGBYTES', $this->added[0]['content']);
		$this->assertSame([SubmissionAttachmentFetcher::TAG], $this->added[0]['tags']);
		$this->assertSame('case-1', $this->added[0]['object']->getUuid());
	}//end testAFailedAttachmentDoesNotStopTheOthers()

	/**
	 * A non-2xx answer is a failure with the status, not an empty file.
	 *
	 * @return void
	 */
	public function testANon2xxAnswerIsRecordedFailed(): void {
		$outcomes = $this->fetcher(['https://of.example.nl/gone' => [404, 'nope']])
			->storeOnto('case-1', 'dossiq', 'case', [['key' => 'a', 'url' => 'https://of.example.nl/gone', 'filename' => 'a.txt']]);

		$this->assertSame('failed', $outcomes[0]['status']);
		$this->assertStringContainsString('404', $outcomes[0]['error']);
		$this->assertSame([], $this->added);
	}//end testANon2xxAnswerIsRecordedFailed()

	/**
	 * A redelivered submission adds no second copy: a file the object has is skipped.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-a-redelivered-submission-adds-no-second-copy
	 *
	 * @return void
	 */
	public function testAFileTheObjectAlreadyHasIsSkipped(): void {
		$outcomes = $this->fetcher(['https://of.example.nl/files/1' => [200, 'x']], ['foto.jpg'])
			->storeOnto('case-1', 'dossiq', 'case', [['key' => 'foto', 'url' => 'https://of.example.nl/files/1', 'filename' => 'foto.jpg']]);

		$this->assertSame('skipped', $outcomes[0]['status']);
		$this->assertSame([], $this->downloaded);
		$this->assertSame([], $this->added);
	}//end testAFileTheObjectAlreadyHasIsSkipped()

	/**
	 * Only https is fetched, never with credentials in the URL, and nothing without a URL.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-only-https-attachment-urls-are-fetched
	 *
	 * @return void
	 */
	public function testOnlyPlainHttpsUrlsAreFetched(): void {
		$outcomes = $this->fetcher([])->storeOnto(
			'case-1',
			'dossiq',
			'case',
			[
				['key' => 'a', 'url' => 'http://of.example.nl/a', 'filename' => 'a'],
				['key' => 'b', 'url' => 'file:///etc/passwd', 'filename' => 'b'],
				['key' => 'c', 'url' => 'https://user:pw@of.example.nl/c', 'filename' => 'c'],
				['key' => 'd', 'filename' => 'd'],
			]
		);

		$this->assertSame(['failed', 'failed', 'failed', 'failed'], array_column($outcomes, 'status'));
		$this->assertSame([], $this->downloaded);
		$this->assertNull(SubmissionAttachmentFetcher::refusalOf('https://of.example.nl/files/1?token=x'));
	}//end testOnlyPlainHttpsUrlsAreFetched()

	/**
	 * A file name is never a path: the base name is kept, a missing one is derived from the key.
	 *
	 * @return void
	 */
	public function testTheFileNameIsSafe(): void {
		$this->assertSame(['key' => 'k', 'filename' => 'passwd'], SubmissionAttachmentFetcher::entryOf(['key' => 'k', 'filename' => '../../etc/passwd'], 0));
		$this->assertSame(['key' => 'k', 'filename' => 'x.pdf'], SubmissionAttachmentFetcher::entryOf(['key' => 'k', 'filename' => 'C:\\temp\\x.pdf'], 0));
		$this->assertSame(['key' => 'bijlage', 'filename' => 'bijlage-2'], SubmissionAttachmentFetcher::entryOf(['key' => 'bijlage', 'filename' => '..'], 1));
		$this->assertSame(['key' => '', 'filename' => 'bijlage-1'], SubmissionAttachmentFetcher::entryOf('not-a-ref', 0));
	}//end testTheFileNameIsSafe()

	/**
	 * Without OpenRegister's FileService, or without the object, nothing is downloaded.
	 *
	 * @return void
	 */
	public function testNothingIsDownloadedWithoutFileServiceOrObject(): void {
		$ref = [['key' => 'a', 'url' => 'https://of.example.nl/a', 'filename' => 'a']];

		$this->assertSame([], $this->fetcher(['https://of.example.nl/a' => [200, 'x']], [], false)->storeOnto('case-1', 'dossiq', 'case', $ref));

		$objects = $this->getMockBuilder(ObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturn(null);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->getMockBuilder(FileService::class)->disableOriginalConstructor()->getMock());
		$fetcher = new SubmissionAttachmentFetcher($objects, $this->createMock(IClientService::class), $container, new NullLogger());
		$this->assertSame([], $fetcher->storeOnto('case-1', 'dossiq', 'case', $ref));

		$this->assertSame([], $this->downloaded);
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

		$outcomes = $this->fetcher($answers)->storeOnto('case-1', 'dossiq', 'case', $refs);

		$this->assertSame('skipped', $outcomes[SubmissionAttachmentFetcher::MAX_ATTACHMENTS]['status']);
		$this->assertCount(SubmissionAttachmentFetcher::MAX_ATTACHMENTS, $this->added);
	}//end testRefsBeyondTheCapAreSkipped()
}//end class

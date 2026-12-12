<?php

/**
 * Integriq — reading an app's feeds.json and saying why a file or a dataset is refused.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Feed
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/gateway-declared-data-feeds/specs/declared-data-feeds/spec.md#requirement-an-app-declares-its-data-feeds-in-a-file-req-ddf-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Feed;

use OCA\Integriq\Service\Feed\FeedDeclarationReader;
use OCA\Integriq\Service\Feed\FeedDeclarationShape;
use OCA\Integriq\Service\Feed\FeedDeclarationValidator;
use OCA\Integriq\Service\Feed\FeedSchemaFieldsInterface;
use OCA\Integriq\Service\Feed\FeedSelectionValidator;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FeedDeclarationReader against app folders in a temporary directory.
 */
#[CoversClass(FeedDeclarationReader::class)]
#[UsesClass(FeedDeclarationValidator::class)]
#[UsesClass(FeedSelectionValidator::class)]
#[UsesClass(FeedDeclarationShape::class)]
class FeedDeclarationReaderTest extends TestCase {

	/**
	 * A well-formed feed.
	 *
	 * @var array<string, mixed>
	 */
	private const FEED = [
		'key' => 'ledger-lines',
		'title' => 'Ledger lines',
		'register' => 'shillinq',
		'schema' => 'ledger-line',
		'fields' => ['id', 'amount'],
		'filter' => ['status' => 'posted'],
		'scope' => ['parameter' => 'administrationId', 'field' => 'administrationId'],
		'pageSize' => 1000,
	];

	/**
	 * The temporary apps root.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * The app manager double.
	 *
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	/**
	 * The schema fields double.
	 *
	 * @var FeedSchemaFieldsInterface&MockObject
	 */
	private FeedSchemaFieldsInterface&MockObject $schemaFields;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The reader under test.
	 *
	 * @var FeedDeclarationReader
	 */
	private FeedDeclarationReader $reader;

	/**
	 * Build the apps root and the reader.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/integriq-feed-reader-' . bin2hex(random_bytes(6));
		mkdir($this->root);

		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('getAppPath')->willReturnCallback(
			function (string $app): string {
				if ($app === 'pathless') {
					throw new AppPathNotFoundException('no path');
				}

				return $this->root . '/' . $app . '/';
			}
		);
		$this->schemaFields = $this->createMock(FeedSchemaFieldsInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->reader = new FeedDeclarationReader($this->appManager, new FeedDeclarationValidator(), $this->schemaFields, $this->logger);
	}//end setUp()

	/**
	 * Remove the apps root.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($files as $file) {
			$file->isDir() === true ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}

		rmdir($this->root);
		parent::tearDown();
	}//end tearDown()

	/**
	 * Write an app's feeds.json.
	 *
	 * @param string $app     The app.
	 * @param string $content The file content.
	 *
	 * @return void
	 */
	private function declare(string $app, string $content): void {
		mkdir($this->root . '/' . $app . '/lib/Settings', 0777, true);
		file_put_contents($this->root . '/' . $app . '/lib/Settings/feeds.json', $content);
	}//end declare()

	/**
	 * The enabled apps come back as a list of strings.
	 *
	 * @return void
	 */
	public function testEnabledApps(): void {
		$this->appManager->method('getEnabledApps')->willReturn([3 => 'shillinq', 7 => 'files']);

		$this->assertSame(['shillinq', 'files'], $this->reader->enabledApps());
	}//end testEnabledApps()

	/**
	 * An app that is not enabled declares nothing, and its file is not read.
	 *
	 * @return void
	 */
	public function testADisabledAppDeclaresNothing(): void {
		$this->declare(app: 'shillinq', content: '{');
		$summary = ['refused' => []];

		$this->assertSame([], $this->reader->entriesOf(app: 'shillinq', enabled: ['files'], summary: $summary));
		$this->assertSame(['refused' => []], $summary);
	}//end testADisabledAppDeclaresNothing()

	/**
	 * An app without a file, or without a path, declares nothing.
	 *
	 * @return void
	 */
	public function testAnAppWithoutAFileDeclaresNothing(): void {
		$summary = ['refused' => []];
		$this->logger->expects($this->never())->method('error');

		$this->assertSame([], $this->reader->entriesOf(app: 'files', enabled: ['files'], summary: $summary));
		$this->assertSame([], $this->reader->entriesOf(app: 'pathless', enabled: ['pathless'], summary: $summary));
		$this->assertSame(['refused' => []], $summary);
	}//end testAnAppWithoutAFileDeclaresNothing()

	/**
	 * A good file answers its feeds.
	 *
	 * @return void
	 */
	public function testAGoodFileAnswersItsFeeds(): void {
		$this->declare(app: 'shillinq', content: json_encode(['app' => 'shillinq', 'feeds' => [self::FEED]]));
		$summary = ['refused' => []];
		$this->logger->expects($this->never())->method('error');

		$this->assertSame([self::FEED], $this->reader->entriesOf(app: 'shillinq', enabled: ['shillinq'], summary: $summary));
		$this->assertSame(['refused' => []], $summary);
	}//end testAGoodFileAnswersItsFeeds()

	/**
	 * Files that are refused, and why.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function refusedFiles(): array {
		return [
			'not JSON' => ['{"feeds": [', 'it is not valid JSON (Syntax error)'],
			'another app id' => ['{"app": "learniq", "feeds": []}', 'it claims the app id "learniq"'],
			'malformed' => ['{"app": 5, "extra": 1}', 'unknown key "extra"; "app" is not a string; "feeds" is not a list'],
		];
	}//end refusedFiles()

	/**
	 * A refused file is recorded in the summary and logged, and declares null.
	 *
	 * @param string $content The file.
	 * @param string $reason  Why it is refused.
	 *
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusedFiles')]
	public function testARefusedFileIsRecordedAndLogged(string $content, string $reason): void {
		$this->declare(app: 'shillinq', content: $content);
		$summary = ['refused' => []];
		$this->logger->expects($this->once())->method('error')->with(
			'Integriq skipped the feeds.json of {declaringApp}: {errors}',
			['app' => 'integriq', 'declaringApp' => 'shillinq', 'errors' => $reason]
		);

		$this->assertNull($this->reader->entriesOf(app: 'shillinq', enabled: ['shillinq'], summary: $summary));
		$this->assertSame(['refused' => ['shillinq' => $reason]], $summary);
	}//end testARefusedFileIsRecordedAndLogged()

	/**
	 * A dataset whose schema declares every needed field is served.
	 *
	 * @return void
	 */
	public function testADatasetOnADeclaredSchemaIsServed(): void {
		$this->schemaFields->expects($this->once())->method('fieldsOf')->with('shillinq', 'ledger-line')
			->willReturn(['id', 'amount', 'status', 'administrationId', 'iban']);

		$this->assertNull($this->reader->refusalOf(entry: self::FEED, index: 0));
	}//end testADatasetOnADeclaredSchemaIsServed()

	/**
	 * A malformed dataset is refused with the validator's problems, before the schema is read.
	 *
	 * @return void
	 */
	public function testAMalformedDatasetIsRefusedWithItsProblems(): void {
		$this->schemaFields->expects($this->never())->method('fieldsOf');
		$feed = self::FEED;
		$feed['fields'] = [];
		$feed['pageSize'] = 0;

		$refusal = $this->reader->refusalOf(entry: $feed, index: 2);

		$this->assertIsString($refusal);
		$this->assertStringContainsString('feeds[2].fields must be a non-empty list', $refusal);
		$this->assertStringContainsString('; ', $refusal);
	}//end testAMalformedDatasetIsRefusedWithItsProblems()

	/**
	 * A dataset on a schema the register lacks is refused.
	 *
	 * @return void
	 */
	public function testAnUnknownSchemaIsRefused(): void {
		$this->schemaFields->method('fieldsOf')->willReturn(null);

		$this->assertSame('the register "shillinq" has no schema "ledger-line"', $this->reader->refusalOf(entry: self::FEED, index: 0));
	}//end testAnUnknownSchemaIsRefused()

	/**
	 * A dataset naming fields, a scope field or filter fields the schema lacks is refused, each named once.
	 *
	 * @return void
	 */
	public function testUndeclaredFieldsAreNamed(): void {
		$this->schemaFields->method('fieldsOf')->willReturn(['id']);
		$feed = self::FEED;
		$feed['filter'] = ['status' => 'posted', 'amount' => 1];

		$this->assertSame(
			'the schema "ledger-line" does not declare amount, administrationId, status',
			$this->reader->refusalOf(entry: $feed, index: 0)
		);

		unset($feed['filter']);
		$this->assertSame(
			'the schema "ledger-line" does not declare amount, administrationId',
			$this->reader->refusalOf(entry: $feed, index: 0)
		);
	}//end testUndeclaredFieldsAreNamed()
}//end class

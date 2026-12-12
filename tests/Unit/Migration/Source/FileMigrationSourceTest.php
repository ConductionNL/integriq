<?php

/**
 * Integriq — delivered-file migration source tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration\Source
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration\Source;

use InvalidArgumentException;
use OCA\Integriq\Migration\ColumnMapping;
use OCA\Integriq\Migration\ColumnMappingValidator;
use OCA\Integriq\Migration\MigrationRecord;
use OCA\Integriq\Migration\Source\FileMigrationSource;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * REQ-MSA-002 and REQ-MSA-005.
 *
 * @spec openspec/specs/migration-sources/spec.md#requirement-a-file-is-read-through-a-stored-column-mapping-req-msa-002
 */
class FileMigrationSourceTest extends TestCase {
	/**
	 * The delivered file, twice in the same shape.
	 */
	private const DELIVERY = "zaaknummer,naam,plaats\nZ-1,De Vries,Utrecht\nZ-2,Jansen,Amsterdam\n";

	/**
	 * The second delivery, same columns, different rows.
	 */
	private const SECOND_DELIVERY = "zaaknummer,naam,plaats\nZ-3,Bakker,Veenendaal\n";

	/**
	 * A stored mapping, authored once.
	 *
	 * @return array<string,mixed> The stored mapping.
	 */
	private function storedMapping(): array {
		return [
			'name' => 'Zaken uit het oude systeem',
			'kind' => 'case',
			'version' => 2,
			'identifierColumn' => 'zaaknummer',
			'columns' => ['zaaknummer' => 'reference', 'naam' => 'requesterName', 'plaats' => 'city'],
		];
	}//end storedMapping()

	/**
	 * The adapter under test.
	 *
	 * @return FileMigrationSource The adapter.
	 */
	private function source(): FileMigrationSource {
		return new FileMigrationSource(
			$this->createMock(originalClassName: IRootFolder::class),
			new ColumnMappingValidator(),
			$this->createMock(originalClassName: LoggerInterface::class),
			$this->session()
		);
	}//end source()

	/**
	 * A signed-in caller.
	 *
	 * The adapter resolves a delivered file through the ACTING USER's folder
	 * rather than the server root, so every construction needs a session.
	 *
	 * @return IUserSession The session.
	 */
	private function session(): IUserSession {
		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn('alice');

		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return $session;
	}//end session()

	/**
	 * An adapter whose root folder answers a FOLDER for every path.
	 *
	 * @return FileMigrationSource The adapter.
	 */
	private function sourceOverAFolder(): FileMigrationSource {
		$userFolder = $this->createMock(originalClassName: Folder::class);
		$userFolder->method('get')->willReturn($this->createMock(originalClassName: Folder::class));

		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);

		return new FileMigrationSource(
			$root,
			new ColumnMappingValidator(),
			$this->createMock(originalClassName: LoggerInterface::class),
			$this->session()
		);
	}//end sourceOverAFolder()

	/**
	 * 🔴 A path that names a folder is refused as a folder, not as unreadable.
	 *
	 * `IRootFolder::get()` answers a Node, and only a File can be read. The
	 * folder case used to fall through to `getContent()`, which Node does not
	 * declare, and the catch-all below turned that into "could not be read" —
	 * the sentence for a corrupt delivery. An operator who typed a directory
	 * path was sent looking at the file.
	 *
	 * @return void
	 */
	public function testAPathNamingAFolderIsRefusedAsAFolder(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'is a folder, not a file');

		$this->sourceOverAFolder()->read('case', ['path' => '/deliveries', 'mapping' => $this->storedMapping()]);
	}//end testAPathNamingAFolderIsRefusedAsAFolder()

	/**
	 * A second delivery of the same shape is read with the stored mapping,
	 * and no column is mapped again.
	 *
	 * @return void
	 */
	public function testASecondDeliveryReusesTheStoredMapping(): void {
		$source = $this->source();
		$mapping = $this->storedMapping();

		$first = $source->read('case', ['content' => self::DELIVERY, 'mapping' => $mapping]);
		$second = $source->read('case', ['content' => self::SECOND_DELIVERY, 'mapping' => $mapping]);

		$this->assertCount(expectedCount: 2, haystack: $first);
		$this->assertCount(expectedCount: 1, haystack: $second);
		$this->assertSame(expected: 'Bakker', actual: $second[0]->getData()['requesterName']);
		$this->assertSame(expected: $mapping, actual: $this->storedMapping(), message: 'Reading a delivery does not rewrite the mapping.');
	}//end testASecondDeliveryReusesTheStoredMapping()

	/**
	 * Columns land on the target fields the mapping names, and nothing else
	 * comes along.
	 *
	 * @return void
	 */
	public function testColumnsLandOnTheNamedTargetFields(): void {
		$records = $this->source()->read('case', ['content' => self::DELIVERY, 'mapping' => $this->storedMapping()]);

		$data = $records[0]->getData();
		$this->assertSame(expected: ['reference', 'requesterName', 'city'], actual: array_keys($data));
		$this->assertSame(expected: 'Z-1', actual: $data['reference']);
		$this->assertSame(expected: 'Utrecht', actual: $data['city']);
	}//end testColumnsLandOnTheNamedTargetFields()

	/**
	 * Every yielded record carries its foreign identity, so a second run
	 * matches rather than duplicating.
	 *
	 * @return void
	 */
	public function testEveryRecordCarriesItsForeignIdentity(): void {
		$source = $this->source();
		$config = ['content' => self::DELIVERY, 'mapping' => $this->storedMapping()];

		$first = $source->read('case', $config);
		$again = $source->read('case', $config);

		$this->assertSame(expected: 'Z-1', actual: $first[0]->getForeignId());
		$this->assertTrue(condition: $first[0]->isMatchable());
		$this->assertSame(
			expected: $first[0]->getForeignId(),
			actual: $again[0]->getForeignId(),
			message: 'A second run of the same source has to match on the same pair.'
		);

		$shape = $first[0]->toArray();
		$this->assertSame(expected: 'file', actual: $shape['provenance']['provider']);
		$this->assertSame(expected: 'Z-1', actual: $shape['provenance']['sourceIdentifier']);
		$this->assertTrue(condition: $shape['match']['matchable']);
	}//end testEveryRecordCarriesItsForeignIdentity()

	/**
	 * A mapping with no identifier column yields records that say they cannot
	 * be matched, rather than inventing a key.
	 *
	 * @return void
	 */
	public function testAFileWithNoStableKeySaysSoRatherThanInventingOne(): void {
		$mapping = $this->storedMapping();
		$mapping['identifierColumn'] = '';

		$records = $this->source()->read('case', ['content' => self::DELIVERY, 'mapping' => $mapping]);

		$this->assertNull(actual: $records[0]->getForeignId());
		$this->assertFalse(condition: $records[0]->isMatchable());
	}//end testAFileWithNoStableKeySaysSoRatherThanInventingOne()

	/**
	 * A mapping onto a field the schema does not have is refused, naming the
	 * field.
	 *
	 * @return void
	 */
	public function testAMappingOntoAMissingFieldIsRefusedNamingTheField(): void {
		$mapping = $this->storedMapping();
		$mapping['columns']['plaats'] = 'woonplaats';

		$refusals = $this->source()->preflight(
			['content' => self::DELIVERY, 'mapping' => $mapping],
			['reference', 'requesterName', 'city'],
			[]
		);

		$this->assertCount(expectedCount: 1, haystack: $refusals);
		$this->assertStringContainsString('woonplaats', $refusals[0]);
	}//end testAMappingOntoAMissingFieldIsRefusedNamingTheField()

	/**
	 * A required field left unmapped stops the run before a row is read, and
	 * names the field.
	 *
	 * @return void
	 */
	public function testARequiredFieldLeftUnmappedStopsTheRunBeforeItStarts(): void {
		$refusals = $this->source()->preflight(
			['content' => self::DELIVERY, 'mapping' => $this->storedMapping()],
			['reference', 'requesterName', 'city', 'caseType'],
			['reference', 'caseType']
		);

		$this->assertCount(expectedCount: 1, haystack: $refusals);
		$this->assertStringContainsString('caseType', $refusals[0]);
		$this->assertStringContainsString('not mapped', $refusals[0]);
	}//end testARequiredFieldLeftUnmappedStopsTheRunBeforeItStarts()

	/**
	 * A mapped column the delivered file does not carry is refused too.
	 *
	 * @return void
	 */
	public function testAMappedColumnTheFileDoesNotCarryIsRefused(): void {
		$mapping = $this->storedMapping();
		$mapping['columns']['behandelaar'] = 'assignee';

		$refusals = $this->source()->preflight(
			['content' => self::DELIVERY, 'mapping' => $mapping],
			['reference', 'requesterName', 'city', 'assignee'],
			[]
		);

		$this->assertCount(expectedCount: 1, haystack: $refusals);
		$this->assertStringContainsString('behandelaar', $refusals[0]);
	}//end testAMappedColumnTheFileDoesNotCarryIsRefused()

	/**
	 * A valid mapping against a schema that has every field refuses nothing.
	 *
	 * @return void
	 */
	public function testAValidMappingRefusesNothing(): void {
		$this->assertSame(
			expected: [],
			actual: $this->source()->preflight(
				['content' => self::DELIVERY, 'mapping' => $this->storedMapping()],
				['reference', 'requesterName', 'city'],
				['reference']
			)
		);
	}//end testAValidMappingRefusesNothing()

	/**
	 * The count of a delivered file is complete: a file is all there or it is
	 * not there at all.
	 *
	 * @return void
	 */
	public function testTheCountOfADeliveredFileIsComplete(): void {
		$counted = $this->source()->count('case', ['content' => self::DELIVERY, 'mapping' => $this->storedMapping()]);

		$this->assertSame(expected: 2, actual: $counted['count']);
		$this->assertTrue(condition: $counted['complete']);
	}//end testTheCountOfADeliveredFileIsComplete()

	/**
	 * A sample is bounded by the limit it was asked for.
	 *
	 * @return void
	 */
	public function testASampleIsBounded(): void {
		$sample = $this->source()->sample('case', ['content' => self::DELIVERY, 'mapping' => $this->storedMapping()], 1);

		$this->assertCount(expectedCount: 1, haystack: $sample);
		$this->assertInstanceOf(expected: MigrationRecord::class, actual: $sample[0]);
	}//end testASampleIsBounded()

	/**
	 * A mapping carrying no columns cannot read a file, and says so.
	 *
	 * @return void
	 */
	public function testAMappingWithNoColumnsIsRefused(): void {
		$this->expectException(exception: \InvalidArgumentException::class);

		ColumnMapping::fromArray(['name' => 'leeg', 'columns' => []]);
	}//end testAMappingWithNoColumnsIsRefused()
	/**
	 * An adapter whose acting user's folder answers $node, or throws $error.
	 *
	 * @param mixed           $node    What the user folder's get() returns.
	 * @param \Throwable|null $error   What it throws instead.
	 * @param LoggerInterface $logger  The logger.
	 *
	 * @return FileMigrationSource The adapter.
	 */
	private function sourceOver(mixed $node, ?\Throwable $error=null, ?LoggerInterface $logger=null): FileMigrationSource {
		$userFolder = $this->createMock(originalClassName: Folder::class);
		if ($error !== null) {
			$userFolder->method('get')->with('/in/delivery.csv')->willThrowException($error);
		} else {
			$userFolder->method('get')->with('/in/delivery.csv')->willReturn($node);
		}

		$root = $this->createMock(originalClassName: IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($userFolder);

		return new FileMigrationSource(
			$root,
			new ColumnMappingValidator(),
			($logger ?? $this->createMock(originalClassName: LoggerInterface::class)),
			$this->session()
		);
	}//end sourceOver()

	/**
	 * The adapter names itself and declares one row kind without a stable key.
	 *
	 * @return void
	 */
	public function testTheAdapterDescribesItself(): void {
		$source = $this->source();

		$this->assertSame(expected: 'file', actual: $source->id());
		$described = $source->describe();
		$this->assertSame(expected: 'file', actual: $described['id']);
		$this->assertSame(expected: 'Delivered file', actual: $described['label']);
		$this->assertSame(expected: 'row', actual: $described['kinds'][0]['kind']);
		$this->assertNull(actual: $described['kinds'][0]['identifier']);
		$this->assertFalse(condition: $described['kinds'][0]['stableIdentifier']);
	}//end testTheAdapterDescribesItself()

	/**
	 * A file read from the acting user's folder is parsed into records.
	 *
	 * @return void
	 */
	public function testAFileInTheUsersFolderIsRead(): void {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getContent')->willReturn(self::DELIVERY);

		$records = $this->sourceOver($file)->read('case', ['path' => '/in/delivery.csv', 'mapping' => $this->storedMapping()]);

		$this->assertCount(expectedCount: 2, haystack: $records);
		$this->assertSame(expected: 'Z-1', actual: $records[0]->getForeignId());
	}//end testAFileInTheUsersFolderIsRead()

	/**
	 * A file whose content is not a string reads as empty.
	 *
	 * @return void
	 */
	public function testANonStringContentReadsAsAnEmptyFile(): void {
		$file = $this->createMock(originalClassName: File::class);
		$file->method('getContent')->willReturn(false);

		$counted = $this->sourceOver($file)->count('case', ['path' => '/in/delivery.csv', 'mapping' => $this->storedMapping()]);

		$this->assertSame(expected: ['count' => 0, 'complete' => true], actual: $counted);
	}//end testANonStringContentReadsAsAnEmptyFile()

	/**
	 * A missing file is refused as not there, and a count of it is incomplete.
	 *
	 * @return void
	 */
	public function testAMissingFileIsRefusedAsNotThere(): void {
		$source = $this->sourceOver(null, new NotFoundException('gone'));

		$this->assertSame(
			expected: ['count' => 0, 'complete' => false],
			actual: $source->count('case', ['path' => '/in/delivery.csv', 'mapping' => $this->storedMapping()])
		);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'The delivered file "/in/delivery.csv" is not there.');
		$source->read('case', ['path' => '/in/delivery.csv', 'mapping' => $this->storedMapping()]);
	}//end testAMissingFileIsRefusedAsNotThere()

	/**
	 * Any other failure is logged and refused as unreadable.
	 *
	 * @return void
	 */
	public function testAnUnreadableFileIsLoggedAndRefused(): void {
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'migration-source.file.unreadable',
			['path' => '/in/delivery.csv', 'error' => 'disk on fire']
		);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'could not be read');
		$this->sourceOver(null, new \RuntimeException('disk on fire'), $logger)
			->read('case', ['path' => '/in/delivery.csv', 'mapping' => $this->storedMapping()]);
	}//end testAnUnreadableFileIsLoggedAndRefused()

	/**
	 * Neither content nor a path: refused before any folder is touched.
	 *
	 * @return void
	 */
	public function testAConfigWithoutAPathIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'needs a path');
		$this->source()->read('case', ['mapping' => $this->storedMapping()]);
	}//end testAConfigWithoutAPathIsRefused()

	/**
	 * Nobody signed in: a path cannot be resolved.
	 *
	 * @return void
	 */
	public function testAPathWithoutASignedInUserIsRefused(): void {
		$source = new FileMigrationSource(
			$this->createMock(originalClassName: IRootFolder::class),
			new ColumnMappingValidator(),
			$this->createMock(originalClassName: LoggerInterface::class)
		);

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'needs a signed-in user');
		$source->read('case', ['path' => '/in/delivery.csv', 'mapping' => $this->storedMapping()]);
	}//end testAPathWithoutASignedInUserIsRefused()

	/**
	 * No stored mapping: refused.
	 *
	 * @return void
	 */
	public function testAConfigWithoutAMappingIsRefused(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'needs a stored column mapping');
		$this->source()->preflight(['content' => self::DELIVERY], [], []);
	}//end testAConfigWithoutAMappingIsRefused()

	/**
	 * A mapping without a kind yields records of kind "row".
	 *
	 * @return void
	 */
	public function testAMappingWithoutAKindYieldsRows(): void {
		$mapping = $this->storedMapping();
		unset($mapping['kind']);

		$records = $this->source()->read('case', ['content' => self::DELIVERY, 'mapping' => $mapping]);

		$this->assertSame(expected: 'row', actual: $records[0]->getKind());
	}//end testAMappingWithoutAKindYieldsRows()
}//end class

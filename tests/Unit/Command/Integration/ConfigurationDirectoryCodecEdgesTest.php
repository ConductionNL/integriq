<?php

/**
 * Unit tests for the edge cases of ConfigurationDirectoryCodec.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/tasks.md#task-2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\Integration;

use InvalidArgumentException;
use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\FunctionShadow;

/**
 * Malformed buckets are skipped, unusable slugs still get a file name, and
 * an index entry that is not a path is refused.
 *
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-configuration-exports-to-a-directory-of-stable-files-req-iac-002
 */
#[CoversClass(\OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec::class)]
#[UsesClass(\OCA\Integriq\Service\Security\SensitiveFieldRegistry::class)]
class ConfigurationDirectoryCodecEdgesTest extends TestCase {

	/**
	 * The codec under test.
	 *
	 * @var ConfigurationDirectoryCodec
	 */
	private ConfigurationDirectoryCodec $codec;

	/**
	 * Build the codec.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->codec = new ConfigurationDirectoryCodec(sensitiveFields: new SensitiveFieldRegistry());

	}//end setUp()

	/**
	 * A component that is not a list, and scalar entries inside one, write no files.
	 *
	 * @return void
	 */
	public function testMalformedBucketsAreSkipped(): void {
		$split = $this->codec->split(
			document: [
				'components' => [
					'sources'  => 'not-a-bucket',
					'mappings' => ['loose' => 'scalar', 'kept' => ['slug' => 'kept-mapping']],
				],
			],
			configuration: 'c'
		);

		$this->assertSame([ConfigurationDirectoryCodec::INDEX_FILE, 'mappings/kept-mapping.json'], array_keys($split['files']));
		$this->assertSame([], $split['warnings']);
		$index = json_decode($split['files'][ConfigurationDirectoryCodec::INDEX_FILE], true);
		$this->assertSame([], $index['files']['sources']);
		$this->assertSame(['mappings/kept-mapping.json'], $index['files']['mappings']);

	}//end testMalformedBucketsAreSkipped()

	/**
	 * A slug of only dots and separators still yields a file name, and a leading dot is dropped.
	 *
	 * @return void
	 */
	public function testUnusableSlugsGetASafeFileName(): void {
		$split = $this->codec->split(
			document: ['components' => ['rules' => [['slug' => '...'], ['slug' => '.hidden rule']]]],
			configuration: 'c'
		);

		$this->assertSame(
			[ConfigurationDirectoryCodec::INDEX_FILE, 'rules/-.json', 'rules/hidden-rule.json'],
			array_keys($split['files'])
		);

	}//end testUnusableSlugsGetASafeFileName()

	/**
	 * No slug can name a file outside its component directory: every name is one segment of safe characters that is not `.` or `..` and does not start with a dot.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-a-configuration-export-carries-its-member-flows
	 */
	public function testNoSlugCanTraverseOutOfItsDirectory(): void {
		$slugs = ['..', '../x', 'a/../../b', '.hidden', '\\', '..\\..\\etc', "a\0b", "\0", '%2e%2e%2f', '%2e%2e/%2e%2e/etc/passwd', '/etc/passwd', '.', ''];
		$directory = sys_get_temp_dir().'/integriq-traversal-'.bin2hex(random_bytes(4));
		mkdir($directory);
		$real = (string) realpath($directory);
		foreach ($slugs as $slug) {
			$split = $this->codec->split(document: ['components' => ['rules' => ['k' => ['slug' => $slug, 'name' => 'n']]]], configuration: 'c');
			$paths = array_values(array_diff(array_keys($split['files']), [ConfigurationDirectoryCodec::INDEX_FILE]));
			$this->assertCount(1, $paths);
			$path = $paths[0];
			$this->assertMatchesRegularExpression('#^rules/[A-Za-z0-9_-][A-Za-z0-9._-]*\.json$#D', $path, 'slug '.json_encode($slug));
			$this->assertNotContains(substr($path, strlen('rules/'), -strlen('.json')), ['.', '..', '']);

			$this->codec->writeDirectory(directory: $directory, files: $split['files']);
			$this->assertStringStartsWith($real.'/rules/', (string) realpath($directory.'/'.$path));
		}

		array_map('unlink', glob($directory.'/rules/*') ?: []);
		rmdir($directory.'/rules');
		unlink($directory.'/'.ConfigurationDirectoryCodec::INDEX_FILE);
		rmdir($directory);

	}//end testNoSlugCanTraverseOutOfItsDirectory()

	/**
	 * An index entry that is not a scalar is refused as an empty path.
	 *
	 * @return void
	 */
	public function testANonScalarIndexEntryIsRefused(): void {
		$index = json_encode(['configuration' => 'c', 'files' => ['jobs' => [['nested']]], 'format' => 1]);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The index lists "" under jobs, outside jobs/<name>.json.');
		$this->codec->join(files: [ConfigurationDirectoryCodec::INDEX_FILE => $index]);

	}//end testANonScalarIndexEntryIsRefused()

	/**
	 * Writing over a path that is a file where a directory is needed fails loudly.
	 *
	 * @return void
	 */
	public function testAnUncreatableDirectoryIsReported(): void {
		$blocker = tempnam(sys_get_temp_dir(), 'integriq-codec-');
		try {
			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage('Cannot create directory '.$blocker.'/jobs.');
			@$this->codec->writeDirectory(directory: $blocker, files: ['jobs/a.json' => "{}\n"]);
		} finally {
			unlink($blocker);
		}

	}//end testAnUncreatableDirectoryIsReported()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A file that cannot be written fails loudly, naming the file.
	 *
	 * @return void
	 */
	public function testAnUnwritableFileIsReported(): void {
		$directory = sys_get_temp_dir().'/integriq-codec-'.bin2hex(random_bytes(6));
		FunctionShadow::override(
			'file_put_contents',
			static fn (array $args, callable $real): int|false => str_starts_with((string)$args[0], $directory) ? false : $real(...$args)
		);
		try {
			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage('Cannot write '.$directory.'/jobs/a.json.');
			$this->codec->writeDirectory(directory: $directory, files: ['jobs/a.json' => "{}\n"]);
		} finally {
			@rmdir($directory.'/jobs');
			@rmdir($directory);
		}

	}//end testAnUnwritableFileIsReported()

	/**
	 * A component folder glob() cannot list reads as empty; the index is still read.
	 *
	 * @return void
	 */
	public function testAnUnlistableComponentFolderReadsAsEmpty(): void {
		$directory = sys_get_temp_dir().'/integriq-codec-'.bin2hex(random_bytes(6));
		mkdir($directory.'/jobs', 0o700, true);
		file_put_contents($directory.'/'.ConfigurationDirectoryCodec::INDEX_FILE, "{}\n");
		file_put_contents($directory.'/jobs/a.json', "{\"a\":1}\n");
		try {
			$this->assertSame(
				[ConfigurationDirectoryCodec::INDEX_FILE => "{}\n", 'jobs/a.json' => "{\"a\":1}\n"],
				$this->codec->readDirectory(directory: $directory)
			);

			FunctionShadow::override('glob', static fn (): bool => false);

			$this->assertSame(
				[ConfigurationDirectoryCodec::INDEX_FILE => "{}\n"],
				$this->codec->readDirectory(directory: $directory)
			);
		} finally {
			unlink($directory.'/jobs/a.json');
			unlink($directory.'/'.ConfigurationDirectoryCodec::INDEX_FILE);
			rmdir($directory.'/jobs');
			rmdir($directory);
		}

	}//end testAnUnlistableComponentFolderReadsAsEmpty()
}//end class

<?php

/**
 * An uploaded configuration is read as a JSON file, a zip of a package folder, or the folder's files.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Configuration;

use InvalidArgumentException;
use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Configuration\ConfigurationUpload;
use OCA\Integriq\Service\Security\SecretRedactorInterface;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Tests for ConfigurationUpload.
 */
final class ConfigurationUploadTest extends TestCase {
	/**
	 * Temporary files to remove after each test.
	 *
	 * @var list<string>
	 */
	private array $temporary = [];

	/**
	 * Remove the temporary files.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->temporary as $path) {
			if (is_file($path) === true) {
				unlink($path);
			}
		}

		$this->temporary = [];
	}//end tearDown()

	/**
	 * A small package: its index and one source.
	 *
	 * @return array<string, string> Content by path inside the package folder.
	 */
	private static function package(): array {
		return [
			ConfigurationDirectoryCodec::INDEX_FILE => (string) json_encode(
				['configuration' => [], 'files' => ['sources' => ['sources/jira-api.json']], 'format' => ConfigurationDirectoryCodec::FORMAT]
			),
			'sources/jira-api.json'                 => '{"slug":"jira-api","name":"Jira"}',
		];
	}//end package()

	/**
	 * The service over the real codec.
	 *
	 * @return ConfigurationUpload
	 */
	private function upload(): ConfigurationUpload {
		return new ConfigurationUpload(new ConfigurationDirectoryCodec($this->createMock(SecretRedactorInterface::class)));
	}//end upload()

	/**
	 * A temporary file with the given content.
	 *
	 * @param string $content The content.
	 *
	 * @return string The path.
	 */
	private function file(string $content): string {
		$path = (string) tempnam(sys_get_temp_dir(), 'integriq-upload-test-');
		file_put_contents($path, $content);
		$this->temporary[] = $path;
		return $path;
	}//end file()

	/**
	 * A zip holding the given files.
	 *
	 * @param array<string, string> $files Content by path in the archive.
	 *
	 * @return string The zip's path.
	 */
	private function zip(array $files): string {
		$path = $this->file('');
		$zip  = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		foreach ($files as $name => $content) {
			$zip->addFromString($name, $content);
		}

		$zip->close();
		return $path;
	}//end zip()

	/**
	 * The joined document of the small package.
	 *
	 * @return array<string, mixed>
	 */
	private static function joinedPackage(): array {
		return ['components' => ['sources' => ['jira-api' => ['slug' => 'jira-api', 'name' => 'Jira']], 'mappings' => [], 'rules' => [], 'endpoints' => [], 'synchronizations' => [], 'jobs' => []]];
	}//end joinedPackage()

	/**
	 * One JSON file is the document, as before.
	 *
	 * @return void
	 */
	public function testAJsonFileIsTheDocument(): void {
		$document = $this->upload()->document(upload: ['tmp_name' => $this->file('{"components":{"sources":{}}}'), 'name' => 'config.json']);

		self::assertSame(['components' => ['sources' => []]], $document);
	}//end testAJsonFileIsTheDocument()

	/**
	 * A file that is no JSON object, or cannot be read, is no document.
	 *
	 * @return void
	 */
	public function testAnUnreadableOrNonJsonFileIsNoDocument(): void {
		self::assertNull($this->upload()->document(upload: ['tmp_name' => $this->file('not json'), 'name' => 'x.json']));
		self::assertNull($this->upload()->document(upload: ['tmp_name' => sys_get_temp_dir().'/integriq-no-such-upload', 'name' => 'x.json']));
	}//end testAnUnreadableOrNonJsonFileIsNoDocument()

	/**
	 * A zip of the package folder, with the folder itself at its top, is joined like the folder.
	 *
	 * @return void
	 */
	public function testAZipOfThePackageFolderIsJoined(): void {
		$files = [];
		foreach (self::package() as $path => $content) {
			$files['jira-package/'.$path] = $content;
		}

		$files['jira-package/README.md'] = '# not read';
		$document = $this->upload()->document(upload: ['tmp_name' => $this->zip(files: $files), 'name' => 'jira-package.zip']);

		self::assertSame(self::joinedPackage(), $document);
	}//end testAZipOfThePackageFolderIsJoined()

	/**
	 * The files of a chosen folder (multi-file upload with their relative paths) are joined.
	 *
	 * @return void
	 */
	public function testTheFilesOfAChosenFolderAreJoined(): void {
		$upload = ['name' => [], 'full_path' => [], 'tmp_name' => []];
		foreach (self::package() as $path => $content) {
			$upload['name'][]      = basename($path);
			$upload['full_path'][] = 'jira-package/'.$path;
			$upload['tmp_name'][]  = $this->file($content);
		}

		self::assertSame(self::joinedPackage(), $this->upload()->document(upload: $upload));
	}//end testTheFilesOfAChosenFolderAreJoined()

	/**
	 * A zip without the package index is refused with a reason, not read as an empty document.
	 *
	 * @return void
	 */
	public function testAZipWithoutAnIndexIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(ConfigurationDirectoryCodec::INDEX_FILE);

		$this->upload()->document(upload: ['tmp_name' => $this->zip(files: ['sources/jira-api.json' => '{}']), 'name' => 'x.zip']);
	}//end testAZipWithoutAnIndexIsRefused()

	/**
	 * A file outside the folder that holds the index is not part of the package.
	 *
	 * @return void
	 */
	public function testOnlyTheIndexFolderIsRead(): void {
		$files = self::package();
		$files = ['pkg/'.ConfigurationDirectoryCodec::INDEX_FILE => $files[ConfigurationDirectoryCodec::INDEX_FILE], 'other/sources/jira-api.json' => '{"slug":"jira-api"}'];

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('sources/jira-api.json');

		$this->upload()->document(upload: ['tmp_name' => $this->zip(files: $files), 'name' => 'x.zip']);
	}//end testOnlyTheIndexFolderIsRead()
}//end class

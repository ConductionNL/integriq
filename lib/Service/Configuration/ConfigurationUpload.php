<?php

/**
 * Turns an uploaded configuration into one document: a JSON file, a zip of a package folder, or the folder's files.
 *
 * A configuration package ships as a folder (`integriq-configuration.json` plus one
 * file per entity, ADR-037 style). The import screen and API took one JSON
 * document only, while the package READMEs say "choose the folder or a zip". This
 * reads all three shapes and joins a folder through
 * {@see ConfigurationDirectoryCodec::join()}, so the import sees the same document
 * as `occ integriq:configuration:import <directory>`.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Configuration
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
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Configuration;

use InvalidArgumentException;
use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Synchronization\ZipArchiveMembers;
use RuntimeException;

/**
 * Reads an uploaded configuration in any of its three shapes.
 *
 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
 */
class ConfigurationUpload {
	/**
	 * Constructor.
	 *
	 * @param ConfigurationDirectoryCodec $codec The folder codec that joins the files.
	 * @param ZipArchiveMembers           $zip   The bounded zip reader.
	 */
	public function __construct(
		private readonly ConfigurationDirectoryCodec $codec,
		private readonly ZipArchiveMembers $zip = new ZipArchiveMembers(),
	) {
	}//end __construct()

	/**
	 * The document an upload holds, or null when nothing readable was uploaded.
	 *
	 * @param array<string, mixed> $upload The `$_FILES` entry: one file, or `name[]`/`tmp_name[]` for several.
	 *
	 * @return array<string, mixed>|null The document.
	 *
	 * @throws InvalidArgumentException When a folder or zip is not a configuration package.
	 *
	 * @spec openspec/changes/archive/2026-11-30-platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
	 */
	public function document(array $upload): ?array {
		$tmpNames = ($upload['tmp_name'] ?? null);
		if (is_array($tmpNames) === true) {
			return $this->joined(files: $this->uploadedFiles(upload: $upload));
		}

		return $this->documentOf(bytes: self::read(path: $tmpNames));
	}//end document()

	/**
	 * The document one uploaded file holds: a zip of a package, or a JSON document.
	 *
	 * @param string $bytes The file's content.
	 *
	 * @return array<string, mixed>|null The document, null when it is empty or no JSON object.
	 *
	 * @throws InvalidArgumentException When a zip is not a configuration package.
	 */
	private function documentOf(string $bytes): ?array {
		if ($this->zip->looksLikeZip(bytes: $bytes) === true) {
			return $this->joined(files: $this->zippedFiles(bytes: $bytes));
		}

		$decoded = json_decode($bytes, true);
		if (is_array($decoded) === false) {
			return null;
		}

		return $decoded;
	}//end documentOf()

	/**
	 * The JSON files of a zip, by their path in the archive.
	 *
	 * @param string $bytes The zip.
	 *
	 * @return array<string, string> Content by path.
	 *
	 * @throws InvalidArgumentException When the archive cannot be read.
	 */
	private function zippedFiles(string $bytes): array {
		try {
			$members = $this->zip->read(bytes: $bytes, pattern: '*.json');
		} catch (RuntimeException $exception) {
			throw new InvalidArgumentException(message: 'The zip could not be read: '.$exception->getMessage());
		}

		return array_column($members, 'body', 'name');
	}//end zippedFiles()

	/**
	 * The uploaded files by their path in the chosen folder.
	 *
	 * @param array<string, mixed> $upload The multi-file `$_FILES` entry.
	 *
	 * @return array<string, string> Content by path.
	 */
	private function uploadedFiles(array $upload): array {
		$paths = (array) ($upload['full_path'] ?? $upload['name'] ?? []);
		$files = [];
		foreach ((array) $upload['tmp_name'] as $index => $tmpName) {
			$path = (string) ($paths[$index] ?? '');
			if ($path !== '') {
				$files[$path] = self::read(path: $tmpName);
			}
		}

		return $files;
	}//end uploadedFiles()

	/**
	 * Join a package's files, read relative to the folder that holds its index.
	 *
	 * @param array<string, string> $files Content by path, as uploaded or zipped.
	 *
	 * @return array<string, mixed> The document.
	 *
	 * @throws InvalidArgumentException When no index is among the files, or join() refuses them.
	 */
	private function joined(array $files): array {
		$index = $this->indexPath(paths: array_keys($files));
		$root  = substr($index, 0, (strlen($index) - strlen(ConfigurationDirectoryCodec::INDEX_FILE)));
		$own   = [];
		foreach ($files as $path => $content) {
			if (str_starts_with((string) $path, $root) === true) {
				$own[substr((string) $path, strlen($root))] = $content;
			}
		}

		return $this->codec->join(files: $own);
	}//end joined()

	/**
	 * The content of an uploaded temporary file, '' when there is none or it cannot be read.
	 *
	 * @param mixed $path The temporary path.
	 *
	 * @return string
	 */
	private static function read(mixed $path): string {
		if (is_string($path) === false || is_file($path) === false || is_readable($path) === false) {
			return '';
		}

		return (string) file_get_contents($path);
	}//end read()

	/**
	 * The path of the package index: the shallowest file with the index name.
	 *
	 * @param list<int|string> $paths The file paths.
	 *
	 * @return string The index path.
	 *
	 * @throws InvalidArgumentException When no file is the index.
	 */
	private function indexPath(array $paths): string {
		$found = array_filter(
			array_map('strval', $paths),
			static fn (string $path): bool => basename($path) === ConfigurationDirectoryCodec::INDEX_FILE
		);
		usort($found, static fn (string $a, string $b): int => (substr_count($a, '/') <=> substr_count($b, '/')));
		if ($found === []) {
			throw new InvalidArgumentException(
				message: 'The folder or zip has no '.ConfigurationDirectoryCodec::INDEX_FILE.', so it is not a configuration package.'
			);
		}

		return $found[0];
	}//end indexPath()
}//end class

<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Security\SecretRedactorInterface;
use PHPUnit\Framework\TestCase;

/**
 * The github-app source ships as a package the import screen and config:import accept,
 * so the github-issues package's `preferSource: github-app` resolves once it is installed.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#requirement-the-github-app-source-installs-as-a-package
 */
final class GitHubAppPackageTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../configurations/github-app/';

	/**
	 * The package's files, keyed by their path in the package.
	 *
	 * @return array<string, string>
	 */
	private static function files(): array {
		$files = [];
		foreach (array_merge([self::ROOT . ConfigurationDirectoryCodec::INDEX_FILE], glob(self::ROOT . '*/*.json')) as $path) {
			$files[substr($path, strlen(self::ROOT))] = (string) file_get_contents($path);
		}

		return $files;
	}//end files()

	/**
	 * The package joins and holds exactly the github-app source.
	 *
	 * @return void
	 */
	public function testThePackageJoinsToTheGitHubAppSource(): void {
		$codec  = new ConfigurationDirectoryCodec(sensitiveFields: $this->createMock(originalClassName: SecretRedactorInterface::class));
		$joined = $codec->join(files: self::files())['components'];

		self::assertSame(expected: ['github-app'], actual: array_keys($joined['sources']));
		self::assertSame(
			expected: 'signedJwtExchange',
			actual: $joined['sources']['github-app']['configuration']['authentication']['type']
		);
	}//end testThePackageJoinsToTheGitHubAppSource()

	/**
	 * Every file on disk is listed in the index, so nothing is left out of an import.
	 *
	 * @return void
	 */
	public function testTheIndexListsEveryFile(): void {
		$index  = json_decode(self::files()[ConfigurationDirectoryCodec::INDEX_FILE], true);
		$listed = array_merge(...array_values($index['files']));
		$onDisk = array_keys(self::files());
		sort($listed);

		self::assertSame(expected: 'github-app', actual: $index['configuration']);
		self::assertSame(
			expected: array_values(array_diff($onDisk, [ConfigurationDirectoryCodec::INDEX_FILE])),
			actual: $listed
		);
	}//end testTheIndexListsEveryFile()
}//end class

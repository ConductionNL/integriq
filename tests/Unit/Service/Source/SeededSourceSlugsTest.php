<?php

/**
 * Unit tests for SeededSourceSlugs.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Source
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Source;

use OCA\Integriq\Service\Source\SeededSourceSlugs;
use PHPUnit\Framework\TestCase;

/**
 * The seeded slugs are the template slugs of the sets a fragment used to seed, never of saas, nextcloud or backoffice.
 */
class SeededSourceSlugsTest extends TestCase {

	/**
	 * A temporary template directory.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Build a template directory with seeded and never-seeded sets.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/seeded-slugs-' . bin2hex(random_bytes(4));
		$this->template(set: 'messaging', slug: 'twilio-sms');
		$this->template(set: 'messaging', slug: 'cmcom-sms');
		$this->template(set: 'language', slug: 'deepl');
		$this->template(set: 'language', slug: 'deepl');
		$this->template(set: 'saas', slug: 'salesforce');
		$this->template(set: 'nextcloud', slug: 'nextcloud-files');
		$this->template(set: 'backoffice', slug: 'exact-online');
		$this->template(set: 'hr', slug: 'afas-profit');
		file_put_contents($this->root . '/messaging/broken.json', '{"x-template": {"slug": ""}}');
		file_put_contents($this->root . '/README.md', 'not a set');
	}//end setUp()

	/**
	 * Remove the temporary directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach (glob($this->root . '/*/*') as $file) {
			unlink($file);
		}

		foreach (glob($this->root . '/*') as $entry) {
			if (is_dir($entry) === true) {
				rmdir($entry);
				continue;
			}

			unlink($entry);
		}

		rmdir($this->root);
	}//end tearDown()

	/**
	 * Write one template file.
	 *
	 * @param string $set  The set directory.
	 * @param string $slug The template slug.
	 *
	 * @return void
	 */
	private function template(string $set, string $slug): void {
		if (is_dir($this->root . '/' . $set) === false) {
			mkdir($this->root . '/' . $set, 0777, true);
		}

		$name = $slug . '-' . bin2hex(random_bytes(2)) . '.json';
		file_put_contents($this->root . '/' . $set . '/' . $name, json_encode(['x-template' => ['slug' => $slug], 'source' => []]));
	}//end template()

	/**
	 * Only the moved sets count, each slug once, sorted; a template without a slug is skipped, and a set added later (hr) is not eligible.
	 *
	 * @return void
	 */
	public function testOnlyTheSetsAFragmentSeededCount(): void {
		$slugs = (new SeededSourceSlugs(templateDirectory: $this->root))->slugs();

		$this->assertSame(expected: ['cmcom-sms', 'deepl', 'twilio-sms'], actual: $slugs);
	}//end testOnlyTheSetsAFragmentSeededCount()

	/**
	 * The shipped catalogue names the moved messaging templates and none of the saas ones.
	 *
	 * @return void
	 */
	public function testTheShippedCatalogueNamesTheMovedTemplates(): void {
		$slugs = (new SeededSourceSlugs())->slugs();

		$this->assertContains(needle: 'smtp-mail', haystack: $slugs);
		$this->assertContains(needle: 'twilio-sms', haystack: $slugs);
		foreach (glob(dirname(__DIR__, 4) . '/lib/Settings/connector-templates/saas/*.json') as $file) {
			$slug = json_decode((string)file_get_contents($file), true)['x-template']['slug'] ?? null;
			$this->assertNotContains(needle: $slug, haystack: $slugs, message: 'a saas template was never seeded: ' . basename($file));
		}
	}//end testTheShippedCatalogueNamesTheMovedTemplates()
}//end class

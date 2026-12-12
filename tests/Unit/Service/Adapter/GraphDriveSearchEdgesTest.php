<?php

/**
 * GraphDriveSearch on failing answers, unsafe handles and unusable files.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter;

use OCA\Integriq\Service\Adapter\Saas\GraphDriveSearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The refusals of answer(), itemPath() and file().
 */
#[CoversClass(GraphDriveSearch::class)]
final class GraphDriveSearchEdgesTest extends TestCase {

	/**
	 * A non-2xx, non-auth status is a failed search, keeping earlier notices.
	 *
	 * @return void
	 */
	public function testAServerErrorIsAFailedSearch(): void {
		$answer = (new GraphDriveSearch())->answer(response: ['status' => 502, 'body' => '{}'], sourceSlug: 'm365', limit: 10, notices: ['earlier']);

		$this->assertSame(['hits' => [], 'moreCount' => 0, 'notices' => ['earlier', 'search-failed']], $answer);
	}//end testAServerErrorIsAFailedSearch()

	/**
	 * A dot segment in a handle names no item.
	 *
	 * @return void
	 */
	public function testADotSegmentNamesNoItem(): void {
		$search = new GraphDriveSearch();

		$this->assertNull($search->itemPath(handle: 'driveItem:..:item'));
		$this->assertNull($search->itemPath(handle: 'driveItem:drive:.'));
		$this->assertSame('/v1.0/drives/d%201/items/i', $search->itemPath(handle: 'driveItem:d 1:i'));
	}//end testADotSegmentNamesNoItem()

	/**
	 * Metadata that is not JSON, or names no usable file, is no file; a good one keeps its mime type.
	 *
	 * @return void
	 */
	public function testUnusableMetadataIsNoFile(): void {
		$search = new GraphDriveSearch();
		$content = ['status' => 200, 'body' => 'bytes'];

		$this->assertNull($search->file(meta: ['status' => 404], content: $content));
		$this->assertNull($search->file(meta: ['status' => 200, 'body' => 'not json'], content: $content));
		$this->assertNull($search->file(meta: ['status' => 200, 'body' => '{"name":".."}'], content: $content));
		$this->assertSame(
			['fileName' => 'a.pdf', 'mimeType' => 'application/pdf', 'content' => 'bytes'],
			$search->file(meta: ['status' => 200, 'body' => '{"name":"x/a.pdf","file":{"mimeType":"application/pdf"}}'], content: $content)
		);
	}//end testUnusableMetadataIsNoFile()
	/**
	 * A hit whose size is not a whole number carries no size.
	 *
	 * @return void
	 */
	public function testANonIntegerSizeIsNoSize(): void {
		$body = (string)json_encode(['value' => [['hitsContainers' => [['total' => 3, 'hits' => [['resource' => ['id' => 'i', 'name' => 'n', 'size' => '12', 'parentReference' => ['driveId' => 'd']]]]]]]]]);

		$answer = (new GraphDriveSearch())->answer(response: ['status' => 200, 'body' => $body], sourceSlug: 'm365', limit: 10, notices: []);

		$this->assertSame('driveItem:d:i', $answer['hits'][0]['remoteId']);
		$this->assertArrayHasKey('sizeBytes', $answer['hits'][0]);
		$this->assertNull($answer['hits'][0]['sizeBytes']);
		$this->assertSame(2, $answer['moreCount']);
	}//end testANonIntegerSizeIsNoSize()
}//end class

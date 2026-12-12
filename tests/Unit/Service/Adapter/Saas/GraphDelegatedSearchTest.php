<?php

/**
 * Unit tests for GraphDelegatedSearch answer handling.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas;

use OCA\Integriq\Service\Adapter\Saas\GraphDelegatedSearch;
use OCA\Integriq\Service\Adapter\Saas\TeamsThreadReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Failed answers and the chat handle fallbacks.
 */
#[CoversClass(GraphDelegatedSearch::class)]
class GraphDelegatedSearchTest extends TestCase {

	/**
	 * A non-2xx answer other than a refusal is a failed search.
	 *
	 * @return void
	 */
	public function testAServerErrorIsAFailedSearch(): void {
		$this->assertSame(
			['hits' => [], 'total' => 0, 'notice' => 'search-failed'],
			(new GraphDelegatedSearch())->answer(['status' => 502, 'body' => '{}'], 'm365')
		);
	}//end testAServerErrorIsAFailedSearch()

	/**
	 * A channel message without a reply-to is its own thread root; a message
	 * without channel or chat keeps a plain handle.
	 *
	 * @return void
	 */
	public function testChatHandlesFallBack(): void {
		$body = [
			'value' => [
				[
					'hitsContainers' => [
						[
							'total' => 2,
							'hits' => [
								['resource' => ['@odata.type' => '#microsoft.graph.chatMessage', 'id' => 'm1', 'channelIdentity' => ['teamId' => 't1', 'channelId' => 'c1']]],
								['resource' => ['@odata.type' => '#microsoft.graph.chatMessage', 'id' => 'm2']],
							],
						],
					],
				],
			],
		];

		$answer = (new GraphDelegatedSearch())->answer(['status' => 200, 'body' => json_encode($body)], 'm365');

		$this->assertSame(2, $answer['total']);
		$this->assertSame(TeamsThreadReader::HANDLE_PREFIX . 'channel:t1:c1:m1:m1', $answer['hits'][0]['remoteId']);
		$this->assertSame('chatMessage:m2', $answer['hits'][1]['remoteId']);
	}//end testChatHandlesFallBack()
}//end class

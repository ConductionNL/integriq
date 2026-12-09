<?php

/**
 * Unit tests for TeamsThreadReader failure paths.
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

use OCA\Integriq\Service\Adapter\Saas\TeamsThreadReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Non-Teams handles, failed Graph answers and malformed members.
 */
#[CoversClass(TeamsThreadReader::class)]
class TeamsThreadReaderTail2Test extends TestCase {

	/**
	 * A transport answering from a path => response map; unknown paths are a 500.
	 *
	 * @param array<string,array{status:int,body:string}|null> $routes The answers.
	 * @param array<int,string>                                $asked  The paths asked, by reference.
	 *
	 * @return callable The transport.
	 */
	private function transport(array $routes, array &$asked=[]): callable {
		return function (string $path) use ($routes, &$asked): ?array {
			$asked[] = $path;
			if (array_key_exists($path, $routes) === true) {
				return $routes[$path];
			}

			return ['status' => 500, 'body' => ''];
		};
	}//end transport()

	/**
	 * A 200 answer with a JSON body.
	 *
	 * @param array<string,mixed> $body The body.
	 *
	 * @return array{status:int,body:string} The answer.
	 */
	private function ok(array $body): array {
		return ['status' => 200, 'body' => (string)json_encode($body)];
	}//end ok()

	/**
	 * A handle that is not a Teams handle reads nothing.
	 *
	 * @return void
	 */
	public function testANonTeamsHandleIsNull(): void {
		$asked = [];
		$this->assertNull((new TeamsThreadReader())->read('chatMessage:slack:chat:c:m', 2, $this->transport([], $asked)));
		$this->assertSame([], $asked);
	}//end testANonTeamsHandleIsNull()

	/**
	 * A failed channel lookup is the thread's error, and replies are not read.
	 *
	 * @return void
	 */
	public function testAChannelLookupFailureIsReturned(): void {
		$base = '/v1.0/teams/t1/channels/c1';
		$asked = [];
		$answer = (new TeamsThreadReader())->read(
			TeamsThreadReader::HANDLE_PREFIX . 'channel:t1:c1:r1:m1',
			2,
			$this->transport([
				$base . '?$select=id,displayName' => ['status' => 404, 'body' => '{}'],
				$base . '/messages/r1' => $this->ok(['id' => 'r1']),
				$base . '/members' => $this->ok(['value' => []]),
			], $asked)
		);
		$this->assertSame(['error' => 'fetch-failed'], $answer);
		$this->assertCount(3, $asked);
	}//end testAChannelLookupFailureIsReturned()

	/**
	 * A refused replies page is the thread's error.
	 *
	 * @return void
	 */
	public function testARefusedRepliesPageIsReturned(): void {
		$base = '/v1.0/teams/t1/channels/c1';
		$answer = (new TeamsThreadReader())->read(
			TeamsThreadReader::HANDLE_PREFIX . 'channel:t1:c1:r1:m1',
			2,
			$this->transport([
				$base . '?$select=id,displayName' => $this->ok(['displayName' => 'General']),
				$base . '/messages/r1' => $this->ok(['id' => 'r1', 'messageType' => 'message']),
				$base . '/members' => $this->ok(['value' => []]),
				$base . '/messages/r1/replies?$top=50' => ['status' => 403, 'body' => ''],
			])
		);
		$this->assertSame(['error' => 'not-permitted'], $answer);
	}//end testARefusedRepliesPageIsReturned()

	/**
	 * A chat whose messages page fails (non-JSON body) is a failed fetch.
	 *
	 * @return void
	 */
	public function testAFailedChatMessagesPageIsReturned(): void {
		$base = '/v1.0/chats/c1';
		$answer = (new TeamsThreadReader())->read(
			TeamsThreadReader::HANDLE_PREFIX . 'chat:c1:m1',
			1,
			$this->transport([
				$base . '?$select=id,topic,chatType' => $this->ok(['topic' => 'T', 'chatType' => 'group']),
				$base . '/members' => $this->ok(['value' => []]),
				$base . '/messages?$top=50&$orderby=createdDateTime%20desc' => ['status' => 200, 'body' => 'not json'],
			])
		);
		$this->assertSame(['error' => 'fetch-failed'], $answer);
	}//end testAFailedChatMessagesPageIsReturned()

	/**
	 * Members that are not arrays are skipped; userId wins over id.
	 *
	 * @return void
	 */
	public function testNonArrayMembersAreSkipped(): void {
		$base = '/v1.0/chats/c1';
		$answer = (new TeamsThreadReader())->read(
			TeamsThreadReader::HANDLE_PREFIX . 'chat:c1:m1',
			0,
			$this->transport([
				$base . '?$select=id,topic,chatType' => $this->ok(['topic' => 'T', 'chatType' => 'group']),
				$base . '/members' => $this->ok(['value' => ['junk', ['userId' => 'u1', 'id' => 'x', 'displayName' => 'Ann'], ['id' => 'u2']]]),
				$base . '/messages?$top=50&$orderby=createdDateTime%20desc' => $this->ok([
					'value' => [['id' => 'm1', 'messageType' => 'message', 'createdDateTime' => '2026-01-01T00:00:00Z', 'body' => ['content' => 'hi']]],
				]),
			])
		);
		$this->assertSame(
			[['id' => 'u1', 'label' => 'Ann'], ['id' => 'u2', 'label' => '']],
			$answer['thread']['participants']
		);
		$this->assertTrue($answer['thread']['messages'][0]['isHit']);
	}//end testNonArrayMembersAreSkipped()
}//end class

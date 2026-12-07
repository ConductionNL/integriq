<?php

/**
 * Unit tests for TalkMessageSource where Talk's classes exist: search and fetch as the person.
 *
 * Talk is not installed in the unit test container, so each test runs in its own
 * process and declares Talk's three class names there (tests/fixtures/talk); the
 * instances the container hands out are plain doubles. TalkMessageSourceTest keeps
 * covering the Talk-absent paths in the shared process.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Chat
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/document-cms-connectors/spec.md#requirement-nextcloud-talk-is-a-searchable-source-as-the-requesting-person-req-dcc-011
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Chat;

use DateTime;
use OCA\Integriq\Event\DocumentConnectionRequestEvent;
use OCA\Integriq\Event\DocumentSearchRequestedEvent;
use OCA\Integriq\Service\Chat\IntegriqSearchQuery;
use OCA\Integriq\Service\Chat\TalkMessageSource;
use OCA\Integriq\Service\Chat\TalkSearchHits;
use OCA\Integriq\Service\Chat\TalkThreadReader;
use OCA\Integriq\Service\Chat\ThreadTranscript;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Talk is searched and read only as the person who asks.
 */
#[CoversClass(TalkMessageSource::class)]
#[UsesClass(TalkSearchHits::class)]
#[UsesClass(TalkThreadReader::class)]
#[UsesClass(ThreadTranscript::class)]
#[UsesClass(IntegriqSearchQuery::class)]
#[UsesClass(DocumentSearchRequestedEvent::class)]
#[UsesClass(DocumentConnectionRequestEvent::class)]
#[RunTestsInSeparateProcesses]
class TalkMessageSourceInstalledTest extends TestCase {

	private IAppManager&MockObject $apps;

	private ContainerInterface&MockObject $container;

	private IUserManager&MockObject $users;

	private ICommentsManager&MockObject $comments;

	/**
	 * Talk's services by class name, as the container resolves them.
	 *
	 * @var array<string,object>
	 */
	private array $talk = [];

	protected function setUp(): void {
		require_once __DIR__ . '/../../../fixtures/talk/talk-classes.php';

		$this->apps = $this->createMock(IAppManager::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->willReturnCallback(
			function (string $id): object {
				if (isset($this->talk[$id]) === false) {
					throw new RuntimeException('No ' . $id);
				}

				return $this->talk[$id];
			}
		);
		$this->users = $this->createMock(IUserManager::class);
		$this->comments = $this->createMock(ICommentsManager::class);
	}//end setUp()

	/**
	 * The source over the doubles, with Talk enabled or not.
	 *
	 * @param bool $enabled Whether Talk is enabled for anyone.
	 *
	 * @return TalkMessageSource
	 */
	private function source(bool $enabled = true): TalkMessageSource {
		$this->apps->method('isEnabledForAnyone')->with('spreed')->willReturn($enabled);
		return new TalkMessageSource($this->apps, $this->container, $this->users, $this->comments);
	}//end source()

	/**
	 * A search for these terms and limit by pjansen.
	 *
	 * @param string $terms The terms.
	 * @param int    $limit The limit.
	 *
	 * @return DocumentSearchRequestedEvent
	 */
	private static function search(string $terms = 'Stationsplein', int $limit = 10): DocumentSearchRequestedEvent {
		return new DocumentSearchRequestedEvent('dossiq', '', 'pjansen', $terms, null, null, [], $limit);
	}//end search()

	/**
	 * A search entry for message $id.
	 *
	 * @param string $id The message id.
	 *
	 * @return SearchResultEntry
	 */
	private static function entry(string $id): SearchResultEntry {
		$entry = new SearchResultEntry('', 'Project Stationsplein', 'text ' . $id, '/call/abc123');
		foreach (['conversation' => 'abc123', 'messageId' => $id, 'timestamp' => '1740992400'] as $key => $value) {
			$entry->addAttribute($key, $value);
		}

		return $entry;
	}//end entry()

	/**
	 * Talk's search provider, recording what it was asked.
	 *
	 * @param SearchResult|null $result The answer, or null to fail.
	 *
	 * @return object
	 */
	private function searchProvider(?SearchResult $result): object {
		$provider = new class ($result) {
			public array $asked = [];

			public function __construct(private ?SearchResult $result) {
			}

			public function search(IUser $user, $query): SearchResult {
				$this->asked[] = [$user, $query];
				if ($this->result === null) {
					throw new RuntimeException('Talk broke');
				}

				return $this->result;
			}
		};
		$this->talk[TalkMessageSource::SEARCH_CLASS] = $provider;

		return $provider;
	}//end searchProvider()

	public function testTalkIsAvailableOnlyWhenEnabledForAnyone(): void {
		self::assertTrue($this->source(true)->isAvailable());
	}//end testTalkIsAvailableOnlyWhenEnabledForAnyone()

	public function testDisabledTalkGivesANoticeAndIsNotAsked(): void {
		$this->users->expects(self::never())->method('get');
		$source = $this->source(false);

		self::assertFalse($source->isAvailable());
		self::assertSame(['hits' => [], 'moreCount' => 0, 'notices' => ['talk-not-installed']], $source->search(self::search()));
	}//end testDisabledTalkGivesANoticeAndIsNotAsked()

	public function testTheHitsAreSearchedAsThePersonAndCutToTheLimit(): void {
		$user = $this->createMock(IUser::class);
		$this->users->expects(self::once())->method('get')->with('pjansen')->willReturn($user);
		$provider = $this->searchProvider(SearchResult::complete('Messages', [self::entry('41'), self::entry('42'), self::entry('43')]));

		$answer = $this->source()->search(self::search('Stationsplein', 2));

		self::assertSame(['chatMessage:talk:abc123:41', 'chatMessage:talk:abc123:42'], array_column($answer['hits'], 'remoteId'));
		self::assertSame([0, []], [$answer['moreCount'], $answer['notices']]);
		self::assertCount(1, $provider->asked);
		self::assertSame($user, $provider->asked[0][0]);
		self::assertSame(['Stationsplein', 2], [$provider->asked[0][1]->getTerm(), $provider->asked[0][1]->getLimit()]);
	}//end testTheHitsAreSearchedAsThePersonAndCutToTheLimit()

	public function testAnUnknownPersonEmptyTermsOrNoLimitAskTalkNothing(): void {
		$provider = $this->searchProvider(SearchResult::complete('Messages', [self::entry('42')]));
		$this->users->method('get')->willReturnCallback(fn (string $id): ?IUser => $id === 'pjansen' ? $this->createMock(IUser::class) : null);
		$source = $this->source();
		$none = ['hits' => [], 'moreCount' => 0, 'notices' => []];

		self::assertSame($none, $source->search(self::search('   ')));
		self::assertSame($none, $source->search(self::search('x', 0)));
		self::assertSame($none, $source->search(new DocumentSearchRequestedEvent('dossiq', '', 'nobody', 'x')));
		self::assertSame([], $provider->asked);
	}//end testAnUnknownPersonEmptyTermsOrNoLimitAskTalkNothing()

	public function testAFailingTalkSearchGivesANotice(): void {
		$this->users->method('get')->willReturn($this->createMock(IUser::class));
		$this->searchProvider(null);

		self::assertSame(['hits' => [], 'moreCount' => 0, 'notices' => ['search-failed']], $this->source()->search(self::search()));
	}//end testAFailingTalkSearchGivesANotice()

	/**
	 * Talk's room manager answering for abc123 / pjansen.
	 *
	 * @param object|null $room The room, or null when pjansen is not a participant.
	 *
	 * @return void
	 */
	private function manager(?object $room): void {
		$this->talk[TalkMessageSource::MANAGER_CLASS] = new class ($room) {
			public function __construct(private ?object $room) {
			}

			public function getRoomForUserByToken(string $token, string $userId): object {
				if ($this->room === null || $token !== 'abc123' || $userId !== 'pjansen') {
					throw new RuntimeException('Room not found');
				}

				return $this->room;
			}
		};
	}//end manager()

	/**
	 * The room abc123, id 7.
	 *
	 * @return object
	 */
	private static function room(): object {
		return new class {
			public function getId(): int {
				return 7;
			}

			public function getType(): int {
				return 2;
			}

			public function getDisplayName(string $userId): string {
				return 'Project Stationsplein';
			}
		};
	}//end room()

	public function testAPersonWhoLeftIsRefusedBeforeAnyMessageIsRead(): void {
		$this->manager(null);
		$this->comments->expects(self::never())->method(self::anything());

		self::assertSame(['error' => 'not-a-participant'], $this->source()->fetch('chatMessage:talk:abc123:42', 'pjansen', 3));
	}//end testAPersonWhoLeftIsRefusedBeforeAnyMessageIsRead()

	public function testAMessageThatIsNotInTheRoomIsNotFetched(): void {
		$this->manager(self::room());
		$this->comments->expects(self::once())->method('get')->with('42')->willThrowException(new NotFoundException());

		self::assertNull($this->source()->fetch('chatMessage:talk:abc123:42', 'pjansen', 0));
	}//end testAMessageThatIsNotInTheRoomIsNotFetched()

	public function testAHitIsFetchedWithItsThreadAsTranscript(): void {
		$this->manager(self::room());
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn('42');
		$comment->method('getObjectType')->willReturn('chat');
		$comment->method('getObjectId')->willReturn('7');
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getActorId')->willReturn('pjansen');
		$comment->method('getMessage')->willReturn('De tekening is binnen.');
		$comment->method('getCreationDateTime')->willReturn(new DateTime('2025-03-03T09:00:00+00:00'));
		$comment->method('getExpireDate')->willReturn(null);
		$this->comments->method('get')->with('42')->willReturn($comment);

		$answer = $this->source()->fetch('chatMessage:talk:abc123:42', 'pjansen', 0);

		self::assertSame(['chat-abc123.txt', 'text/plain'], [$answer['fileName'], $answer['mimeType']]);
		self::assertSame(['id' => 'abc123', 'name' => 'Project Stationsplein', 'kind' => 'group'], $answer['thread']['conversation']);
		self::assertSame('nextcloud-talk', $answer['thread']['platform']);
		self::assertSame(['42'], array_column($answer['thread']['messages'], 'id'));
		self::assertStringContainsString('De tekening is binnen.', $answer['content']);
	}//end testAHitIsFetchedWithItsThreadAsTranscript()

	public function testAHandleThatIsNotAMessageIsNotFetched(): void {
		$this->manager(self::room());
		$this->comments->expects(self::never())->method(self::anything());
		$source = $this->source();

		self::assertNull($source->fetch('chatMessage:talk:abc123:x42', 'pjansen', 0));
		self::assertNull($source->fetch('driveItem:d1:i1', 'pjansen', 0));
	}//end testAHandleThatIsNotAMessageIsNotFetched()
}//end class

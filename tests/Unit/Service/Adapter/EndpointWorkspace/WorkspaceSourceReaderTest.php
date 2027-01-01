<?php

/**
 * How WorkspaceSourceReader reads a workspace source's configuration and names the users of its entries.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\EndpointWorkspace;

use OCA\Integriq\Service\Adapter\EndpointWorkspace\WorkspaceAdapterSet;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\WorkspaceSourceReader;
use OCA\Integriq\Service\Adapter\EndpointWorkspace\WorkspaceUserMatcher;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-11-24-connectors-endpoint-workspace-adapters/specs/endpoint-workspace-connectors/spec.md#requirement-an-administrator-sees-the-sessions-or-devices-of-a-connected-workspace-manager-req-ewc-008
 */
#[CoversClass(WorkspaceSourceReader::class)]
final class WorkspaceSourceReaderTest extends TestCase {

	/**
	 * The OpenRegister object service the source is read through.
	 *
	 * @var OrObjectService&MockObject
	 */
	private OrObjectService $objectService;

	/**
	 * The adapter set the kind and entries are asked from.
	 *
	 * @var WorkspaceAdapterSet&MockObject
	 */
	private WorkspaceAdapterSet $adapters;

	/**
	 * The matcher that maps an entry onto a Nextcloud user.
	 *
	 * @var WorkspaceUserMatcher&MockObject
	 */
	private WorkspaceUserMatcher $users;

	/**
	 * The reader under test.
	 *
	 * @var WorkspaceSourceReader
	 */
	private WorkspaceSourceReader $reader;

	/**
	 * Wire the reader on mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(OrObjectService::class);
		$this->adapters = $this->createMock(WorkspaceAdapterSet::class);
		$this->users = $this->createMock(WorkspaceUserMatcher::class);
		$this->reader = new WorkspaceSourceReader(
			objectService: $this->objectService,
			adapters: $this->adapters,
			users: $this->users,
		);
	}//end setUp()

	/**
	 * A source object of the given body.
	 *
	 * @param array<string, mixed> $body The object's body.
	 *
	 * @return ObjectEntity
	 */
	private function sourceWith(array $body): ObjectEntity {
		$source = new ObjectEntity();
		$source->setObject($body);
		return $source;
	}//end sourceWith()

	/**
	 * The source is read from the integriq register's source schema, past RBAC and multitenancy, and its configuration answered.
	 *
	 * @return void
	 */
	public function testConfigurationOfAnswersTheSourcesConfiguration(): void {
		$this->objectService->expects($this->once())
			->method('find')
			->with(
				'src-1',
				$this->callback(
					static fn (ObjectFindOptions $options): bool => $options->register === 'integriq' && $options->schema === 'source'
				),
				false,
				false,
			)
			->willReturn($this->sourceWith(['configuration' => ['adapter' => 'intune', 'tenant' => 't-1']]));

		self::assertSame(
			expected: ['adapter' => 'intune', 'tenant' => 't-1'],
			actual: $this->reader->configurationOf(id: 'src-1'),
		);
	}//end testConfigurationOfAnswersTheSourcesConfiguration()

	/**
	 * A source that does not exist answers null, not an empty configuration.
	 *
	 * @return void
	 */
	public function testConfigurationOfAnswersNullForAMissingSource(): void {
		$this->objectService->method('find')->willThrowException(new DoesNotExistException('gone'));

		self::assertNull($this->reader->configurationOf(id: 'missing'));
	}//end testConfigurationOfAnswersNullForAMissingSource()

	/**
	 * A find that answers no entity answers null as well.
	 *
	 * @return void
	 */
	public function testConfigurationOfAnswersNullWhenNoEntityComesBack(): void {
		$this->objectService->method('find')->willReturn(null);

		self::assertNull($this->reader->configurationOf(id: 'src-1'));
	}//end testConfigurationOfAnswersNullWhenNoEntityComesBack()

	/**
	 * A source without a configuration, or with one that is not a map, answers an empty configuration.
	 *
	 * @return void
	 */
	public function testConfigurationOfAnswersAnEmptyMapForAMissingOrMalformedConfiguration(): void {
		$this->objectService->method('find')->willReturnOnConsecutiveCalls(
			$this->sourceWith(['name' => 'no configuration']),
			$this->sourceWith(['configuration' => 'not a map']),
		);

		self::assertSame(expected: [], actual: $this->reader->configurationOf(id: 'a'));
		self::assertSame(expected: [], actual: $this->reader->configurationOf(id: 'b'));
	}//end testConfigurationOfAnswersAnEmptyMapForAMissingOrMalformedConfiguration()

	/**
	 * Kind and entries are the adapter set's answers, passed through with the same arguments.
	 *
	 * @return void
	 */
	public function testKindAndEntriesComeFromTheAdapterSet(): void {
		$this->adapters->expects($this->once())->method('kindOf')->with('intune')->willReturn('device');
		$this->adapters->expects($this->once())
			->method('entriesOf')
			->with('intune', ['tenant' => 't-1'])
			->willReturn([['id' => 'd-1']]);

		self::assertSame(expected: 'device', actual: $this->reader->kindOf(adapterId: 'intune'));
		self::assertSame(expected: [['id' => 'd-1']], actual: $this->reader->entriesOf(adapterId: 'intune', settings: ['tenant' => 't-1']));
	}//end testKindAndEntriesComeFromTheAdapterSet()

	/**
	 * Each entry gets the matched user and whether one was found, with the configuration's user mapping passed to the matcher.
	 *
	 * @return void
	 */
	public function testWithUsersNamesTheMatchedUserOfEachEntry(): void {
		$mapping = ['upn' => 'email'];
		$this->users->expects($this->exactly(2))
			->method('match')
			->willReturnCallback(
				static function (array $entry, array $mapping): ?array {
					self::assertSame(expected: ['upn' => 'email'], actual: $mapping);
					return $entry['id'] === 'd-1' ? ['uid' => 'alice', 'displayName' => 'Alice'] : null;
				}
			);

		$listed = $this->reader->withUsers(
			entries: [['id' => 'd-1'], ['id' => 'd-2']],
			configuration: ['userMapping' => $mapping],
		);

		self::assertSame(
			expected: [
				['id' => 'd-1', 'user' => ['uid' => 'alice', 'displayName' => 'Alice'], 'userFound' => true],
				['id' => 'd-2', 'user' => null, 'userFound' => false],
			],
			actual: $listed,
		);
	}//end testWithUsersNamesTheMatchedUserOfEachEntry()

	/**
	 * A user mapping that is missing or not a map reaches the matcher as an empty mapping.
	 *
	 * @return void
	 */
	public function testWithUsersPassesAnEmptyMappingWhenTheConfigurationHasNoUsableOne(): void {
		$seen = [];
		$this->users->method('match')->willReturnCallback(
			static function (array $entry, array $mapping) use (&$seen): ?array {
				$seen[] = $mapping;
				return null;
			}
		);

		$this->reader->withUsers(entries: [['id' => 'x']], configuration: []);
		$this->reader->withUsers(entries: [['id' => 'y']], configuration: ['userMapping' => 'broken']);

		self::assertSame(expected: [[], []], actual: $seen);
	}//end testWithUsersPassesAnEmptyMappingWhenTheConfigurationHasNoUsableOne()

	/**
	 * No entries list no rows and never ask the matcher.
	 *
	 * @return void
	 */
	public function testWithUsersOfNoEntriesIsEmpty(): void {
		$this->users->expects($this->never())->method('match');

		self::assertSame(expected: [], actual: $this->reader->withUsers(entries: [], configuration: ['userMapping' => []]));
	}//end testWithUsersOfNoEntriesIsEmpty()
}//end class

<?php

/**
 * Tests for the shared base of the intake connection settings controllers.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\IntakeConnectionSettingsController;
use OCA\Integriq\Controller\StoredConsumer;
use OCA\Integriq\Controller\SubmittedConnection;
use OCA\Integriq\Exception\DsoConnectionUnavailableException;
use OCA\Integriq\Service\Intake\IntakeGroupsInterface;
use OCA\Integriq\Service\Portal\PortalConnectionInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The base reads the stored consumer, answers 409 when the connection is ambiguous, saves a submitted
 * connection over the stored one (keeping a stored secret left blank), withdraws the previous account
 * from the intake group, and answers 400 with the reason when the save fails. It runs in a small
 * concrete subclass that exposes the protected steps.
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/tasks.md#task-4
 */
final class IntakeConnectionSettingsControllerTest extends TestCase {
	/**
	 * The connection.
	 *
	 * @var PortalConnectionInterface&MockObject
	 */
	private PortalConnectionInterface&MockObject $connection;

	/**
	 * The intake groups.
	 *
	 * @var IntakeGroupsInterface&MockObject
	 */
	private IntakeGroupsInterface&MockObject $groups;

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Build the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->connection = $this->createMock(originalClassName: PortalConnectionInterface::class);
		$this->groups = $this->createMock(originalClassName: IntakeGroupsInterface::class);
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);
	}//end setUp()

	/**
	 * A concrete controller whose text() answers "key:arg|arg" and whose config response says what it got.
	 *
	 * @return IntakeConnectionSettingsController
	 */
	private function controller(): IntakeConnectionSettingsController {
		return new class($this->createMock(originalClassName: IRequest::class), $this->connection, $this->createMock(originalClassName: IGroupManager::class), $this->groups, $this->createMock(originalClassName: IL10N::class), $this->logger) extends IntakeConnectionSettingsController {
			/**
			 * The intake group.
			 *
			 * @return string
			 */
			protected function intakeGroup(): string {
				return 'intake-test';
			}

			/**
			 * The consumer identity.
			 *
			 * @return array<string, string>
			 */
			protected function consumerIdentity(): array {
				return ['name' => 'Test intake', 'description' => 'For the test', 'authorizationType' => 'test-auth', 'secretKey' => 'secret'];
			}

			/**
			 * A readable stand-in for the translated text.
			 *
			 * @param string $key The text key.
			 * @param list<string> $args The arguments.
			 *
			 * @return string
			 */
			protected function text(string $key, array $args = []): string {
				return $key . ':' . implode('|', $args);
			}

			/**
			 * Say whether a consumer is configured.
			 *
			 * @param StoredConsumer $stored The stored consumer.
			 * @param bool $configured Whether one is configured.
			 *
			 * @return JSONResponse
			 */
			protected function configResponse(StoredConsumer $stored, bool $configured): JSONResponse {
				return new JSONResponse(['configured' => $configured]);
			}

			/**
			 * Expose readConfig().
			 *
			 * @return JSONResponse
			 */
			public function read(): JSONResponse {
				return $this->readConfig();
			}

			/**
			 * Expose store().
			 *
			 * @param SubmittedConnection $submitted The submitted connection.
			 *
			 * @return JSONResponse
			 */
			public function save(SubmittedConnection $submitted): JSONResponse {
				return $this->store(submitted: $submitted, warnings: ['w1'], answer: ['saved' => true]);
			}

			/**
			 * Expose accountRefusal().
			 *
			 * @param SubmittedConnection $submitted The submitted connection.
			 *
			 * @return JSONResponse|null
			 */
			public function refusalFor(SubmittedConnection $submitted): ?JSONResponse {
				$warnings = [];
				return $this->accountRefusal(submitted: $submitted, warnings: $warnings);
			}
		};
	}//end controller()

	/**
	 * A stored consumer with the given data and uuid.
	 *
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private static function consumer(array $data): ObjectEntity {
		$consumer = new ObjectEntity();
		$consumer->setObject($data);
		$consumer->setUuid('consumer-1');

		return $consumer;
	}//end consumer()

	/**
	 * An ambiguous connection answers 409 on read.
	 *
	 * @return void
	 */
	public function testReadAnswersConflictWhenTheConnectionIsAmbiguous(): void {
		$this->connection->method('findConsumer')->willThrowException(new DsoConnectionUnavailableException(reason: 'ambiguous', message: 'two consumers'));

		$response = $this->controller()->read();

		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $response->getStatus());
		$this->assertSame(expected: ['errors' => ['ambiguous:']], actual: $response->getData());
	}//end testReadAnswersConflictWhenTheConnectionIsAmbiguous()

	/**
	 * Read says whether a consumer is stored.
	 *
	 * @return void
	 */
	public function testReadSaysWhetherAConsumerIsStored(): void {
		$this->connection->method('findConsumer')->willReturnOnConsecutiveCalls(null, self::consumer(data: ['name' => 'x']));

		$this->assertSame(expected: ['configured' => false], actual: $this->controller()->read()->getData());
		$this->assertSame(expected: ['configured' => true], actual: $this->controller()->read()->getData());
	}//end testReadSaysWhetherAConsumerIsStored()

	/**
	 * A first save creates the consumer from the identity and the submitted trust.
	 *
	 * @return void
	 */
	public function testAFirstSaveCreatesTheConsumer(): void {
		$this->connection->method('findConsumer')->willReturn(null);
		$this->connection->expects($this->once())->method('saveConsumer')
			->with(
				[
					'name' => 'Test intake',
					'description' => 'For the test',
					'authorizationType' => 'test-auth',
					'authorizationConfiguration' => ['secret' => 's3', 'issuer' => 'me'],
					'userId' => '',
				],
				null
			)
			->willReturn(self::consumer(data: []));
		$this->groups->expects($this->never())->method('withdraw');

		$response = $this->controller()->save(submitted: new SubmittedConnection(trust: ['secret' => 's3', 'issuer' => 'me'], userId: ''));

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(
			expected: ['saved' => true, 'userId' => '', 'account' => ['state' => 'none', 'displayName' => ''], 'warnings' => ['w1']],
			actual: $response->getData()
		);
	}//end testAFirstSaveCreatesTheConsumer()

	/**
	 * Saving over a stored consumer keeps a blank secret, updates it in place and withdraws the old account.
	 *
	 * @return void
	 */
	public function testASaveOverAStoredConsumerKeepsABlankSecretAndWithdrawsTheOldAccount(): void {
		$stored = self::consumer(
			data: ['name' => 'Stored', 'authorizationConfiguration' => ['secret' => 'kept'], 'userId' => 'old-user']
		);
		$this->connection->method('findConsumer')->willReturn($stored);
		$this->connection->expects($this->once())->method('saveConsumer')
			->with(
				[
					'name' => 'Stored',
					'authorizationConfiguration' => ['secret' => 'kept'],
					'userId' => 'new-user',
					'authorizationType' => 'test-auth',
				],
				'consumer-1'
			)
			->willReturn($stored);
		$account = $this->createMock(originalClassName: IUser::class);
		$account->method('getDisplayName')->willReturn('New User');
		$this->connection->method('resolveAccount')->willReturn($account);
		$this->groups->expects($this->once())->method('withdraw')->with('intake-test', 'old-user');

		$response = $this->controller()->save(submitted: new SubmittedConnection(trust: ['secret' => ''], userId: 'new-user'));

		$this->assertSame(expected: ['state' => 'ok', 'displayName' => 'New User'], actual: $response->getData()['account']);
	}//end testASaveOverAStoredConsumerKeepsABlankSecretAndWithdrawsTheOldAccount()

	/**
	 * A failing save answers 400 with the reason and logs it.
	 *
	 * @return void
	 */
	public function testAFailingSaveAnswersBadRequestAndLogs(): void {
		$this->connection->method('findConsumer')->willReturn(null);
		$this->connection->method('saveConsumer')->willThrowException(new RuntimeException('register is read-only'));
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains('the connection was not saved'), ['exception' => 'register is read-only']);

		$response = $this->controller()->save(submitted: new SubmittedConnection(trust: ['secret' => 'x'], userId: ''));

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $response->getStatus());
		$this->assertSame(expected: ['errors' => ['saveFailed:register is read-only']], actual: $response->getData());
	}//end testAFailingSaveAnswersBadRequestAndLogs()

	/**
	 * An ambiguous connection answers 409 on save, and nothing is saved.
	 *
	 * @return void
	 */
	public function testSaveAnswersConflictWhenTheConnectionIsAmbiguous(): void {
		$this->connection->method('findConsumer')->willThrowException(new DsoConnectionUnavailableException(reason: 'ambiguous', message: 'two consumers'));
		$this->connection->expects($this->never())->method('saveConsumer');

		$response = $this->controller()->save(submitted: new SubmittedConnection(trust: ['secret' => 'x'], userId: ''));

		$this->assertSame(expected: Http::STATUS_CONFLICT, actual: $response->getStatus());
	}//end testSaveAnswersConflictWhenTheConnectionIsAmbiguous()

	/**
	 * Without an account there is nothing to refuse.
	 *
	 * @return void
	 */
	public function testNoAccountMeansNoRefusal(): void {
		$this->assertNull(actual: $this->controller()->refusalFor(submitted: new SubmittedConnection(trust: [], userId: '')));
	}//end testNoAccountMeansNoRefusal()
}//end class

<?php

/**
 * Tail unit tests for SubscriptionSigningDefaultListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/webhook-signing/spec.md#requirement-a-push-subscription-is-signed-unless-somebody-says-otherwise-req-sow-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\SubscriptionSigningDefaultListener;
use OCA\Integriq\Service\Subscriptions\SubscriptionSigningPolicyInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCP\EventDispatcher\Event;
use OCP\IL10N;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Foreign events, unresolvable register/schema, and a system save.
 *
 * @spec openspec/specs/webhook-signing/spec.md#requirement-a-push-subscription-is-signed-unless-somebody-says-otherwise-req-sow-001
 */
#[CoversClass(SubscriptionSigningDefaultListener::class)]
class SubscriptionSigningDefaultListenerTail2Test extends TestCase {

	/**
	 * A slug-bearing stand-in for a Register or Schema.
	 *
	 * @param string $slug The slug.
	 *
	 * @return object
	 */
	private static function slugged(string $slug): object {
		return new class($slug) {
			public function __construct(private string $slug) {
			}
			public function getSlug(): string {
				return $this->slug;
			}
		};

	}//end slugged()

	/**
	 * A push subscription entity.
	 *
	 * @return ObjectEntity
	 */
	private static function entity(): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setRegister(1);
		$entity->setSchema(2);
		$entity->setObject(['sink' => 'https://ontvanger.example.nl/hook', 'style' => 'push']);

		return $entity;

	}//end entity()

	/**
	 * An event that is neither a create nor an update is ignored.
	 *
	 * @return void
	 */
	public function testForeignEventIsIgnored(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->expects($this->never())->method('find');
		$policy = $this->createMock(SubscriptionSigningPolicyInterface::class);
		$policy->expects($this->never())->method('refuse');

		$listener = new SubscriptionSigningDefaultListener(
			policy: $policy,
			registerMapper: $registerMapper,
			schemaMapper: $this->createMock(SchemaMapper::class),
			userSession: $this->createMock(IUserSession::class),
			l10n: $this->createMock(IL10N::class),
			logger: $this->createMock(LoggerInterface::class),
		);

		$listener->handle(new Event());

	}//end testForeignEventIsIgnored()

	/**
	 * A register that cannot be resolved is not a subscription; it is logged and left alone.
	 *
	 * @return void
	 */
	public function testUnresolvableRegisterIsLeftAlone(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new RuntimeException('no register 1'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('debug')->with(
			'[integriq] signing default: could not resolve register/schema: no register 1'
		);
		$policy = $this->createMock(SubscriptionSigningPolicyInterface::class);
		$policy->expects($this->never())->method('refuse');

		$listener = new SubscriptionSigningDefaultListener(
			policy: $policy,
			registerMapper: $registerMapper,
			schemaMapper: $this->createMock(SchemaMapper::class),
			userSession: $this->createMock(IUserSession::class),
			l10n: $this->createMock(IL10N::class),
			logger: $logger,
		);

		$event = new ObjectCreatingEvent(self::entity());
		$listener->handle($event);

		$this->assertSame([], $event->getModifiedData());

	}//end testUnresolvableRegisterIsLeftAlone()

	/**
	 * A save without a user hands the policy an empty uid.
	 *
	 * @return void
	 */
	public function testSystemSaveUsesEmptyUid(): void {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willReturn(self::slugged(slug: 'integriq'));
		$schemaMapper = $this->createMock(SchemaMapper::class);
		$schemaMapper->method('find')->willReturn(self::slugged(slug: 'event_subscription'));
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$policy = $this->createMock(SubscriptionSigningPolicyInterface::class);
		$policy->method('refuse')->willReturn(null);
		$policy->expects($this->once())->method('settingsForNew')
			->with($this->anything(), '')
			->willReturn(['signed' => true]);
		$policy->method('forReading')->willReturn(['signingPosture' => 'signed']);

		$listener = new SubscriptionSigningDefaultListener(
			policy: $policy,
			registerMapper: $registerMapper,
			schemaMapper: $schemaMapper,
			userSession: $session,
			l10n: $this->createMock(IL10N::class),
			logger: $this->createMock(LoggerInterface::class),
		);

		$event = new ObjectCreatingEvent(self::entity());
		$listener->handle($event);

		$this->assertSame(
			['protocolSettings' => ['signed' => true], 'signingPosture' => 'signed', 'unsignedReason' => ''],
			$event->getModifiedData()
		);

	}//end testSystemSaveUsesEmptyUid()
}//end class

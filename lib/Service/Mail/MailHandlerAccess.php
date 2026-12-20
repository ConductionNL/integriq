<?php

/**
 * Integriq: a mailbox source's handler group reads the mail of that mailbox.
 *
 * Ruben's decision on integriq#2105 (8 Dec 2026): a mail-handler group per
 * mailbox source reads its mail. A mailbox source names its group in
 * `configuration.handlerGroup`; this writes one read rule per such source onto
 * the `mail_message` schema, `{"group": <handlerGroup>, "match": {"sourceId":
 * <source uuid>}}`, so a member of that group reads the messages of that
 * mailbox and of no other. Create, update and delete stay closed (the poll
 * writes as the engine), and a source without a handler group adds no rule:
 * its mail stays administrator-only, as the lockdown had it.
 *
 * The register import writes the `mail_message` block from
 * 99-mail-schemas-lockdown.json (read: nobody), so the rules are written again
 * after every import (ApplyMailHandlerAccess) and after every save or delete
 * of a mailbox source (MailHandlerAccessListener).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Service
 * @package  OCA\Integriq\Service\Mail
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Mail;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes the mailbox handler groups' read rules onto `mail_message`.
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
 */
class MailHandlerAccess {

	/**
	 * The configuration key a mailbox source names its handler group by.
	 *
	 * @var string
	 */
	public const HANDLER_GROUP = 'handlerGroup';

	/**
	 * The mail_message field that names the mailbox source a message came from.
	 *
	 * @var string
	 */
	public const SOURCE_FIELD = 'sourceId';

	/**
	 * OpenRegister's schema mapper, resolved lazily so Integriq boots without OpenRegister.
	 *
	 * @var string
	 */
	private const SCHEMA_MAPPER = 'OCA\\OpenRegister\\Db\\SchemaMapper';

	/**
	 * OpenRegister's object service, resolved lazily for the same reason.
	 *
	 * @var string
	 */
	private const OBJECT_SERVICE = 'OCA\\OpenRegister\\Service\\ObjectService';

	/**
	 * At most this many mailbox sources are read; an install has a handful.
	 *
	 * @var int
	 */
	private const MAX_SOURCES = 1000;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container The DI container (to resolve OpenRegister lazily).
	 * @param LoggerInterface    $logger    The logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Write the read rules of every mailbox source's handler group onto `mail_message`.
	 *
	 * Never throws: a failure is logged and reported as false, and the next import
	 * or mailbox save writes the rules again.
	 *
	 * @return bool False when the rules could not be written.
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
	 */
	public function apply(): bool {
		try {
			$schemaMapper = $this->container->get(self::SCHEMA_MAPPER);
			$schema = $schemaMapper->findByApplicationAndSlug(MailIntakeService::SCHEMA_MESSAGE, AppIdentity::APP_ID);
			if ($schema === null) {
				$this->logger->warning('[MailHandlerAccess] schema mail_message not found; the mailbox handler groups are not applied');
				return false;
			}

			$current = $schema->getAuthorization();
			if (is_array($current) === false) {
				$current = [];
			}

			$next = self::authorizationFor(current: $current, sources: $this->mailboxSources());
			if ($next === $current) {
				return true;
			}

			$schema->setAuthorization($next);
			$schemaMapper->update($schema);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning('[MailHandlerAccess] the mailbox handler groups could not be applied: ' . $e->getMessage());
			return false;
		}//end try
	}//end apply()

	/**
	 * The `mail_message` block with one read rule per mailbox source that names a handler group.
	 *
	 * The four CRUD verbs are always written: an empty list denies that verb to
	 * everyone but administrators, a missing one would leave it to OpenRegister's
	 * default. Keys other than the verbs are kept.
	 *
	 * @param array<string, mixed>              $current The schema's block as stored.
	 * @param array<int, array<string, mixed>> $sources The mailbox sources, as `['uuid' => ..., 'configuration' => [...]]`.
	 *
	 * @return array<string, mixed> The block to store.
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
	 */
	public static function authorizationFor(array $current, array $sources): array {
		$rules = [];
		foreach ($sources as $source) {
			$uuid = ($source['uuid'] ?? '');
			$configuration = ($source['configuration'] ?? []);
			$group = '';
			if (is_array($configuration) === true && is_string(($configuration[self::HANDLER_GROUP] ?? null)) === true) {
				$group = trim($configuration[self::HANDLER_GROUP]);
			}

			// 'public' and 'authenticated' are OpenRegister's reserved groups: naming one would open a mailbox to everyone.
			if (is_string($uuid) === false || $uuid === '' || $group === '' || in_array($group, ['public', 'authenticated'], true) === true) {
				continue;
			}

			$rules[$group . "\0" . $uuid] = ['group' => $group, 'match' => [self::SOURCE_FIELD => $uuid]];
		}

		ksort($rules);

		$next = $current;
		$next['create'] = [];
		$next['read'] = array_values($rules);
		$next['update'] = [];
		$next['delete'] = [];

		return $next;
	}//end authorizationFor()

	/**
	 * Whether an object is a mailbox source.
	 *
	 * @param array<string, mixed> $object The object's data.
	 *
	 * @return bool True for a source of type mailbox.
	 */
	public static function isMailboxSource(array $object): bool {
		return ($object['type'] ?? null) === MailIntakeServiceInterface::SOURCE_TYPE;
	}//end isMailboxSource()

	/**
	 * Whether an object is a mailbox source, for a caller holding this service.
	 *
	 * @param array<string, mixed> $object The object's data.
	 *
	 * @return bool True for a source of type mailbox.
	 *
	 * @spec openspec/specs/mail-intake/spec.md#requirement-a-mailbox-s-handler-group-reads-that-mailbox-s-mail-req-mail-011
	 */
	public function concernsMailbox(array $object): bool {
		return self::isMailboxSource(object: $object);
	}//end concernsMailbox()

	/**
	 * Every mailbox source, enabled or not: a disabled mailbox's mail stays readable to its handlers.
	 *
	 * @return array<int, array<string, mixed>> The sources' uuid and configuration.
	 */
	private function mailboxSources(): array {
		$objectService = $this->container->get(self::OBJECT_SERVICE);
		// Unscoped: the rules cover every mailbox of the instance, read as the system.
		$found = $objectService->findAll(
			config: [
				'filters' => [
					'register' => MailIntakeServiceInterface::REGISTER,
					'schema' => 'source',
					'type' => MailIntakeServiceInterface::SOURCE_TYPE,
				],
				'limit' => self::MAX_SOURCES,
			],
			_rbac: false,
			_multitenancy: false
		);

		$sources = [];
		foreach (($found['results'] ?? $found) as $source) {
			if ($source instanceof ObjectEntity === false) {
				continue;
			}

			$sources[] = [
				'uuid' => (string)$source->getUuid(),
				'configuration' => ($source->getObject()['configuration'] ?? []),
			];
		}

		return $sources;
	}//end mailboxSources()
}//end class

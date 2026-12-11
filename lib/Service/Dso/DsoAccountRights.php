<?php

/**
 * Integriq DSO Account Rights.
 *
 * Asks OpenRegister whether an account holds actions on `dso_verzoek`,
 * through `PermissionHandler::hasPermission()`, in either of the two
 * signatures OpenRegister has shipped (see takesPermissionAsk()). That handler is not a
 * published OpenRegister contract, so it is resolved lazily from the
 * container: integriq still loads without it, and the answer is then
 * "unknown" (null), never "allowed". See the design's "Contract gaps".
 *
 * @category Service
 * @package  OCA\Integriq\Service\Dso
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Dso;

use OCA\Integriq\Service\AccountRightsCheck;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Object\PermissionAsk;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * The rights check of the DSO connection's account.
 *
 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
 */
class DsoAccountRights {

	/**
	 * OpenRegister's PermissionHandler, resolved lazily: not a published contract.
	 *
	 * @var string
	 */
	private const PERMISSION_HANDLER = 'OCA\OpenRegister\Service\Object\PermissionHandler';

	/**
	 * Constructor.
	 *
	 * @param SchemaMapper       $schemaMapper Resolves the `dso_verzoek` schema.
	 * @param ContainerInterface $container    Resolves OpenRegister's PermissionHandler lazily.
	 * @param LoggerInterface    $logger       Diagnostics.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 */
	public function __construct(
		private readonly SchemaMapper $schemaMapper,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The rights the account lacks on a schema, `dso_verzoek` by default.
	 *
	 * The Open Formulieren intake asks the same question about each enabled
	 * form mapping's destination schema, so the schema is a parameter.
	 *
	 * @param string       $userId  The uid to check.
	 * @param list<string> $actions The actions needed.
	 * @param string       $schema  The schema slug the account writes.
	 *
	 * @return list<string>|null The missing actions (empty when all are held), or null
	 *                           when OpenRegister cannot answer the question.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 * @spec openspec/changes/archive/2026-11-17-openformulieren-intake-through-an-integriq-connection/design.md
	 */
	public function missing(string $userId, array $actions, string $schema = DsoConnection::SCHEMA_VERZOEK): ?array {
		$handler = $this->resolvePermissionHandler();
		if ($handler === null) {
			return null;
		}

		$schemaEntity = $this->resolveSchema(schema: $schema);
		if ($schemaEntity === null) {
			return null;
		}

		$check = new AccountRightsCheck(handler: $handler, schema: $schemaEntity, userId: $userId);
		return $this->missingActions(check: $check, actions: $actions);

	}//end missing()

	/**
	 * Resolve the schema the account writes, or null when it cannot be resolved.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return object|null The schema entity.
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 */
	private function resolveSchema(string $schema): ?object {
		try {
			return $this->schemaMapper->find($schema, [], false, false);
		} catch (Throwable $exception) {
			$this->logger->error(
				'[DsoAccountRights] the schema could not be resolved for the rights check',
				['schema' => $schema, 'exception' => $exception->getMessage()]
			);
			return null;
		}

	}//end resolveSchema()

	/**
	 * The actions not granted, in order; null as soon as one check cannot be answered.
	 *
	 * @param AccountRightsCheck $check   The handler, schema and uid.
	 * @param list<string>       $actions The actions needed.
	 *
	 * @return list<string>|null
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 */
	private function missingActions(AccountRightsCheck $check, array $actions): ?array {
		$missing = [];
		foreach ($actions as $action) {
			$granted = $this->granted(check: $check, action: $action);
			if ($granted === null) {
				return null;
			}

			if ($granted === false) {
				$missing[] = $action;
			}
		}

		return $missing;

	}//end missingActions()

	/**
	 * Whether one action is granted (only a literal true counts), or null when the check raised.
	 *
	 * @param AccountRightsCheck $check  The handler, schema and uid.
	 * @param string             $action The action.
	 *
	 * @return bool|null
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 */
	private function granted(AccountRightsCheck $check, string $action): ?bool {
		try {
			if ($this->takesPermissionAsk(handler: $check->handler) === true) {
				$ask = (new PermissionAsk(schema: $check->schema, action: $action))->askedBy(userId: $check->userId, objectOwner: null);
				return ($check->handler->hasPermission($ask) === true);
			}

			return ($check->handler->hasPermission(schema: $check->schema, action: $action, userId: $check->userId) === true);
		} catch (Throwable $exception) {
			$this->logger->error(
				'[DsoAccountRights] the rights check raised an exception; treating the rights as unverifiable',
				['action' => $action, 'exception' => $exception->getMessage()]
			);
			return null;
		}

	}//end granted()

	/**
	 * Whether the handler takes one PermissionAsk, OpenRegister's current signature.
	 *
	 * Older OpenRegister releases take `schema`, `action` and `userId` as
	 * separate arguments; current main takes a `PermissionAsk`. Calling the
	 * old shape on the new handler raised "Unknown named parameter $schema",
	 * which made every rights check unverifiable and every push a 503.
	 *
	 * @param object $handler The PermissionHandler, known to have hasPermission().
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-23-dso-intake-through-an-integriq-connection/design.md#contract-gaps
	 */
	private function takesPermissionAsk(object $handler): bool {
		$parameters = (new ReflectionMethod($handler, 'hasPermission'))->getParameters();
		$type       = ($parameters[0] ?? null)?->getType();

		return ($type instanceof ReflectionNamedType && $type->getName() === PermissionAsk::class);

	}//end takesPermissionAsk()

	/**
	 * Resolve OpenRegister's PermissionHandler, or null when it is absent.
	 *
	 * @return object|null The handler.
	 */
	private function resolvePermissionHandler(): ?object {
		try {
			$handler = $this->container->get(self::PERMISSION_HANDLER);
		} catch (Throwable $exception) {
			$this->logger->error(
				'[DsoAccountRights] OpenRegister PermissionHandler unavailable; the rights check cannot run',
				['exception' => $exception->getMessage()]
			);
			return null;
		}

		if (is_object($handler) === false || method_exists($handler, 'hasPermission') === false) {
			$this->logger->error('[DsoAccountRights] OpenRegister PermissionHandler has no hasPermission(); the rights check cannot run');
			return null;
		}

		return $handler;

	}//end resolvePermissionHandler()
}//end class

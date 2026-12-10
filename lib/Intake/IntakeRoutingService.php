<?php

/**
 * Integriq IntakeRoutingService.
 *
 * Routing is configuration, not code: a rule names a channel, an optional
 * condition over the normalised message, and the case type the message opens.
 * A message that matches no rule is held in a reviewable inbox with its
 * reason. It is never dropped, and it never opens a default case: a lost
 * report and a case list full of noise are both worse than a queue somebody
 * reads.
 *
 * @category Intake
 * @package  OCA\Integriq\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/intake-channels/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Intake;

use OCA\Integriq\Event\IntakeMessageRoutedEvent;
use OCA\Integriq\Exception\IntakeRoutingException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Routes normalised messages onto case types, or holds them for review.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-routing-rule-maps-a-channel-and-a-payload-onto-a-case-type-req-ic-002
 */
class IntakeRoutingService implements IntakeRoutingServiceInterface {

	/**
	 * The message is stored and not yet routed.
	 *
	 * @var string
	 */
	public const STATUS_RECEIVED = 'received';

	/**
	 * A rule matched and an app opened the target.
	 *
	 * @var string
	 */
	public const STATUS_ROUTED = 'routed';

	/**
	 * Nothing matched, or nothing claimed the target: a human decides.
	 *
	 * @var string
	 */
	public const STATUS_HELD = 'held';

	/**
	 * This one message could not be handled; the rest of its batch was.
	 *
	 * @var string
	 */
	public const STATUS_FAILED = 'failed';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService Persists messages and reads rules.
	 * @param IEventDispatcher $eventDispatcher Offers a routed message to the owning app.
	 * @param SchemaMapper $schemaMapper Reads the target case type's declared fields.
	 * @param LoggerInterface $logger Records refusals.
	 * @param HeldMessageFiles $heldFiles Keeps a held message's files for a later route.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
		private readonly HeldMessageFiles $heldFiles,
	) {

	}//end __construct()

	/**
	 * Route one message.
	 *
	 * @param InboundMessage $message The normalised message.
	 *
	 * @return ObjectEntity The stored `intake_message` object, in its final state.
	 */
	public function route(InboundMessage $message): ObjectEntity {
		$payload = array_merge($message->toObject(), ['status' => self::STATUS_RECEIVED]);
		$stored = $this->objectService->saveObject(
			object: $payload,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE)
		);

		return $this->dispatch(message: $message, payload: $payload, uuid: (string)$stored->getUuid());

	}//end route()

	/**
	 * Route one delivered message once: a repeat of a delivery is answered with the first outcome.
	 *
	 * A channel's own message id is unique per channel (InboundMessage), so a
	 * second delivery with the same channel and id is the same message: a
	 * redelivery or a replay. A signature without a timestamp (the Teams
	 * scheme) stays valid for ever, so without this a captured request could
	 * open the same case again and again (#2140). The stored messages are the
	 * record of what was seen, so nothing extra is kept. Only a routed or held
	 * message counts as the first outcome: a message whose routing broke off
	 * (received, failed) is routed again, as a redelivery after a refusal asks.
	 *
	 * @param InboundMessage $message The normalised message.
	 *
	 * @return ObjectEntity The stored `intake_message` object: the earlier one for a repeat.
	 *
	 * @spec openspec/changes/intake-delivery-is-routed-once/specs/intake-channels/spec.md
	 */
	public function routeOnce(InboundMessage $message): ObjectEntity {
		$earlier = $this->earlierDelivery(message: $message);
		if ($earlier !== null) {
			$this->logger->info(
				'Integriq intake: a repeated delivery was answered with its first outcome.',
				['channel' => $message->getChannelId(), 'externalId' => $message->getExternalId(), 'message' => (string)$earlier->getUuid()]
			);

			return $earlier;
		}

		return $this->route(message: $message);

	}//end routeOnce()

	/**
	 * The routed or held message stored earlier for the same channel and channel id, if any.
	 *
	 * @param InboundMessage $message The arriving message.
	 *
	 * @return ObjectEntity|null The earlier message, or null for a first delivery.
	 *
	 * @spec openspec/changes/intake-delivery-is-routed-once/specs/intake-channels/spec.md
	 */
	private function earlierDelivery(InboundMessage $message): ?ObjectEntity {
		if ($message->getExternalId() === '') {
			return null;
		}

		try {
			// Unscoped: the public inbound leg reads what was delivered as the system, before any user is known.
			$matches = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => self::REGISTER,
						'schema' => self::SCHEMA_MESSAGE,
						'channelId' => $message->getChannelId(),
						'externalId' => $message->getExternalId(),
					],
				],
				_rbac: false,
				_multitenancy: false
			);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Integriq intake: earlier deliveries could not be read; the message is routed as new.',
				['channel' => $message->getChannelId(), 'reason' => $exception->getMessage()]
			);

			return null;
		}

		foreach ((array)($matches['results'] ?? $matches) as $row) {
			if (self::isFirstOutcomeOf(row: $row, message: $message) === true) {
				return $row;
			}
		}

		return null;

	}//end earlierDelivery()

	/**
	 * Whether a stored row is the routed or held delivery of the same channel and channel id.
	 *
	 * The filters are checked again here: a filter the objects endpoint does
	 * not apply comes back as a wider result set, not as an error.
	 *
	 * @param mixed          $row     The row read.
	 * @param InboundMessage $message The arriving message.
	 *
	 * @return bool True when the row is the earlier delivery.
	 *
	 * @phpstan-assert-if-true ObjectEntity $row
	 */
	private static function isFirstOutcomeOf(mixed $row, InboundMessage $message): bool {
		if (($row instanceof ObjectEntity) === false) {
			return false;
		}

		$stored = $row->getObject();

		return (string)($stored['channelId'] ?? '') === $message->getChannelId()
			&& (string)($stored['externalId'] ?? '') === $message->getExternalId()
			&& in_array((string)($stored['status'] ?? ''), [self::STATUS_ROUTED, self::STATUS_HELD], true);

	}//end isFirstOutcomeOf()

	/**
	 * Route a held or failed message again, onto the same stored object.
	 *
	 * Routing runs once, on arrival, so a message held before its rule
	 * existed stays held until someone asks for this. The match and the
	 * hand-off are the ones a new arrival gets, with the files kept when it
	 * was held.
	 *
	 * @param string $uuid The `intake_message` uuid.
	 *
	 * @return ObjectEntity The stored message, in its new state.
	 *
	 * @throws IntakeRoutingException When the message is unknown or neither held nor failed.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003
	 */
	public function reroute(string $uuid): ObjectEntity {
		try {
			$stored = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: self::REGISTER, schema: self::SCHEMA_MESSAGE)
			);
		} catch (Throwable) {
			$stored = null;
		}

		if (($stored instanceof ObjectEntity) === false) {
			throw new IntakeRoutingException(message: 'No intake message "' . $uuid . '".');
		}

		$payload = $stored->getObject();
		unset($payload['@self'], $payload['id']);
		$status = (string)($payload['status'] ?? '');
		if ($status !== self::STATUS_HELD && $status !== self::STATUS_FAILED) {
			throw new IntakeRoutingException(message: 'Only a held or failed message can be routed again.');
		}

		$files = $this->heldFiles->restore(uuid: $uuid, object: $payload);
		$message = InboundMessage::fromObject(object: $payload)->withFiles(
			attachments: $files['attachments'],
			media: $files['media']
		);

		return $this->dispatch(message: $message, payload: $payload, uuid: $uuid);

	}//end reroute()

	/**
	 * Match a stored message to its first rule and offer it to the app that
	 * owns the target, or hold it with the reason.
	 *
	 * @param InboundMessage      $message The message, with its files.
	 * @param array<string,mixed> $payload The stored object payload.
	 * @param string              $uuid    The stored message's uuid.
	 *
	 * @return ObjectEntity The stored message, in its final state.
	 */
	private function dispatch(InboundMessage $message, array $payload, string $uuid): ObjectEntity {
		$rule = $this->firstMatchingRule(message: $message);
		if ($rule === null) {
			return $this->hold(
				payload: $payload,
				uuid: $uuid,
				message: $message,
				reason: 'No routing rule matched channel "' . $message->getChannelId() . '".'
			);
		}

		$event = new IntakeMessageRoutedEvent(
			message: $message->toObject(),
			targetSchema: (string)($rule['targetSchema'] ?? ''),
			targetPayload: $this->buildTargetPayload(rule: $rule, message: $message),
			files: $this->transferableFiles(message: $message),
			messageUuid: $uuid,
			ruleName: (string)($rule['name'] ?? ''));
		$this->eventDispatcher->dispatchTyped($event);

		if ($event->getCreatedRef() === null) {
			return $this->hold(
				payload: $payload,
				uuid: $uuid,
				message: $message,
				reason: 'No app opened a "' . (string)($rule['targetSchema'] ?? '') . '" for this message.'
			);
		}

		$payload['status'] = self::STATUS_ROUTED;
		$payload['ruleName'] = (string)($rule['name'] ?? '');
		$payload['targetSchema'] = (string)($rule['targetSchema'] ?? '');
		$payload['targetRef'] = (string)$event->getCreatedRef();
		$payload['reason'] = '';

		return $this->objectService->saveObject(
			object: $payload,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE, uuid: $uuid)
		);

	}//end dispatch()

	/**
	 * Route a batch, one item at a time.
	 *
	 * One message that cannot be handled is captured with its reason and the
	 * rest of the batch still goes through: per-item isolation, as the
	 * synchronization engine has it.
	 *
	 * @param array<int,InboundMessage> $messages The messages.
	 *
	 * @return array{routed:int,held:int,failed:int,failures:array<int,string>} What the batch did.
	 */
	public function routeBatch(array $messages): array {
		$result = ['routed' => 0, 'held' => 0, 'failed' => 0, 'failures' => []];
		foreach ($messages as $message) {
			try {
				$stored = $this->route(message: $message);
				$status = (string)($stored->getObject()['status'] ?? self::STATUS_HELD);
				if ($status === self::STATUS_ROUTED) {
					$result['routed']++;
					continue;
				}

				$result['held']++;
			} catch (Throwable $exception) {
				$result['failed']++;
				$result['failures'][] = $message->getExternalId() . ': ' . $exception->getMessage();
				$this->captureFailure(message: $message, reason: $exception->getMessage());
			}
		}

		return $result;

	}//end routeBatch()

	/**
	 * Check a rule before it is saved.
	 *
	 * A mapping naming a field the case type does not have fails once, in
	 * front of the administrator who wrote it, rather than on every submission
	 * afterwards.
	 *
	 * @param array<string,mixed> $rule The rule as the administrator wrote it.
	 * @param IntakeChannelRegistryInterface $registry The channels this instance has.
	 *
	 * @return void
	 *
	 * @throws IntakeRoutingException When the channel, the target or a mapped field is unknown.
	 */
	public function validateRule(array $rule, IntakeChannelRegistryInterface $registry): void {
		$this->assertKnownChannel(rule: $rule, registry: $registry);
		$targetSchema = $this->requiredTargetSchema(rule: $rule);
		$properties = $this->targetProperties(targetSchema: $targetSchema);
		foreach ($this->mappedTargets(rule: $rule) as $field) {
			if (array_key_exists((string)$field, $properties) === false) {
				throw new IntakeRoutingException(
					message: 'Case type "' . $targetSchema . '" has no field "' . $field . '".'
				);
			}
		}

		foreach ((array)($rule['fieldMapping'] ?? []) as $field => $source) {
			if (is_array($source) === true && self::constantOf(source: $source) === null) {
				throw new IntakeRoutingException(
					message: 'The fixed value for "' . $field . '" must be {"type": "const", "value": <text, number or true/false>}.'
				);
			}
		}

	}//end validateRule()

	/**
	 * Refuse a rule whose channel no adapter answers to.
	 *
	 * @param array<string,mixed>            $rule     The rule.
	 * @param IntakeChannelRegistryInterface $registry The channels this instance has.
	 *
	 * @return void
	 *
	 * @throws IntakeRoutingException When the channel is unknown.
	 */
	private function assertKnownChannel(array $rule, IntakeChannelRegistryInterface $registry): void {
		$channelId = trim((string)($rule['channelId'] ?? ''));
		if ($registry->has($channelId) === false) {
			throw new IntakeRoutingException(
				message: 'No intake channel adapter answers to "' . $channelId . '".'
			);
		}

	}//end assertKnownChannel()

	/**
	 * The case type a rule opens.
	 *
	 * @param array<string,mixed> $rule The rule.
	 *
	 * @return string The target schema.
	 *
	 * @throws IntakeRoutingException When the rule names none.
	 */
	private function requiredTargetSchema(array $rule): string {
		$targetSchema = trim((string)($rule['targetSchema'] ?? ''));
		if ($targetSchema === '') {
			throw new IntakeRoutingException(message: 'A routing rule must name the case type it opens.');
		}

		return $targetSchema;

	}//end requiredTargetSchema()

	/**
	 * The target fields a rule writes: its mapped fields, then its location field.
	 *
	 * @param array<string,mixed> $rule The rule.
	 *
	 * @return array<int,int|string> The field names.
	 *
	 * @throws IntakeRoutingException When the field mapping is not an object.
	 */
	private function mappedTargets(array $rule): array {
		$mapped = ($rule['fieldMapping'] ?? []);
		if (is_array($mapped) === false) {
			throw new IntakeRoutingException(message: 'The field mapping must be an object of target field to source.');
		}

		$targets = array_keys($mapped);
		$locationField = trim((string)($rule['locationField'] ?? ''));
		if ($locationField !== '') {
			$targets[] = $locationField;
		}

		return $targets;

	}//end mappedTargets()

	/**
	 * The first enabled rule whose channel and condition match.
	 *
	 * The rules are administrator configuration, and `intake_routing_rule`
	 * is deny-all for everyone else. A message arrives on the intake account
	 * of its connection, which is no administrator, so a read through RBAC
	 * returns no rule and every message would be held. The rules are read as
	 * the engine (`_rbac: false`), exactly like the DSO and webhook
	 * connections read their consumers. Read only: writing a rule stays an
	 * administrator action (IntakeChannelsController::saveRule()).
	 *
	 * @param InboundMessage $message The message.
	 *
	 * @return array<string,mixed>|null The rule, or null when none matches.
	 *
	 * @spec openspec/specs/intake-channels/spec.md
	 */
	public function firstMatchingRule(InboundMessage $message): ?array {
		$results = $this->readChannelRules(message: $message);
		if (is_array($results) === false) {
			return null;
		}

		foreach ($this->enabledChannelRules(rows: $results, message: $message) as $rule) {
			if ($this->matches(rule: $rule, message: $message) === true) {
				return $rule;
			}
		}

		return null;

	}//end firstMatchingRule()

	/**
	 * The stored rules of the message's channel, read as the engine (see
	 * firstMatchingRule()).
	 *
	 * @param InboundMessage $message The message.
	 *
	 * @return mixed The result rows, or whatever the object service answered.
	 */
	private function readChannelRules(InboundMessage $message): mixed {
		// Unscoped: inbound message routing reads its channel rules as the system, before any user is known.
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_RULE,
					'channelId' => $message->getChannelId(),
					'isEnabled' => true,
				],
			],
			_rbac: false,
			_multitenancy: false
		);

		return ($matches['results'] ?? $matches);

	}//end readChannelRules()

	/**
	 * The enabled rules of the message's channel, lowest order first.
	 *
	 * The channel is both a filter and a check here on purpose. A filter
	 * the objects endpoint does not apply comes back as a wider result
	 * set, not as an error, and a rule for another channel matching this
	 * message would open the wrong case type without anything failing.
	 *
	 * @param array          $rows    The rows read.
	 * @param InboundMessage $message The message.
	 *
	 * @return array<int,array<string,mixed>> The rules.
	 */
	private function enabledChannelRules(array $rows, InboundMessage $message): array {
		$rules = [];
		foreach ($rows as $row) {
			$rule = $this->enabledChannelRule(row: $row, message: $message);
			if ($rule !== null) {
				$rules[] = $rule;
			}
		}

		usort(
			$rules,
			static fn (array $left, array $right): int => ((int)($left['order'] ?? 0) <=> (int)($right['order'] ?? 0))
		);

		return $rules;

	}//end enabledChannelRules()

	/**
	 * One row's rule when it is an enabled rule of the message's channel.
	 *
	 * @param mixed          $row     The row read.
	 * @param InboundMessage $message The message.
	 *
	 * @return array<string,mixed>|null The rule, or null.
	 */
	private function enabledChannelRule(mixed $row, InboundMessage $message): ?array {
		if (($row instanceof ObjectEntity) === false) {
			return null;
		}

		$rule = $row->getObject();
		if ((string)($rule['channelId'] ?? '') !== $message->getChannelId() || ($rule['isEnabled'] ?? true) === false) {
			return null;
		}

		return $rule;

	}//end enabledChannelRule()

	/**
	 * Whether one rule's condition holds for a message.
	 *
	 * A rule with no condition matches every message on its channel.
	 *
	 * @param array<string,mixed> $rule The rule.
	 * @param InboundMessage $message The message.
	 *
	 * @return bool True when the rule applies.
	 */
	public function matches(array $rule, InboundMessage $message): bool {
		$condition = ($rule['condition'] ?? null);
		if (is_array($condition) === false || $condition === []) {
			return true;
		}

		$actual = $this->readSource(source: (string)($condition['field'] ?? ''), message: $message);
		$expected = ($condition['value'] ?? null);

		return match ((string)($condition['operator'] ?? 'equals')) {
			'contains' => $this->containsText(actual: $actual, expected: $expected),
			'exists' => ($actual !== null && $actual !== ''),
			'in' => $this->isOneOf(actual: $actual, expected: $expected),
			default => ((string)$actual === (string)$expected),
		};

	}//end matches()

	/**
	 * Whether a text value contains the expected text, ignoring case.
	 *
	 * @param mixed $actual   The value read from the message.
	 * @param mixed $expected The condition's value.
	 *
	 * @return bool
	 */
	private function containsText(mixed $actual, mixed $expected): bool {
		return is_string($actual) === true && str_contains(
			mb_strtolower($actual),
			mb_strtolower((string)$expected)
		) === true;

	}//end containsText()

	/**
	 * Whether the value is one of the condition's list, compared loosely.
	 *
	 * @param mixed $actual   The value read from the message.
	 * @param mixed $expected The condition's value.
	 *
	 * @return bool
	 */
	private function isOneOf(mixed $actual, mixed $expected): bool {
		return is_array($expected) === true && in_array($actual, $expected, false) === true;

	}//end isOneOf()

	/**
	 * Build the payload the target is opened with.
	 *
	 * The location is written only when the message actually carries one: a
	 * channel that supplies no location writes nothing, rather than a zero
	 * coordinate that looks measured.
	 *
	 * @param array<string,mixed> $rule The matching rule.
	 * @param InboundMessage $message The message.
	 *
	 * @return array<string,mixed> The target payload.
	 */
	public function buildTargetPayload(array $rule, InboundMessage $message): array {
		$payload = [];
		foreach (($rule['fieldMapping'] ?? []) as $targetField => $source) {
			if (is_array($source) === true) {
				// A fixed value: the rule's own constant, never read off the message.
				$value = self::constantOf(source: $source);
			} else {
				$value = $this->readSource(source: (string)$source, message: $message);
			}

			if ($value === null) {
				continue;
			}

			$payload[(string)$targetField] = $value;
		}

		$locationField = trim((string)($rule['locationField'] ?? ''));
		if ($locationField !== '' && $message->getLocation() !== null) {
			$payload[$locationField] = $message->getLocation();
		}

		return $payload;

	}//end buildTargetPayload()

	/**
	 * The value of a fixed-value source, `{type: const, value: <scalar>}`.
	 *
	 * Lets a rule hand its target a value no message carries, such as the
	 * dossiq case type id a case is opened with. The shape is the one Open
	 * Formulieren mappings already use for a constant.
	 *
	 * @param array<mixed> $source The source object.
	 *
	 * @return string|int|float|bool|null The value, or null for any other shape.
	 *
	 * @spec openspec/changes/intake-delivery-is-routed-once/specs/intake-channels/spec.md
	 */
	public static function constantOf(array $source): string|int|float|bool|null {
		if (($source['type'] ?? null) !== 'const' || array_key_exists('value', $source) === false) {
			return null;
		}

		$value = $source['value'];
		if (is_scalar($value) === false) {
			return null;
		}

		return $value;

	}//end constantOf()

	/**
	 * Read one source expression off a message.
	 *
	 * `text`, `channelId`, `externalId`, `correspondent.<key>`, `fields.<key>`
	 * and `location` are the expressions a rule may name.
	 *
	 * @param string $source The expression.
	 * @param InboundMessage $message The message.
	 *
	 * @return mixed The value, or null when the message does not carry it.
	 */
	private function readSource(string $source, InboundMessage $message): mixed {
		$source = trim($source);
		if ($source === '') {
			return null;
		}

		return match (true) {
			$source === 'text' => $message->getText(),
			$source === 'channelId' => $message->getChannelId(),
			$source === 'externalId' => $message->getExternalId(),
			$source === 'location' => $message->getLocation(),
			$source === 'receivedAt' => $message->getReceivedAt(),
			str_starts_with($source, 'correspondent.') => ($message->getCorrespondent()[substr($source, 14)] ?? null),
			str_starts_with($source, 'fields.') => ($message->getFields()[substr($source, 7)] ?? null),
			default => null,
		};

	}//end readSource()

	/**
	 * Attachments and media, bytes and all, for the hand-off.
	 *
	 * Media stay files: a photo pasted into a text field is a photo nobody can
	 * open.
	 *
	 * @param InboundMessage $message The message.
	 *
	 * @return array<int,array<string,mixed>> The files.
	 */
	private function transferableFiles(InboundMessage $message): array {
		return array_merge($message->getAttachments(), $message->getMedia());

	}//end transferableFiles()

	/**
	 * Hold a message for review.
	 *
	 * Its attachment and media files are kept on the held object, so a later
	 * route hands them over (messaging-intake-routing-rules D3).
	 *
	 * @param array<string,mixed> $payload The message payload.
	 * @param string $uuid The stored message's uuid.
	 * @param InboundMessage $message The message, bytes and all.
	 * @param string $reason Why it is held.
	 *
	 * @return ObjectEntity The held message.
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003
	 */
	private function hold(array $payload, string $uuid, InboundMessage $message, string $reason): ObjectEntity {
		$payload = $this->heldFiles->keep(uuid: $uuid, message: $message, payload: $payload);
		$payload['status'] = self::STATUS_HELD;
		$payload['reason'] = $reason;

		return $this->objectService->saveObject(
			object: $payload,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE, uuid: $uuid)
		);

	}//end hold()

	/**
	 * Record a message the batch could not handle.
	 *
	 * @param InboundMessage $message The message.
	 * @param string $reason What went wrong.
	 *
	 * @return void
	 */
	private function captureFailure(InboundMessage $message, string $reason): void {
		try {
			$this->objectService->saveObject(
				object: array_merge(
					$message->toObject(),
					['status' => self::STATUS_FAILED, 'reason' => $reason]
				),
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_MESSAGE)
			);
		} catch (Throwable $exception) {
			$this->logger->error(
				'Integriq intake: a failed message could not be captured either.',
				['channel' => $message->getChannelId(), 'reason' => $exception->getMessage()]
			);
		}

	}//end captureFailure()

	/**
	 * The declared fields of a target case type.
	 *
	 * @param string $targetSchema The target schema slug.
	 *
	 * @return array<string,mixed> The properties.
	 *
	 * @throws IntakeRoutingException When the schema is unknown or does not declare its fields.
	 */
	private function targetProperties(string $targetSchema): array {
		$schema = $this->schemaMapper->find($targetSchema);
		if ($schema === null) {
			throw new IntakeRoutingException(message: 'No case type "' . $targetSchema . '" on this instance.');
		}

		if (method_exists($schema, 'getProperties') === false) {
			throw new IntakeRoutingException(
				message: 'Case type "' . $targetSchema . '" does not declare its fields, so a mapping cannot be checked.'
			);
		}

		$properties = $schema->getProperties();
		if (is_array($properties) === false) {
			return [];
		}

		return $properties;

	}//end targetProperties()

}//end class

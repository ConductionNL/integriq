<?php

/**
 * Decides whether an update to an event subscription may be saved (integriq#2139).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Subscriptions
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Subscriptions;

use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IUser;

/**
 * Two checks the `event.update-subscription` action alone does not make.
 *
 * Whose: a subscription somebody else owns may be changed only by a caller
 * holding {@see self::OTHERS_ACTION}, the action that already lets a caller
 * name another user on a subscription (seeded admin-only). A subscription with
 * no recorded owner predates ownership and stays under the update action alone.
 *
 * Where to: OpenRegister carries an omitted write-only value forward on save,
 * so a new broker address with the password left out would send the stored
 * password to the new host. A changed destination needs the password, or a
 * credential reference, supplied again.
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-broker-credentials-are-a-credential-reference-resolved-at-publish-req-ebsc-003
 */
class SubscriptionUpdateGuard {

	/**
	 * The update changes somebody else's subscription.
	 *
	 * @var string
	 */
	public const FOREIGN = 'foreign';

	/**
	 * The update moves the broker without its credential.
	 *
	 * @var string
	 */
	public const CREDENTIAL_NEEDED = 'credential-needed';

	/**
	 * The action that lets a caller act on other users' subscriptions.
	 *
	 * @var string
	 */
	public const OTHERS_ACTION = 'event.subscription-run-as';

	/**
	 * Broker settings that name where a message goes; a change to one is a new destination.
	 *
	 * @var array<int,string>
	 */
	private const DESTINATION_KEYS = ['baseUrl', 'url', 'host', 'port', 'vhost', 'virtualHost', 'bootstrapServers', 'brokers'];

	/**
	 * Broker settings that hold or name its credential.
	 *
	 * @var array<int,string>
	 */
	private const CREDENTIAL_KEYS = ['password', 'credentialRef', 'secret', 'token', 'saslPassword'];

	/**
	 * Constructor.
	 *
	 * @param ActionAuthServiceInterface $actionAuth Tells whether a caller may act on other users' subscriptions.
	 */
	public function __construct(
		private readonly ActionAuthServiceInterface $actionAuth,
	) {
	}//end __construct()

	/**
	 * Why this update may not be saved, or null when it may.
	 *
	 * @param IUser               $user   The caller.
	 * @param ObjectEntity        $stored The stored subscription.
	 * @param array<string,mixed> $data   The update body.
	 *
	 * @return string|null {@see self::FOREIGN}, {@see self::CREDENTIAL_NEEDED} or null.
	 *
	 * @spec openspec/specs/events-cloudevents/spec.md#requirement-broker-credentials-are-a-credential-reference-resolved-at-publish-req-ebsc-003
	 */
	public function refusal(IUser $user, ObjectEntity $stored, array $data): ?string {
		if ($this->isForeign(user: $user, stored: $stored) === true) {
			return self::FOREIGN;
		}

		if ($this->movesBrokerWithoutCredential(stored: $stored->getObject(), data: $data) === true) {
			return self::CREDENTIAL_NEEDED;
		}

		return null;
	}//end refusal()

	/**
	 * Whether a caller without {@see self::OTHERS_ACTION} changes a subscription they do not own.
	 *
	 * @param IUser        $user   The caller.
	 * @param ObjectEntity $stored The stored subscription.
	 *
	 * @return bool
	 */
	private function isForeign(IUser $user, ObjectEntity $stored): bool {
		$owner = (string)($stored->getOwner() ?? '');
		if ($owner === '' || $owner === $user->getUID()) {
			return false;
		}

		return ($this->actionAuth->can(user: $user, action: self::OTHERS_ACTION) === false);
	}//end isForeign()

	/**
	 * Whether the update points the broker elsewhere while a stored credential would be carried forward.
	 *
	 * @param array<string,mixed> $stored The stored subscription.
	 * @param array<string,mixed> $data   The update body.
	 *
	 * @return bool
	 */
	private function movesBrokerWithoutCredential(array $stored, array $data): bool {
		$new = ($data['protocolSettings']['broker'] ?? null);
		$old = ($stored['protocolSettings']['broker'] ?? null);
		if (is_array($new) === false || is_array($old) === false) {
			return false;
		}

		return self::moved(old: $old, new: $new) === true
			&& self::holdsCredential(settings: $new) === false
			&& self::holdsCredential(settings: $old) === true;
	}//end movesBrokerWithoutCredential()

	/**
	 * Whether the new settings name a destination the old ones did not.
	 *
	 * @param array<string,mixed> $old The stored broker settings.
	 * @param array<string,mixed> $new The updated broker settings.
	 *
	 * @return bool
	 */
	private static function moved(array $old, array $new): bool {
		foreach (self::DESTINATION_KEYS as $key) {
			if (array_key_exists($key, $new) === true && $new[$key] !== ($old[$key] ?? null)) {
				return true;
			}
		}

		return false;
	}//end moved()

	/**
	 * Whether broker settings hold a non-empty credential.
	 *
	 * @param array<string,mixed> $settings The broker settings.
	 *
	 * @return bool
	 */
	private static function holdsCredential(array $settings): bool {
		foreach (self::CREDENTIAL_KEYS as $key) {
			$value = ($settings[$key] ?? null);
			if ((is_string($value) === true && trim($value) !== '') || (is_array($value) === true && $value !== [])) {
				return true;
			}
		}

		return false;
	}//end holdsCredential()
}//end class

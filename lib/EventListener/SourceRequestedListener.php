<?php

/**
 * Integriq SourceRequested EventListener.
 *
 * The in-process half of the "give me a Source for this base URL" seam:
 * receives a sibling app's typed {@see SourceRequestedEvent}, finds the Source
 * for that base URL or creates one, and writes the result back onto the event.
 *
 * WHAT IT REFUSES. A URL that is not http or https, that carries a user name,
 * password, path, query or fragment, or whose host this instance does not let
 * it call (Nextcloud's own remote-host rule, which refuses local and private
 * addresses unless `allow_local_remote_servers` is set). The same rule applied
 * to the calls the requesting apps made themselves before they handed them to
 * Integriq, so no request that used to be refused becomes possible.
 *
 * WHO ASKED IS WRITTEN DOWN. A created Source names the requesting app, the
 * purpose and the acting user in its description, and every find or create is
 * logged with the same three.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Event\SourceRequestedEvent;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Security\IRemoteHostValidator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Finds or creates the Source a sibling app asks for.
 *
 * @spec openspec/specs/source-requested-event/spec.md
 */
class SourceRequestedListener implements IEventListener {

	/**
	 * The prefix of every slug this listener derives.
	 *
	 * @var string
	 */
	public const SLUG_PREFIX = 'url-';

	/**
	 * The schemes a requested Source may use.
	 *
	 * @var array<int, string>
	 */
	private const SCHEMES = ['http', 'https'];

	/**
	 * The longest request timeout a request may set, in seconds.
	 *
	 * @var int
	 */
	private const MAX_TIMEOUT = 120;

	/**
	 * The longest discriminator a Source of its own may be asked for with.
	 *
	 * @var int
	 */
	public const MAX_DISCRIMINATOR = 64;

	/**
	 * Where a Source of its own names the app and record it belongs to, under `configuration`.
	 *
	 * @var string
	 */
	public const OWNER_KEY = SourceRequestedEvent::OWNER_KEY;

	/**
	 * Where a Source of its own keeps the fingerprint of its Authorization value, under `configuration`.
	 *
	 * @var string
	 */
	public const AUTHORIZATION_HASH_KEY = 'requestedAuthorizationSha256';

	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface      $store         Reads and creates Sources as the system.
	 * @param IRemoteHostValidator $hostValidator Nextcloud's rule for which hosts may be called.
	 * @param LoggerInterface      $logger        The audit and failure log.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $store,
		private readonly IRemoteHostValidator $hostValidator,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Answer a Source request.
	 *
	 * @param Event $event The dispatched event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public function handle(Event $event): void {
		if (($event instanceof SourceRequestedEvent) === false) {
			return;
		}

		$parts = $this->baseUrlParts(event: $event);
		if ($parts === null) {
			return;
		}

		[$location, $slug, $host] = $parts;
		$audit = self::audit(event: $event, location: $location, slug: $slug);

		try {
			$existing = $this->store->findSourceBySlug(slug: $slug);
			if ($existing !== null && self::isOwned(event: $event) === true) {
				$this->answerOwned(event: $event, existing: $existing, location: $location, slug: $slug);
				return;
			}

			if ($existing !== null) {
				$event->setSource(sourceId: (string)$existing->getUuid(), sourceSlug: $slug, created: false);
				$this->logger->info('Integriq: a requested Source already exists and was returned', $audit);
				return;
			}

			$created = $this->store->createSource(payload: $this->payload(event: $event, location: $location, slug: $slug, host: $host));
		} catch (Throwable $e) {
			$event->refuse(refusal: 'the Source could not be found or created: ' . $e->getMessage());
			$this->logger->error('Integriq: a requested Source could not be found or created', $audit + ['exception' => $e]);
			return;
		}

		$event->setSource(sourceId: (string)$created->getUuid(), sourceSlug: $slug, created: true);
		$this->logger->info('Integriq: a requested Source was created', $audit);
	}//end handle()

	/**
	 * The normalised location, slug and host of the requested base URL, or null after refusing it.
	 *
	 * @param SourceRequestedEvent $event The request.
	 *
	 * @return array{0: string, 1: string, 2: string}|null The location, slug and host.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public function baseUrlParts(SourceRequestedEvent $event): ?array {
		$parsed = parse_url(trim($event->getBaseUrl()));
		if (is_array($parsed) === false) {
			$parsed = [];
		}

		$refusal = $this->refusalFor(parsed: $parsed, owned: self::isOwned(event: $event));
		if ($refusal === null && $event->getDiscriminator() !== null && self::isOwned(event: $event) === false) {
			$refusal = 'the discriminator may hold only letters, digits and dashes, at most ' . self::MAX_DISCRIMINATOR . ' of them';
		}

		if ($refusal !== null) {
			$event->refuse(refusal: $refusal);
			return null;
		}

		$scheme = strtolower((string)$parsed['scheme']);
		$host = strtolower((string)$parsed['host']);
		$location = $scheme . '://' . $host;
		$slugTail = $scheme . '-' . $host;
		if (isset($parsed['port']) === true) {
			$location .= ':' . (int)$parsed['port'];
			$slugTail .= '-' . (int)$parsed['port'];
		}

		if (self::isOwned(event: $event) === true) {
			// A Source of its own keeps its record's path and query, and its slug names the record.
			$location .= self::pathAndQuery(parsed: $parsed);
			$slugTail .= '-' . strtolower((string)$event->getDiscriminator());
		}

		$slug = self::SLUG_PREFIX . trim((string)preg_replace('/[^a-z0-9]+/', '-', $slugTail), '-');

		return [$location, $slug, $host];
	}//end baseUrlParts()

	/**
	 * Why a parsed base URL is refused, or null when it is a bare http(s) base URL on an allowed host.
	 *
	 * @param array<string, mixed> $parsed The `parse_url()` result, or an empty array.
	 * @param bool                 $owned  Whether a Source of its own is asked for, which may keep a path and query.
	 *
	 * @return string|null The refusal.
	 */
	private function refusalFor(array $parsed, bool $owned): ?string {
		$scheme = strtolower((string)($parsed['scheme'] ?? ''));
		$host = strtolower((string)($parsed['host'] ?? ''));
		if (in_array($scheme, self::SCHEMES, true) === false || $host === '') {
			return 'the base URL must be an http or https URL with a host';
		}

		$extra = self::extraPartsRefusal(parsed: $parsed, owned: $owned);
		if ($extra !== null) {
			return $extra;
		}

		if ($this->hostValidator->isValid($host) === false) {
			return 'this instance does not allow calls to the host ' . $host;
		}

		return null;
	}//end refusalFor()

	/**
	 * Why a base URL carrying more than scheme, host and port is refused, or null when it carries nothing more.
	 *
	 * @param array<string, mixed> $parsed The `parse_url()` result.
	 * @param bool                 $owned  Whether a Source of its own is asked for, which may keep a path and query.
	 *
	 * @return string|null The refusal.
	 */
	private static function extraPartsRefusal(array $parsed, bool $owned): ?string {
		if (isset($parsed['user']) === true || isset($parsed['pass']) === true) {
			return 'the base URL may not carry a user name or password; credentials belong on the Source';
		}

		if ($owned === true) {
			return self::ownedRefusal(parsed: $parsed);
		}

		$path = (string)($parsed['path'] ?? '');
		if (($path !== '' && $path !== '/') || isset($parsed['query']) === true || isset($parsed['fragment']) === true) {
			return 'the base URL may not carry a path, query or fragment; those belong on the step';
		}

		return null;
	}//end extraPartsRefusal()

	/**
	 * The refusal for the URL of a Source of its own, which may keep a path and query but no fragment.
	 *
	 * @param array<string, mixed> $parsed The `parse_url()` result.
	 *
	 * @return string|null The refusal.
	 */
	private static function ownedRefusal(array $parsed): ?string {
		if (isset($parsed['fragment']) === true) {
			return 'the URL of a Source of its own may not carry a fragment';
		}

		return null;
	}//end ownedRefusal()

	/**
	 * The Source a request creates: enabled, no credentials, provenance in the description.
	 *
	 * @param SourceRequestedEvent $event    The request.
	 * @param string               $location The normalised base URL.
	 * @param string               $slug     The derived slug.
	 * @param string               $host     The host, used as the name.
	 *
	 * @return array<string, mixed> The Source payload.
	 */
	private function payload(SourceRequestedEvent $event, string $location, string $slug, string $host): array {
		$requestedBy = 'the system';
		if (($event->getUserId() ?? '') !== '') {
			$requestedBy = 'user ' . $event->getUserId();
		}

		$payload = [
			'name' => $host,
			'slug' => $slug,
			'description' => 'Created on request of ' . $event->getSourceApp() . ' (' . $requestedBy . '): '
				. $event->getPurpose() . '. It carries no credentials; add them here if the other side needs them.',
			'type' => 'api',
			'location' => $location,
			'isEnabled' => true,
		];

		$timeout = $event->getTimeoutSeconds();
		if ($timeout !== null && $timeout > 0) {
			$payload['configuration'] = ['timeout' => min($timeout, self::MAX_TIMEOUT)];
		}

		if (self::isOwned(event: $event) === true) {
			$payload['description'] = 'Created on request of ' . $event->getSourceApp() . ' (' . $requestedBy . '): '
				. $event->getPurpose() . '. It belongs to ' . $event->getSourceApp() . ' record "' . (string)$event->getDiscriminator()
				. '" and follows it: a change there updates this Source.';
			$payload = array_replace_recursive($payload, self::ownedFields(event: $event));
		}

		return $payload;
	}//end payload()

	/**
	 * Whether the request asks for a Source of its own: a discriminator of letters, digits and dashes.
	 *
	 * @param SourceRequestedEvent $event The request.
	 *
	 * @return bool True for a Source of its own.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public static function isOwned(SourceRequestedEvent $event): bool {
		$discriminator = (string)$event->getDiscriminator();

		return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,' . (self::MAX_DISCRIMINATOR - 1) . '})$/', $discriminator) === 1;
	}//end isOwned()

	/**
	 * The path and query a Source of its own keeps on its location.
	 *
	 * @param array<string, mixed> $parsed The `parse_url()` result.
	 *
	 * @return string The path, with the query when there is one.
	 */
	private static function pathAndQuery(array $parsed): string {
		$tail = rtrim((string)($parsed['path'] ?? ''), '/');
		if (isset($parsed['query']) === true && (string)$parsed['query'] !== '') {
			$tail .= '?' . $parsed['query'];
		}

		return $tail;
	}//end pathAndQuery()

	/**
	 * What a Source of its own carries beyond a shared one: its owner, and the Authorization it sends.
	 *
	 * The value is stored on the Source's write-only `apikey` field, sent as the
	 * `Authorization` header; only its hash is kept readable, to tell a changed
	 * value from the stored one without reading the secret back.
	 *
	 * @param SourceRequestedEvent $event The request.
	 *
	 * @return array<string, mixed> The fields.
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	public static function ownedFields(SourceRequestedEvent $event): array {
		$authorization = (string)$event->getAuthorization();
		$fields = [
			'configuration' => [
				self::OWNER_KEY => ['app' => $event->getSourceApp(), 'discriminator' => (string)$event->getDiscriminator()],
				self::AUTHORIZATION_HASH_KEY => self::authorizationHash(authorization: $authorization),
			],
			'auth' => 'none',
			'apikey' => '',
		];
		if ($authorization !== '') {
			$fields['auth'] = 'apikey';
			$fields['authorizationHeader'] = 'Authorization';
			$fields['apikey'] = $authorization;
		}

		return $fields;
	}//end ownedFields()

	/**
	 * The readable fingerprint of an Authorization value: empty for none.
	 *
	 * @param string $authorization The value.
	 *
	 * @return string The sha256, or '' for no value.
	 */
	private static function authorizationHash(string $authorization): string {
		if ($authorization === '') {
			return '';
		}

		return hash('sha256', $authorization);
	}//end authorizationHash()

	/**
	 * Answer a request for a Source of its own that exists: refuse another app's, update a changed one.
	 *
	 * @param SourceRequestedEvent $event    The request.
	 * @param ObjectEntity         $existing The Source stored under the slug.
	 * @param string               $location The requested location.
	 * @param string               $slug     The slug.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-requested-event/spec.md
	 */
	private function answerOwned(SourceRequestedEvent $event, ObjectEntity $existing, string $location, string $slug): void {
		$data = $existing->getObject();
		$configuration = (array)($data['configuration'] ?? []);
		$owner = (array)($configuration[self::OWNER_KEY] ?? []);
		if (($owner['app'] ?? null) !== $event->getSourceApp()) {
			$event->refuse(refusal: 'the Source "' . $slug . '" exists and does not belong to ' . $event->getSourceApp());
			return;
		}

		$stale = ((string)($data['location'] ?? '') !== $location)
			|| ((string)($configuration[self::AUTHORIZATION_HASH_KEY] ?? '') !== self::authorizationHash(authorization: (string)$event->getAuthorization()));
		if ($stale === true) {
			$this->store->updateSource(
				uuid: (string)$existing->getUuid(),
				changes: array_replace_recursive(['location' => $location], self::ownedFields(event: $event))
			);
			$this->logger->info(
				'Integriq: a requested Source of its own was updated to follow its record',
				self::audit(event: $event, location: $location, slug: $slug)
			);
		}

		$event->setSource(sourceId: (string)$existing->getUuid(), sourceSlug: $slug, created: false);
	}//end answerOwned()

	/**
	 * Who asked, for what and where: the audit context of every find, create and update.
	 *
	 * @param SourceRequestedEvent $event    The request.
	 * @param string               $location The normalised location.
	 * @param string               $slug     The slug.
	 *
	 * @return array<string, string> The context.
	 */
	private static function audit(SourceRequestedEvent $event, string $location, string $slug): array {
		return [
			'sourceApp' => $event->getSourceApp(),
			'purpose' => $event->getPurpose(),
			'userId' => ($event->getUserId() ?? 'system'),
			'location' => $location,
			'slug' => $slug,
		];
	}//end audit()
}//end class

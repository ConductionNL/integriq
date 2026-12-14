<?php

/**
 * Integriq ConnectionCallService.
 *
 * Calls the source an administrator linked to a connection an app declared.
 * The app names its connection key and a request below the source's
 * location; the call runs through the call engine with the source's own
 * credential, so the app never holds it. Every outcome is an answer or a
 * structured refusal: nothing here throws to the caller.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\PassHeaderRules;
use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One call through a declared, linked connection.
 *
 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
 */
class ConnectionCallService {

	/**
	 * The connection key is not one the app declared.
	 *
	 * @var string
	 */
	public const NOT_DECLARED = 'not-declared';

	/**
	 * The connection is declared but no source is linked to it.
	 *
	 * @var string
	 */
	public const NOT_LINKED = 'not-linked';

	/**
	 * The request is not one this command makes.
	 *
	 * @var string
	 */
	public const INVALID = 'invalid';

	/**
	 * The call engine could not make the call.
	 *
	 * @var string
	 */
	public const CALL_FAILED = 'call-failed';

	/**
	 * The methods a connection may be called with.
	 *
	 * @var list<string>
	 */
	public const METHODS = ['GET', 'POST'];

	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface $store       Reads the app's connection rows and the linked source.
	 * @param CallServiceInterface     $callService Makes and logs the call.
	 * @param LoggerInterface          $logger      Records refused and failed calls.
	 * @param PassHeaderRules          $passHeaders Decides which caller headers a connection lets through.
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $store,
		private readonly CallServiceInterface $callService,
		private readonly LoggerInterface $logger,
		private readonly PassHeaderRules $passHeaders=new PassHeaderRules(),
	) {
	}//end __construct()

	/**
	 * Call an app's declared connection.
	 *
	 * @param string                   $app           The calling app id.
	 * @param string                   $connectionKey The declared connection key.
	 * @param string                   $method        `GET` or `POST`.
	 * @param string                   $path          The path below the source's location.
	 * @param array<string,mixed>      $query         Query parameters, scalar values only.
	 * @param array<mixed>|string|null $body          A POST body: an array is sent as JSON.
	 * @param array<mixed>             $headers       Caller headers; only those the declaration lists in `passHeaders` are sent.
	 *
	 * @return array{status:int,body:mixed,sourceSlug:string}|array{refusal:array{code:string,reason:string}}
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#requirement-a-connection-call-honours-its-declaration-req-conn-010
	 */
	public function call(
		string $app,
		string $connectionKey,
		string $method = 'GET',
		string $path = '',
		array $query = [],
		array|string|null $body = null,
		array $headers = [],
	): array {
		$method = strtoupper(trim($method));
		$linked = $this->validSource(app: $app, key: $connectionKey, method: $method, path: $path, query: $query);
		if (isset($linked['refusal']) === true) {
			return $linked;
		}

		$config = self::callConfig(method: $method, query: $query, body: $body);
		$passed = $this->passHeaders->passed(headers: $headers, declaration: $linked['declaration']);
		if ($passed !== []) {
			$config['headers'] = array_merge(($config['headers'] ?? []), $passed);
		}

		// A connection declared with withholdBodies runs every call that way, whatever the caller asked (REQ-CONN-010).
		$config['withholdBodies'] = (($linked['declaration']['withholdBodies'] ?? false) === true);
		return $this->callSource(app: $app, key: $connectionKey, source: $linked['source'], method: $method, path: $path, config: $config);
	}//end call()

	/**
	 * The linked source for a well-formed request, or the refusal of the request or the connection.
	 *
	 * @param string              $app    The calling app id.
	 * @param string              $key    The declared connection key.
	 * @param string              $method The upper-cased method.
	 * @param string              $path   The path below the source's location.
	 * @param array<string,mixed> $query  Query parameters.
	 *
	 * @return array{source:ObjectEntity,title:string,declaration:array<string|int,mixed>}|array{refusal:array{code:string,reason:string}}
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	private function validSource(string $app, string $key, string $method, string $path, array $query): array {
		$invalid = self::requestRefusal(method: $method, path: $path, query: $query);
		if ($invalid !== null) {
			return $this->refused(app: $app, key: $key, code: self::INVALID, reason: $invalid);
		}

		return $this->linkedSource(app: $app, connectionKey: $key);
	}//end validSource()

	/**
	 * Send the request to the linked source and shape its answer.
	 *
	 * @param string              $app           The calling app id.
	 * @param string              $key           The declared connection key.
	 * @param ObjectEntity        $source        The linked source.
	 * @param string              $method        `GET` or `POST`.
	 * @param string              $path          The path below the source's location.
	 * @param array<string,mixed> $config        The call configuration.
	 *
	 * @return array{status:int,body:mixed,sourceSlug:string}|array{refusal:array{code:string,reason:string}}
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	private function callSource(string $app, string $key, ObjectEntity $source, string $method, string $path, array $config): array {
		$slug = (string)($source->getObject()['slug'] ?? '');

		try {
			$withhold = ($config['withholdBodies'] ?? false) === true;
			unset($config['withholdBodies']);
			$callLog = $this->callService->call(source: $source, endpoint: $path, method: $method, config: $config, withholdBodies: $withhold);
		} catch (Throwable $e) {
			$reason = sprintf('The call to the source "%s" failed: %s', $slug, $e->getMessage());
			return $this->refused(app: $app, key: $key, code: self::CALL_FAILED, reason: $reason);
		}

		return self::answer(data: $callLog->getObject(), slug: $slug);
	}//end callSource()

	/**
	 * The caller's answer from a call log: status, decoded body and source slug.
	 *
	 * @param array<string,mixed> $data The call log's payload.
	 * @param string              $slug The source slug.
	 *
	 * @return array{status:int,body:mixed,sourceSlug:string}
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	private static function answer(array $data, string $slug): array {
		$response = $data['response'] ?? [];
		if (is_array($response) === false) {
			$response = [];
		}

		return [
			'status' => (int)($data['statusCode'] ?? $response['statusCode'] ?? 0),
			'body' => self::decodedBody(body: $response['body'] ?? null),
			'sourceSlug' => $slug,
		];
	}//end answer()

	/**
	 * The source linked to an app's declared connection, or the refusal.
	 *
	 * @param string $app           The app id.
	 * @param string $connectionKey The connection key.
	 *
	 * @return array{source:ObjectEntity,title:string,declaration:array<string|int,mixed>}|array{refusal:array{code:string,reason:string}}
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	public function linkedSource(string $app, string $connectionKey): array {
		$row = $this->declaredRow(app: $app, connectionKey: $connectionKey);

		if ($row === null) {
			$reason = sprintf('The app "%s" declares no connection "%s".', $app, $connectionKey);
			return $this->refused(app: $app, key: $connectionKey, code: self::NOT_DECLARED, reason: $reason);
		}

		$title    = (string)($row['title'] ?? $connectionKey);
		$source   = $this->sourceOf(row: $row);
		if ($source === null) {
			$reason = sprintf('The connection "%s" is not linked to a source yet.', $title);
			return $this->refused(app: $app, key: $connectionKey, code: self::NOT_LINKED, reason: $reason);
		}

		$declaration = $row['declaration'] ?? [];
		if (is_array($declaration) === false) {
			$declaration = [];
		}

		return ['source' => $source, 'title' => $title, 'declaration' => $declaration];
	}//end linkedSource()

	/**
	 * The source a connection row is linked to, or null when it names none or the source is gone.
	 *
	 * @param array<string,mixed> $row The app's connection row.
	 *
	 * @return ObjectEntity|null
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	private function sourceOf(array $row): ?ObjectEntity {
		$sourceId = (string)($row['source'] ?? '');
		if ($sourceId === '') {
			return null;
		}

		return $this->store->findSource(uuid: $sourceId);
	}//end sourceOf()

	/**
	 * The app's declared connection row for a key, or null when it declares none.
	 *
	 * @param string $app           The app id.
	 * @param string $connectionKey The connection key.
	 *
	 * @return array<string,mixed>|null The row's data.
	 */
	private function declaredRow(string $app, string $connectionKey): ?array {
		if (in_array('', [$app, $connectionKey], true) === true) {
			return null;
		}

		foreach ($this->store->findRows(app: $app) as $candidate) {
			if (self::isConnection(candidate: $candidate, app: $app, connectionKey: $connectionKey) === true) {
				return $candidate['data'];
			}
		}

		return null;
	}//end declaredRow()

	/**
	 * Whether a connection row is this app's connection under this key.
	 *
	 * @param mixed  $candidate     The row, its fields under `data`.
	 * @param string $app           The app id.
	 * @param string $connectionKey The connection key.
	 *
	 * @return bool
	 */
	private static function isConnection(mixed $candidate, string $app, string $connectionKey): bool {
		$data = ($candidate['data'] ?? null);

		return is_array($data) === true && ($data['app'] ?? null) === $app && ($data['key'] ?? null) === $connectionKey;
	}//end isConnection()

	/**
	 * Why a request is not one this command makes, or null when it is.
	 *
	 * The path is appended to the source's location and may not leave it: no
	 * scheme or host, no `..` segment, no query, fragment or credentials of
	 * its own, no backslash or control character.
	 *
	 * @param string              $method The upper-cased method.
	 * @param string              $path   The path.
	 * @param array<string,mixed> $query  The query.
	 *
	 * @return string|null The reason, or null.
	 *
	 * @spec openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001
	 */
	public static function requestRefusal(string $method, string $path, array $query): ?string {
		if (in_array($method, self::METHODS, true) === false) {
			return sprintf('The method "%s" is not allowed; use GET or POST.', $method);
		}

		if (self::pathLeavesSource(path: $path) === true) {
			return 'The path must start with "/" and stay below the source\'s location.';
		}

		if (self::queryIsFlat(query: $query) === false) {
			return 'Query parameters must be named and hold a single value each.';
		}

		return null;
	}//end requestRefusal()

	/**
	 * Whether a non-empty path could leave the source's location (see requestRefusal()).
	 *
	 * @param string $path The path.
	 *
	 * @return bool True when the path is refused.
	 */
	private static function pathLeavesSource(string $path): bool {
		if ($path === '') {
			return false;
		}

		return str_starts_with($path, '/') === false
			|| str_starts_with($path, '//') === true
			|| preg_match('/[\\\\?#@\x00-\x1F\x7F]|:\/\//', $path) === 1
			|| in_array('..', explode('/', rawurldecode($path)), true) === true;
	}//end pathLeavesSource()

	/**
	 * Whether every query parameter is named and holds one scalar (or null).
	 *
	 * @param array<string,mixed> $query The query.
	 *
	 * @return bool
	 */
	private static function queryIsFlat(array $query): bool {
		foreach ($query as $name => $value) {
			if (is_string($name) === false || ($value !== null && is_scalar($value) === false)) {
				return false;
			}
		}

		return true;
	}//end queryIsFlat()

	/**
	 * The call engine configuration for the request.
	 *
	 * @param string                   $method The method.
	 * @param array<string,mixed>      $query  The query.
	 * @param array<mixed>|string|null $body   The body.
	 *
	 * @return array<string,mixed> The configuration.
	 */
	private static function callConfig(string $method, array $query, array|string|null $body): array {
		$config = [];
		if ($query !== []) {
			$config['query'] = $query;
		}

		if ($method !== 'POST' || $body === null) {
			return $config;
		}

		if (is_array($body) === true) {
			return array_merge($config, ['body' => (string)json_encode($body), 'headers' => ['Content-Type' => 'application/json']]);
		}

		$config['body'] = $body;
		return $config;
	}//end callConfig()

	/**
	 * A response body as decoded JSON, or as the raw text when it is not JSON.
	 *
	 * @param mixed $body The body the call log holds.
	 *
	 * @return mixed The body.
	 */
	private static function decodedBody(mixed $body): mixed {
		if (is_string($body) === false) {
			return $body;
		}

		$decoded = json_decode($body, true);
		if ($decoded === null && trim($body) !== 'null') {
			return $body;
		}

		return $decoded;
	}//end decodedBody()

	/**
	 * Log a refusal and return it.
	 *
	 * @param string $app    The app id.
	 * @param string $key    The connection key.
	 * @param string $code   The refusal code.
	 * @param string $reason The reason.
	 *
	 * @return array{refusal:array{code:string,reason:string}}
	 */
	private function refused(string $app, string $key, string $code, string $reason): array {
		$this->logger->info(
			'Integriq: a connection call was refused',
			['app' => $app, 'connection' => $key, 'code' => $code]
		);

		return ['refusal' => ['code' => $code, 'reason' => $reason]];
	}//end refused()
}//end class

<?php

/**
 * A transport that answers e-Boekhouden calls from the documented fixtures and records every call.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\Saas\Accounting;

use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenTransport;

/**
 * Fixture-backed transport; a queued answer for a path wins over its fixture.
 */
class FixtureTransport implements EBoekhoudenTransport {

	/**
	 * Every call: method, url, headers, json.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $calls = [];

	/**
	 * Answers queued per "METHOD path", used before the fixture.
	 *
	 * @var array<string,array<int,array{status:int,headers:array<string,string>,body:string}>>
	 */
	public array $queued = [];

	/**
	 * {@inheritDoc}
	 *
	 * @param string                   $method  HTTP method.
	 * @param string                   $url     Absolute URL.
	 * @param array<string,string>     $headers Headers.
	 * @param array<string,mixed>|null $json    Body.
	 *
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public function send(string $method, string $url, array $headers, ?array $json): array {
		$this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'json' => $json];
		$path = (string) parse_url($url, PHP_URL_PATH);
		$key  = $method.' '.$path;
		if (empty($this->queued[$key]) === false) {
			return array_shift($this->queued[$key]);
		}

		$dir = __DIR__.'/../../../../../fixtures/eboekhouden/documented/';
		$map = [
			'POST /v1/session' => 'session.json',
			'GET /v1/ledger' => 'ledger.json',
			'GET /v1/relation' => 'relation.json',
			'GET /v1/mutation' => 'mutation.json',
			'GET /v1/ledger/balances' => 'balances-2026-11.json',
		];
		if ($method === 'DELETE') {
			return ['status' => 200, 'headers' => [], 'body' => '{}'];
		}

		$file = ($map[$key] ?? null);
		if ($file === null && preg_match('#^GET /v1/(relation|mutation)/(\d+)$#', $key, $m) === 1) {
			$file = $m[1].'-'.$m[2].'.json';
		}

		if ($file === null || is_file($dir.$file) === false) {
			return ['status' => 404, 'headers' => [], 'body' => '{}'];
		}

		$body = (string) file_get_contents($dir.$file);
		if ($key === 'GET /v1/mutation') {
			parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
			$after   = (int) ($query['id']['gt'] ?? 0);
			$decoded = json_decode($body, true);
			$decoded['items'] = array_values(array_filter($decoded['items'], static fn (array $i): bool => $i['id'] > $after));
			$body = (string) json_encode($decoded);
		}

		return ['status' => 200, 'headers' => [], 'body' => $body];
	}//end send()

	/**
	 * The calls that are not the session login or logout.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function dataCalls(): array {
		return array_values(array_filter($this->calls, static fn (array $c): bool => str_ends_with((string) parse_url($c['url'], PHP_URL_PATH), '/v1/session') === false));
	}//end dataCalls()
}//end class

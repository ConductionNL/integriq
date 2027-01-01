<?php

/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use OCA\Integriq\Service\AppRegistration\PublicUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a provider can reach a webhook address: only a public host counts.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
#[CoversClass(PublicUrl::class)]
final class PublicUrlTest extends TestCase {

	/**
	 * Addresses and whether a provider on the internet can reach them.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function addresses(): array {
		return [
			'a public domain'               => ['https://nextcloud.example.org/index.php/apps/integriq/api/webhooks', true],
			'a public domain in capitals'   => ['https://Cloud.Example.NL/hook', true],
			'a public IPv4 address'         => ['https://8.8.8.8/hook', true],
			'a public IPv6 address'         => ['https://[2001:4860:4860::8888]/hook', true],
			'localhost'                     => ['http://localhost:8080/hook', false],
			'a .localhost name'             => ['http://nextcloud.localhost/hook', false],
			'a .local name'                 => ['http://nextcloud.local/hook', false],
			'a .internal name'              => ['https://cloud.corp.internal/hook', false],
			'a .test name'                  => ['https://app.test/hook', false],
			'a .lan name'                   => ['http://nas.lan/hook', false],
			'a .home name'                  => ['http://router.home/hook', false],
			'a private IPv4 address'        => ['http://192.168.1.20/hook', false],
			'a 10. private address'         => ['http://10.0.0.5/hook', false],
			'the loopback address'          => ['http://127.0.0.1/hook', false],
			'the IPv6 loopback'             => ['http://[::1]/hook', false],
			'a single-label host'           => ['http://nextcloud/hook', false],
			'no host at all'                => ['/index.php/apps/integriq/hook', false],
			'an empty string'               => ['', false],
		];
	}//end addresses()

	/**
	 * A webhook is only offered to a provider when its host is reachable from the internet.
	 *
	 * @param string $url      The webhook address.
	 * @param bool   $expected Whether it is public.
	 *
	 * @return void
	 */
	#[DataProvider('addresses')]
	public function testIsPublic(string $url, bool $expected): void {
		self::assertSame(expected: $expected, actual: (new PublicUrl())->isPublic(url: $url));
	}//end testIsPublic()
}//end class

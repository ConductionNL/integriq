<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\OutboundContentGuard
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\OutboundContentGuard;

use InvalidArgumentException;
use OCA\Integriq\Service\OutboundContentGuard\DenylistSource;
use OCA\Integriq\Service\OutboundContentGuard\OutboundContentGuard;
use OCA\Integriq\Service\OutboundContentGuard\ScrubProfile;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The scrub profile and the guard's profile-driven scrub.
 */
final class ScrubProfileTest extends TestCase {

	/**
	 * A guard with one denylisted name.
	 *
	 * @param LoggerInterface|null $logger The logger.
	 *
	 * @return OutboundContentGuard
	 */
	private function guard(?LoggerInterface $logger=null): OutboundContentGuard {
		$source = $this->createMock(DenylistSource::class);
		$source->method('entries')->willReturn([['name' => 'Gemeente Voorbeeldstad', 'type' => 'client_name']]);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('test-secret');

		return new OutboundContentGuard(denylist: $source, config: $config, logger: ($logger ?? $this->createMock(LoggerInterface::class)));
	}//end guard()

	/**
	 * A missing key takes the default; the default keeps every type.
	 *
	 * @return void
	 */
	public function testDefaults(): void {
		$profile = ScrubProfile::fromConfig(config: ['fields' => ['x']]);

		$this->assertSame(ScrubProfile::DETECTORS, $profile->detectors);
		$this->assertNull($profile->types);
		$this->assertSame([], $profile->everyOccurrence);
		$this->assertNull($profile->personContext);
		$this->assertTrue($profile->keeps(type: 'anything'));
		$this->assertFalse(ScrubProfile::fromConfig(config: ['types' => ['bsn']])->keeps(type: 'iban'));
	}//end testDefaults()

	/**
	 * Configuration that is not a list of strings, or names an unknown detector, is refused.
	 *
	 * @return void
	 */
	public function testInvalidConfigurationIsRefused(): void {
		foreach ([['detectors' => ['dna']], ['types' => 'bsn'], ['types' => ['a' => 'bsn']], ['personContext' => [1]]] as $config) {
			try {
				ScrubProfile::fromConfig(config: $config);
				$this->fail('accepted ' . json_encode($config));
			} catch (InvalidArgumentException $exception) {
				$this->assertNotSame('', $exception->getMessage());
			}
		}
	}//end testInvalidConfigurationIsRefused()

	/**
	 * The default profile gives what the publish check gives, without its log line.
	 *
	 * @return void
	 */
	public function testTheDefaultProfileIsThePublishCheck(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');
		$text   = 'Gemeente Voorbeeldstad, BSN 111222333, mail jan@example.org, wachtwoord: Zomer2026!';

		$scrubbed = $this->guard(logger: $logger)->scrub(text: $text, profile: new ScrubProfile());

		$this->assertSame($this->guard()->check(text: $text)->redacted, $scrubbed->redacted);
		$this->assertSame(['client_name' => 1, 'bsn' => 1, 'email' => 1, 'password' => 1], $scrubbed->countsByType());
	}//end testTheDefaultProfileIsThePublishCheck()

	/**
	 * The BSN rules ported from the private-mode scrub hold in the guard itself.
	 *
	 * @return void
	 */
	public function testPortedBsnRules(): void {
		$this->assertFalse($this->guard()->check(text: 'bsn111222333 genoteerd')->blocked());
		$this->assertFalse($this->guard()->check(text: 'BSN 111222333x genoteerd')->blocked());
		$this->assertFalse($this->guard()->check(text: 'duurde (12 ms) 111222333 lang')->blocked());
		$this->assertTrue($this->guard()->check(text: 'BSN 111222333 genoteerd')->blocked());
	}//end testPortedBsnRules()
}//end class

<?php
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\SetupCheck;

use OCA\Integriq\Outbound\Identity\UnsubscribeTokenService;
use OCA\Integriq\SetupCheck\ShortLinkBaseCheck;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;

/**
 * The setup check warns while the SMS stop text would not fit, and names the key that fixes it.
 *
 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
 */
final class ShortLinkBaseCheckTest extends TestCase {

	private function check(string $shortBase, string $instanceUrl): ShortLinkBaseCheck {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')
			->with('integriq', UnsubscribeTokenService::CONFIG_SHORT_BASE, '')
			->willReturn($shortBase);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->with('/')->willReturn($instanceUrl);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new ShortLinkBaseCheck(appConfig: $config, urls: $urls, l10n: $l10n);
	}//end check()

	public function testShortInstanceHostWithoutShortBasePasses(): void {
		$result = $this->check(shortBase: '', instanceUrl: 'https://nc.nl/')->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testLongInstanceHostWithoutShortBaseWarnsAndNamesTheKey(): void {
		$result = $this->check(shortBase: '', instanceUrl: 'https://samenwerken.gemeente-zuiddrecht.nl/')->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString(UnsubscribeTokenService::CONFIG_SHORT_BASE, (string)$result->getDescription());
		$this->assertStringContainsString('without a stop link', (string)$result->getDescription());
	}

	public function testShortBaseRescuesALongInstanceHost(): void {
		$result = $this->check(shortBase: 'https://zd.nl/', instanceUrl: 'https://samenwerken.gemeente-zuiddrecht.nl/')->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testAShortBaseThatIsStillTooLongWarns(): void {
		$result = $this->check(shortBase: 'https://unsubscribe.samenwerken.gemeente-zuiddrecht.nl', instanceUrl: 'https://nc.nl/')->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('Set it to a shorter host', (string)$result->getDescription());
	}

	public function testStopTextLengthMatchesTheServiceFormat(): void {
		// 'Stop:' (5) + 'zd.nl' (5) + '/u/' (3) + 10-character id.
		$this->assertSame(23, ShortLinkBaseCheck::stopTextLength(base: 'https://zd.nl/'));
	}
}

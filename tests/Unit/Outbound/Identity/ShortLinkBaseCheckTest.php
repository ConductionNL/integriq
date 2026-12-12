<?php
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Outbound\Identity\UnsubscribeTokenService;
use OCA\Integriq\Outbound\Identity\ShortLinkBaseCheck;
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

	/**
	 * Build the check over one short link base and one instance url.
	 *
	 * @param string $shortBase   The value of outbound.short_link_base.
	 * @param string $instanceUrl The instance's absolute url.
	 *
	 * @return ShortLinkBaseCheck
	 */
	private function check(string $shortBase, string $instanceUrl): ShortLinkBaseCheck {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')
			->with('integriq', UnsubscribeTokenService::CONFIG_SHORT_BASE, '')
			->willReturn($shortBase);

		$urls = $this->createMock(originalClassName: IURLGenerator::class);
		$urls->method('getAbsoluteURL')->with('/')->willReturn($instanceUrl);

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new ShortLinkBaseCheck(appConfig: $config, urls: $urls, l10n: $l10n);
	}//end check()

	/**
	 * A short instance host fits the stop text without a short link base.
	 *
	 * @return void
	 */
	public function testShortInstanceHostWithoutShortBasePasses(): void {
		$result = $this->check(shortBase: '', instanceUrl: 'https://nc.nl/')->run();

		$this->assertSame(expected: SetupResult::SUCCESS, actual: $result->getSeverity());
	}

	/**
	 * A long instance host without a short link base warns and names the key.
	 *
	 * @return void
	 */
	public function testLongInstanceHostWithoutShortBaseWarnsAndNamesTheKey(): void {
		$result = $this->check(shortBase: '', instanceUrl: 'https://samenwerken.gemeente-zuiddrecht.nl/')->run();

		$this->assertSame(expected: SetupResult::WARNING, actual: $result->getSeverity());
		$this->assertStringContainsString(needle: UnsubscribeTokenService::CONFIG_SHORT_BASE, haystack: (string)$result->getDescription());
		$this->assertStringContainsString(needle: 'without a stop link', haystack: (string)$result->getDescription());
	}

	/**
	 * A short link base makes a long instance host fit.
	 *
	 * @return void
	 */
	public function testShortBaseRescuesALongInstanceHost(): void {
		$result = $this->check(shortBase: 'https://zd.nl/', instanceUrl: 'https://samenwerken.gemeente-zuiddrecht.nl/')->run();

		$this->assertSame(expected: SetupResult::SUCCESS, actual: $result->getSeverity());
	}

	/**
	 * A short link base that is still too long warns.
	 *
	 * @return void
	 */
	public function testAShortBaseThatIsStillTooLongWarns(): void {
		$result = $this->check(shortBase: 'https://unsubscribe.samenwerken.gemeente-zuiddrecht.nl', instanceUrl: 'https://nc.nl/')->run();

		$this->assertSame(expected: SetupResult::WARNING, actual: $result->getSeverity());
		$this->assertStringContainsString(needle: 'Set it to a shorter host', haystack: (string)$result->getDescription());
	}

	/**
	 * The length follows the service's `Stop:<host>/u/<id>` format.
	 *
	 * @return void
	 */
	public function testStopTextLengthMatchesTheServiceFormat(): void {
		// 'Stop:' (5) + 'zd.nl' (5) + '/u/' (3) + 10-character id.
		$this->assertSame(expected: 23, actual: ShortLinkBaseCheck::stopTextLength(base: 'https://zd.nl/'));
	}

	/**
	 * The overview page lists the check by its translated name under `system`.
	 *
	 * @return void
	 */
	public function testNameAndCategory(): void {
		$check = $this->check(shortBase: '', instanceUrl: 'https://zd.nl/');

		$this->assertSame(expected: 'Integriq: SMS stop link', actual: $check->getName());
		$this->assertSame(expected: 'system', actual: $check->getCategory());
	}
}

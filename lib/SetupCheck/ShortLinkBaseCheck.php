<?php

/**
 * Integriq — the SMS short link setup check.
 *
 * @category SetupCheck
 * @package  OCA\Integriq\SetupCheck
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\SetupCheck;

use OCA\Integriq\Outbound\Identity\UnsubscribeTokenService;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Warns before an SMS goes out without its stop link: the stop text
 * `Stop:<host>/u/<id>` must fit UnsubscribeTokenService::SMS_TEXT_MAX
 * characters, and with a long host and no short link base it does not.
 * It changes nothing; the warning names the key that fixes it.
 *
 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
 */
class ShortLinkBaseCheck implements ISetupCheck {
	/**
	 * Constructor.
	 *
	 * @param IAppConfig    $appConfig Holds outbound.short_link_base.
	 * @param IURLGenerator $urls      Gives this instance's own host.
	 * @param IL10N         $l10n      The texts.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IURLGenerator $urls,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The category on the overview page.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	public function getCategory(): string {
		return 'system';
	}//end getCategory()

	/**
	 * The name on the overview page.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	public function getName(): string {
		return $this->l10n->t('Integriq: SMS stop link');
	}//end getName()

	/**
	 * Run the check.
	 *
	 * @return SetupResult
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SetupResult's named constructors are the only way Nextcloud offers to build one.
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	public function run(): SetupResult {
		$configured = trim($this->appConfig->getValueString('integriq', UnsubscribeTokenService::CONFIG_SHORT_BASE, ''));
		$base       = $configured;
		if ($base === '') {
			$base = rtrim($this->urls->getAbsoluteURL('/'), '/') . '/apps/integriq';
		}

		$length = self::stopTextLength(base: $base);
		if ($length <= UnsubscribeTokenService::SMS_TEXT_MAX) {
			return SetupResult::success($this->l10n->t('SMS messages carry a stop link that fits %d characters.', [UnsubscribeTokenService::SMS_TEXT_MAX]));
		}

		$parameters = [UnsubscribeTokenService::CONFIG_SHORT_BASE, $length, UnsubscribeTokenService::SMS_TEXT_MAX];
		if ($configured === '') {
			return SetupResult::warning(
				// phpcs:ignore Generic.Files.LineLength.MaxExceeded -- one translatable sentence; splitting it breaks the l10n catalogue match.
				$this->l10n->t('SMS messages go out without a stop link: this instance\'s host makes the stop text %2$d characters, more than %3$d. Set the Integriq app setting %1$s to a short host that forwards /u/<id> to this instance, for example sms.example.nl.', $parameters)
			);
		}

		return SetupResult::warning(
			// phpcs:ignore Generic.Files.LineLength.MaxExceeded -- one translatable sentence; splitting it breaks the l10n catalogue match.
			$this->l10n->t('SMS messages go out without a stop link: the Integriq app setting %1$s makes the stop text %2$d characters, more than %3$d. Set it to a shorter host.', $parameters)
		);
	}//end run()

	/**
	 * The length of the shortest stop text a base allows, the way
	 * UnsubscribeTokenService builds it: `Stop:<base>/u/<id>`, without scheme
	 * or trailing slash.
	 *
	 * @param string $base The short link base or the instance's own base.
	 *
	 * @return int
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	public static function stopTextLength(string $base): int {
		$host = rtrim((string)preg_replace('#^https?://#i', '', $base), '/');

		return mb_strlen('Stop:' . $host . '/u/') + UnsubscribeTokenService::SHORT_ID_LENGTH;
	}//end stopTextLength()
}//end class

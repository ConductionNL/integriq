<?php

/**
 * The initiator role a ZGW registration gives the applicant.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Registration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/form-submission-registration-targets/specs/submission-registration/spec.md#requirement-an-app-registers-a-submission-through-one-typed-command-req-sreg-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Registration;

/**
 * Turns a hand-over's applicant into the body of a Zaken API initiator role.
 *
 * The leg adds the case url and the roltype once both are known.
 *
 * @spec openspec/changes/form-submission-registration-targets/specs/submission-registration/spec.md#requirement-an-app-registers-a-submission-through-one-typed-command-req-sreg-002
 */
final class ZgwInitiator {

	/**
	 * The initiator role for the applicant: a BSN as natuurlijk_persoon, a KvK
	 * number as niet_natuurlijk_persoon; null without an applicant.
	 *
	 * @param array<string,mixed> $applicant The hand-over's applicant: `kind` and `value`.
	 *
	 * @return array<string,mixed>|null The role without its case and roltype, or null.
	 *
	 * @spec openspec/changes/form-submission-registration-targets/specs/submission-registration/spec.md#requirement-an-app-registers-a-submission-through-one-typed-command-req-sreg-002
	 */
	public static function role(array $applicant): ?array {
		$value = trim((string)($applicant['value'] ?? ''));
		$kinds = [
			'bsn' => ['natuurlijk_persoon', ['inpBsn' => $value]],
			'kvk' => ['niet_natuurlijk_persoon', ['kvkNummer' => $value]],
		];
		$kind  = ($kinds[(string)($applicant['kind'] ?? '')] ?? null);
		if ($value === '' || $kind === null) {
			return null;
		}

		return [
			'betrokkeneType' => $kind[0],
			'omschrijvingGeneriek' => 'initiator',
			'roltoelichting' => 'Indiener',
			'betrokkeneIdentificatie' => $kind[1],
		];
	}//end role()
}//end class

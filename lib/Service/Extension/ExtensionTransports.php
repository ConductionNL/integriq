<?php

/**
 * Integriq ExtensionTransports.
 *
 * The transports of a connector service together with those extension apps contributed.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Extension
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
 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Extension;

/**
 * For a service with `$providers`, `$extensions` and an `EXTENSION_SEAM` constant.
 */
trait ExtensionTransports {

	/**
	 * The transports with the extension apps' contributions, once asked for.
	 *
	 * @var list<object>|null
	 */
	private ?array $allProviders = null;

	/**
	 * The transports of this service followed by those extension apps contributed, asked for once.
	 *
	 * @return list<object>
	 *
	 * @spec openspec/specs/fsc-connectivity/spec.md#scenario-the-interface-is-the-single-seam-for-adding-a-compatible-alternative-transport
	 */
	private function allProviders(): array {
		$merger = new ExtensionProviders(extensions: $this->extensions, seam: self::EXTENSION_SEAM);
		$this->allProviders ??= $merger->merge(providers: $this->providers);

		return $this->allProviders;
	}//end allProviders()
}//end trait

<?php

/**
 * The method and endpoint path of one outbound call, as the read-only guard compares them.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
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

namespace OCA\Integriq\Service\Call;

/**
 * A method in upper case and an endpoint path without its query string or fragment.
 *
 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
 */
final class CallRequestLine {

	/**
	 * The method, upper case.
	 *
	 * @var string
	 */
	public readonly string $method;

	/**
	 * The endpoint path, without query string or fragment.
	 *
	 * @var string
	 */
	public readonly string $path;

	/**
	 * Constructor.
	 *
	 * @param string $method   The HTTP method, any case.
	 * @param string $endpoint The endpoint, with or without a query string.
	 */
	public function __construct(string $method, string $endpoint) {
		$this->method = strtoupper(trim($method));
		$this->path   = (string)preg_replace('/[?#].*$/s', '', $endpoint);
	}//end __construct()

	/**
	 * Whether the line names a method and a path.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
	 */
	public function isComplete(): bool {
		return $this->method !== '' && $this->path !== '';
	}//end isComplete()

	/**
	 * Whether both lines name the same method and the same path.
	 *
	 * @param CallRequestLine $other The other line.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
	 */
	public function equals(CallRequestLine $other): bool {
		return $this->method === $other->method && $this->path === $other->path;
	}//end equals()

	/**
	 * The line as `METHOD /path`, for a refusal message.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/source-read-only-guard/specs/http-call-engine/spec.md#requirement-a-read-only-source-sends-only-reads-req-rog-001
	 */
	public function describe(): string {
		return $this->method . ' ' . $this->path;
	}//end describe()
}//end class

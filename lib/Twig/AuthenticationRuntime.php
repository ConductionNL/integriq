<?php

/**
 * Integriq Authentication Twig Runtime.
 *
 * Runtime class invoked by the AuthenticationExtension Twig functions to
 * fetch authentication tokens for outbound calls.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Twig;

use Adbar\Dot;
use GuzzleHttp\Exception\GuzzleException;
use OCA\Integriq\Service\AuthenticationServiceInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Authentication runtime that fetches tokens for a given source configuration.
 */
class AuthenticationRuntime implements RuntimeExtensionInterface {
	/**
	 * Constructor.
	 *
	 * @param AuthenticationServiceInterface $authService Service that performs the token fetches.
	 */
	public function __construct(
		private readonly AuthenticationServiceInterface $authService,
	) {

	}//end __construct()

	/**
	 * Add an oauth token to the configuration.
	 *
	 * @param array $source The source data array (from ObjectEntity::getObject()).
	 *
	 * @return string
	 *
	 * @throws GuzzleException
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function oauthToken(array $source): string {
		$configuration = new Dot($source['configuration'] ?? [], true);

		$authConfig = $configuration->get('authentication');

		return $this->authService->fetchOAuthTokens(
			configuration: $authConfig
		);

	}//end oauthToken()

	/**
	 * Add a decos non-oauth token to the configuration.
	 *
	 * @param array $source The source data array (from ObjectEntity::getObject()).
	 *
	 * @return string
	 *
	 * @throws GuzzleException
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function decosToken(array $source): string {
		$configuration = new Dot($source['configuration'] ?? [], true);

		$authConfig = $configuration->get('authentication');

		return $this->authService->fetchDecosToken(
			configuration: $authConfig
		);

	}//end decosToken()

	/**
	 * Add a jwt token to the configuration.
	 *
	 * @param array $source The source data array (from ObjectEntity::getObject()).
	 *
	 * @return string
	 *
	 * @throws GuzzleException
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function jwtToken(array $source): string {
		$configuration = new Dot($source['configuration'] ?? [], true);

		$authConfig = $configuration->get('authentication');

		return $this->authService->fetchJWTToken(
			configuration: $authConfig
		);

	}//end jwtToken()

	/**
	 * The access token of a source whose authentication is a signed JWT exchange.
	 *
	 * @param array $source The source data array (from ObjectEntity::getObject()).
	 *
	 * @return string
	 *
	 * @spec openspec/changes/signed-jwt-exchange-authentication/specs/source-authentication/spec.md#requirement-a-source-authenticates-by-a-signed-jwt-token-exchange-req-sja-001
	 */
	public function signedJwtExchangeToken(array $source): string {
		return $this->authService->fetchSignedJwtExchangeToken(
			configuration: (array) ($source['configuration']['authentication'] ?? [])
		);

	}//end signedJwtExchangeToken()
}//end class

<?php

/**
 * Integriq NotuBiz Connector Service
 *
 * Service for bidirectional integration with the NotuBiz raadsinformatiesysteem.
 * Pushes vergaderstukken to NotuBiz and supports OAuth2 token management.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-6
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use Psr\Log\LoggerInterface;

/**
 * Service for NotuBiz RIS integration.
 *
 * Handles vergaderstuk push with OAuth2 authentication, token refresh,
 * and multiple vergadertype support (college, raad, commissie).
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-6
 */
class NotuBizConnectorService {

	/**
	 * Supported vergadertype codes and their NotuBiz API names.
	 *
	 * @var array<string,string>
	 */
	private const VERGADERTYPE_MAP = [
		'college' => 'collegevergadering',
		'raad' => 'raadsvergadering',
		'commissie' => 'commissievergadering',
		// Aliases.
		'collegevergadering' => 'collegevergadering',
		'raadsvergadering' => 'raadsvergadering',
		'commissievergadering' => 'commissievergadering',
	];

	/**
	 * NotuBizConnectorService constructor.
	 *
	 * @param CallServiceInterface $callService The call service for API requests.
	 * @param AuthenticationService $authenticationService Service for OAuth2 token management.
	 * @param LoggerInterface $logger Logger for error handling.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-6
	 */
	public function __construct(
		private readonly CallServiceInterface $callService,
		private readonly AuthenticationService $authenticationService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Test the connection to a NotuBiz API source.
	 *
	 * Makes a lightweight API call to fetch organisatie details from NotuBiz.
	 *
	 * @param ObjectEntity $source The NotuBiz source configuration.
	 *
	 * @return array{success: bool, message: string} Result with success flag and message.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-6
	 */
	public function testConnection(ObjectEntity $source): array {
		$config = (new CallLogReader())->sourceConfig(source: $source);
		$organisationId = $config['organisatieId'] ?? null;
		if ($organisationId === null) {
			return [
				'success' => false,
				'message' => 'Organisation ID not configured',
			];
		}

		try {
			$endpoint = '/api/v1/organisations/' . $organisationId;
			$callLog = $this->callService->call(
				source: $source,
				endpoint: $endpoint,
				method: 'GET'
			);

			$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
			if ($statusCode === 200) {
				$body = (new CallLogReader())->responseBody(callLog: $callLog);
				$name = 'unknown';
				if (is_array($body) === true) {
					$name = $body['naam'] ?? $body['name'] ?? 'unknown';
				}

				return [
					'success' => true,
					'message' => 'Connection successful — organisation: ' . $name,
				];
			}

			if ($statusCode === 401) {
				return [
					'success' => false,
					'message' => 'Authentication failed (HTTP 401) — check OAuth2 credentials',
				];
			}

			return [
				'success' => false,
				'message' => 'API returned status ' . $statusCode,
			];
		} catch (\Exception $e) {
			$this->logger->warning('NotuBiz connection test failed', ['exception' => $e->getMessage()]);
			return [
				'success' => false,
				'message' => 'Connection failed: ' . $e->getMessage(),
			];
		}//end try

	}//end testConnection()

	/**
	 * Refresh the OAuth2 access token for a NotuBiz source.
	 *
	 * Delegates token refresh to the existing AuthenticationService
	 * client_credentials flow.
	 *
	 * @param ObjectEntity $source The NotuBiz source configuration.
	 *
	 * @return bool True if token was refreshed successfully.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-6
	 */
	public function refreshToken(ObjectEntity $source): bool {
		$config = (new CallLogReader())->sourceConfig(source: $source);

		$requiredKeys = ['clientId', 'clientSecret', 'tokenEndpoint'];
		foreach ($requiredKeys as $key) {
			if (empty($config[$key]) === true) {
				$this->logger->warning(
					'NotuBiz: OAuth2 refresh skipped — missing config key',
					['key' => $key]
				);
				return false;
			}
		}

		try {
			$tokenConfig = [
				'grant_type' => 'client_credentials',
				'clientId' => $config['clientId'],
				'clientSecret' => $config['clientSecret'],
				'tokenUrl' => $config['tokenEndpoint'],
			];

			$token = $this->authenticationService->fetchOAuthTokens(configuration: $tokenConfig);
			return empty($token) === false;
		} catch (\Exception $e) {
			$this->logger->error('NotuBiz: token refresh failed', ['exception' => $e->getMessage()]);
			return false;
		}//end try

	}//end refreshToken()

	/**
	 * Map a zaaktype or vergadertype string to the NotuBiz API vergadertype code.
	 *
	 * @param string $caseType The zaaktype or vergadertype to map.
	 *
	 * @return string The NotuBiz vergadertype code.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-7
	 */
	public function mapVergadertype(string $caseType): string {
		$key = strtolower($caseType);
		return self::VERGADERTYPE_MAP[$key] ?? 'collegevergadering';
	}//end mapVergadertype()
}//end class

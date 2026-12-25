<?php

/**
 * Integriq OtelSettingsController: the administrator's OpenTelemetry export
 * settings (REQ-OTEL-005).
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-export-is-configured-by-an-administrator-req-otel-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use InvalidArgumentException;
use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Observability\Otel\OtelSettingsInterface;
use OCA\Integriq\Settings\IntegriqAdmin;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Reads and stores the OpenTelemetry export settings.
 *
 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-export-is-configured-by-an-administrator-req-otel-005
 */
class OtelSettingsController extends Controller {

	/**
	 * The OpenTelemetry export form fields and the value each takes when the request leaves it out.
	 *
	 * @var array<string, mixed>
	 */
	private const FORM_DEFAULTS = [
		'enabled' => false,
		'endpoint' => '',
		'allowLocal' => false,
		'samplingRatio' => OtelSettingsInterface::DEFAULT_SAMPLING_RATIO,
		'serviceName' => '',
		'headerName' => '',
		'credentialName' => '',
	];

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request.
	 * @param OtelSettingsInterface $settings The export settings; its refusals are already translated.
	 */
	public function __construct(
		IRequest $request,
		private readonly OtelSettingsInterface $settings,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The stored settings.
	 *
	 * @return JSONResponse The settings.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-export-is-configured-by-an-administrator-req-otel-005
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function getConfig(): JSONResponse {
		return new JSONResponse($this->settings->all());
	}//end getConfig()

	/**
	 * Store the settings; 400 with the reason when a value is refused.
	 *
	 * @return JSONResponse The stored settings, or `{error}`.
	 *
	 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-export-is-configured-by-an-administrator-req-otel-005
	 */
	#[AuthorizedAdminSetting(IntegriqAdmin::class)]
	public function setConfig(): JSONResponse {
		try {
			$stored = $this->settings->save(values: $this->submitted());
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse($stored);
	}//end setConfig()

	/**
	 * The submitted form values, each defaulted when the request leaves it out.
	 *
	 * @return array<string, mixed> The values by field name.
	 */
	private function submitted(): array {
		$values = [];
		foreach (self::FORM_DEFAULTS as $field => $default) {
			$values[$field] = $this->request->getParam($field, $default);
		}

		return $values;
	}//end submitted()
}//end class

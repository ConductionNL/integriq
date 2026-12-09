<?php

/**
 * Integriq IdpAdapterRegistry.
 *
 * Answers the adapter for one provider. The container binds one adapter; a
 * provider it does not answer to gets the dormant adapter for that provider,
 * which logs and refuses. So a provider without a live binding refuses, and
 * never falls through to another provider's adapter.
 *
 * @category Auth
 * @package  OCA\Integriq\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-a-login-starts-at-integriq-with-a-signed-single-use-state-req-idp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Auth\Idp;

use OCA\Integriq\Auth\Idp\Adapter\IdpKindAdapterFactories;
use OCA\Integriq\Exception\IdpAssertionException;
use Psr\Log\LoggerInterface;

/**
 * One adapter per provider.
 *
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-a-login-starts-at-integriq-with-a-signed-single-use-state-req-idp-001
 */
class IdpAdapterRegistry {

	/**
	 * The providers a login can be started for.
	 *
	 * @var array<int,string>
	 */
	public const PROVIDERS = [
		TrustLevelMapper::PROVIDER_DIGID,
		TrustLevelMapper::PROVIDER_EHERKENNING,
		TrustLevelMapper::PROVIDER_EIDAS,
		TrustLevelMapper::PROVIDER_YIVI,
	];

	/**
	 * Constructor.
	 *
	 * @param GovernmentIdpAdapterInterface $boundAdapter The adapter the container binds.
	 * @param LoggerInterface $logger Handed to a dormant adapter.
	 * @param IdpRegistrationService|null $registrations The per-organisation registrations and their
	 *                                                   readiness (portal-idp-broker-config); null
	 *                                                   when OpenRegister is not there.
	 * @param array<string, callable> $kindAdapters A builder per registration kind (`saml-sp`, `oidc-rp`),
	 *                                              taking the IdpRegistration; a kind without one is never live.
	 * @param IdpKindAdapterFactories|null $builtInAdapters The adapter factories this app ships per kind,
	 *                                                      used when $kindAdapters names no builder for a kind.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
	 */
	public function __construct(
		private readonly GovernmentIdpAdapterInterface $boundAdapter,
		private readonly LoggerInterface $logger,
		private readonly ?IdpRegistrationService $registrations = null,
		private readonly array $kindAdapters = [],
		private readonly ?IdpKindAdapterFactories $builtInAdapters = null,
	) {

	}//end __construct()

	/**
	 * The adapter for one provider.
	 *
	 * @param string $provider The provider id.
	 *
	 * @return GovernmentIdpAdapterInterface The adapter.
	 *
	 * @throws IdpAssertionException When the provider is not one this broker knows.
	 *
	 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-a-login-starts-at-integriq-with-a-signed-single-use-state-req-idp-001
	 */
	public function forProvider(string $provider): GovernmentIdpAdapterInterface {
		if (in_array($provider, self::PROVIDERS, true) === false) {
			throw new IdpAssertionException(message: 'Unknown identity provider, so no login starts.');
		}

		if ($this->boundAdapter->getProviderId() === $provider) {
			return $this->boundAdapter;
		}

		return new LogGovernmentIdpAdapter(logger: $this->logger, providerId: $provider);

	}//end forProvider()

	/**
	 * The adapter for one organisation's login through one provider.
	 *
	 * A live adapter only when the organisation's registration is ready (the
	 * same readiness the settings screen shows) and its kind has a builder;
	 * in every other case the Log adapter, which refuses.
	 *
	 * @param string $organisation The organisation the login is for.
	 * @param string $provider     The provider id.
	 *
	 * @return GovernmentIdpAdapterInterface The adapter.
	 *
	 * @throws IdpAssertionException When the provider is not one this broker knows.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
	 */
	public function forRegistration(string $organisation, string $provider): GovernmentIdpAdapterInterface {
		if (in_array($provider, self::PROVIDERS, true) === false) {
			throw new IdpAssertionException(message: 'Unknown identity provider, so no login starts.');
		}

		$refusing = new LogGovernmentIdpAdapter(logger: $this->logger, providerId: $provider);
		$registration = $this->registrations?->find(organisation: $organisation, provider: $provider);
		if ($registration === null) {
			return $refusing;
		}

		if ($this->registrations->readiness(registration: $registration)->isReady() === false) {
			return $refusing;
		}

		$build = ($this->kindAdapters[$registration->kind()] ?? $this->builtInAdapters?->builder(kind: $registration->kind()));
		if (is_callable($build) === false) {
			return $refusing;
		}

		return $build($registration);

	}//end forRegistration()

	/**
	 * The adapter a browser login starts and finishes through.
	 *
	 * A live adapter the container binds for this provider answers every
	 * organisation (one identity provider for the whole instance). Otherwise
	 * the organisation's own registration decides (forRegistration), and a
	 * login whose organisation is not known gets the Log adapter, which
	 * refuses.
	 *
	 * @param string $organisation The organisation the login is for; '' when not known.
	 * @param string $provider     The provider id.
	 *
	 * @return GovernmentIdpAdapterInterface The adapter.
	 *
	 * @throws IdpAssertionException When the provider is not one this broker knows.
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007
	 */
	public function forLogin(string $organisation, string $provider): GovernmentIdpAdapterInterface {
		if (in_array($provider, self::PROVIDERS, true) === false) {
			throw new IdpAssertionException(message: 'Unknown identity provider, so no login starts.');
		}

		if ($this->boundAdapter->getProviderId() === $provider && $this->boundAdapter->isConfigured() === true) {
			return $this->boundAdapter;
		}

		if ($organisation === '') {
			return new LogGovernmentIdpAdapter(logger: $this->logger, providerId: $provider);
		}

		return $this->forRegistration(organisation: $organisation, provider: $provider);

	}//end forLogin()

	/**
	 * The SP EntityID an assertion for a `saml-sp` registration must name: the
	 * one its adapter sends as the AuthnRequest's Issuer and its metadata
	 * publishes (its own `spEntityId`, else its metadata address, D3).
	 *
	 * @param IdpRegistration $registration The registration.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-every-sp-is-published-at-its-own-metadata-url-req-idpc-003
	 */
	public function spEntityId(IdpRegistration $registration): string {
		return ($this->builtInAdapters?->spEntityId(registration: $registration) ?? $registration->text(key: 'spEntityId'));

	}//end spEntityId()

}//end class

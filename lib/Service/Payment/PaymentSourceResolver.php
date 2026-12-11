<?php

/**
 * Integriq PaymentSourceResolver
 *
 * Finds the payment source a payment or a batch runs against (by slug, or
 * the single enabled one) and the provider binding its `configuration.provider`
 * names. Shared by PaymentIntentService and PaymentBatchService so both
 * resolve a source and refuse an unknown provider the same way.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Payment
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
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-payment-provider-abstraction-with-log-and-mollie-bindings-req-lpp-002
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-submits-a-payment-batch-through-a-typed-command-req-lpp-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Payment;

use OCA\Integriq\Exception\PaymentProviderException;
use OCA\Integriq\Exception\PaymentSourceMissingException;
use OCA\Integriq\Service\PaymentIntentService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;

/**
 * The payment source and its provider binding.
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-payment-provider-abstraction-with-log-and-mollie-bindings-req-lpp-002
 */
class PaymentSourceResolver {

	/**
	 * The built-in provider ids, named when a source names an unknown one.
	 *
	 * @var list<string>
	 */
	private const KNOWN_PROVIDERS = ['log', 'mollie'];

	/**
	 * Constructor.
	 *
	 * @param ORObjectService                         $objectService Reads the payment sources.
	 * @param PaymentProviderRegistry                 $providers     Every binding by id, an extension app's included.
	 * @param array<string, PaymentProviderInterface> $builtIns      `log` (for an absent or `log` provider) and,
	 *                                                              optionally, `mollie`, which answer to their id
	 *                                                              even when the registry was built without them.
	 * @param IL10N                                   $l             The localization service.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly PaymentProviderRegistry $providers,
		private readonly array $builtIns,
		private readonly IL10N $l,
	) {
	}//end __construct()

	/**
	 * Resolve a payment source by slug, or the single active one when no slug is given.
	 *
	 * @param string|null $sourceSlug The requested source slug, or null for the active source.
	 *
	 * @return ObjectEntity The resolved source.
	 *
	 * @throws PaymentProviderException When no matching/active payment source is configured.
	 *
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/specs/live-payment-providers/spec.md#requirement-a-log-provider-payment-is-settled-on-the-sandbox-checkout-req-lpp-010
	 */
	public function source(?string $sourceSlug): ObjectEntity {
		$filters = [
			'register' => PaymentIntentService::REGISTER,
			'schema' => PaymentIntentService::SCHEMA_SOURCE,
			'type' => PaymentIntentService::SOURCE_TYPE,
		];

		// A source seeded or imported with its slug in OpenRegister's metadata
		// only (`@self.slug`, as the demo data ships `ideal-ouderbijdrage`) has no
		// `slug` property, so the property filter misses it and every caller that
		// names it got "no active payment source". The metadata slug is the
		// fallback, as ConnectionStore::findSourceBySlug() does.
		$fallback = [];
		$selector = ', isEnabled=true';
		$filters['isEnabled'] = true;
		if ($sourceSlug !== null && $sourceSlug !== '') {
			unset($filters['isEnabled']);
			$fallback = array_merge($filters, ['@self' => ['slug' => $sourceSlug]]);
			$filters['slug'] = $sourceSlug;
			$selector        = ', slug "' . $sourceSlug . '"';
		}

		// System context: `source` is admin-only (99-source-lockdown.json), and this
		// runs for a non-admin `payments.create` holder and for the sessionless
		// provider webhook. The engine needs the source; the caller never sees it.
		$results = $this->findPaymentSources(filters: $filters);
		if (empty($results) === true && $fallback !== []) {
			$results = $this->findPaymentSources(filters: $fallback);
		}

		if (empty($results) === true) {
			throw new PaymentSourceMissingException(
				message: $this->l->t('No active payment source is configured') . ' (register "' . PaymentIntentService::REGISTER . '", '
					. 'schema "source", type "payment"' . $selector . '). '
					. 'Configure one before using the payment connector.'
			);
		}

		return $results[0];
	}//end source()

	/**
	 * The payment sources matching the filters, read as the system, at most one.
	 *
	 * @param array<string,mixed> $filters The OpenRegister filters.
	 *
	 * @return array<int,mixed> The matches.
	 *
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/specs/live-payment-providers/spec.md#requirement-a-log-provider-payment-is-settled-on-the-sandbox-checkout-req-lpp-010
	 */
	private function findPaymentSources(array $filters): array {
		$matches = $this->objectService->findAll(
			config: ['filters' => $filters, 'limit' => 1],
			_rbac: false,
			_multitenancy: false
		);

		return (array)($matches['results'] ?? $matches);
	}//end findPaymentSources()

	/**
	 * Select the provider binding named by `configuration.provider`, through the registry.
	 *
	 * An absent or empty value means `log`, so a dormant source keeps working. A
	 * value no binding answers to is refused with its name: a mistyped
	 * `Mollie` must stop the payment, not run the stub and record a payment
	 * nobody is charged for (REQ-PRV-004).
	 *
	 * @param array $configuration The payment source's `configuration` object.
	 *
	 * @return PaymentProviderInterface The resolved provider binding.
	 *
	 * @throws PaymentProviderException When the value names no binding.
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#requirement-payment-provider-abstraction-with-log-and-mollie-bindings-req-lpp-002
	 * @spec openspec/changes/archive/2026-11-24-messaging-payments-review/specs/live-payment-providers/spec.md#requirement-an-unknown-provider-value-is-refused-not-run-as-the-stub-req-prv-004
	 * @spec openspec/changes/archive/2026-11-24-platform-connector-extension-kit/specs/connector-extension-kit/spec.md#requirement-an-extension-app-contributes-adapters-through-a-collect-event-req-cxk-001
	 */
	public function provider(array $configuration): PaymentProviderInterface {
		$provider = ($configuration['provider'] ?? null);
		if (in_array($provider, [null, '', 'log'], true) === true) {
			return $this->builtIns['log'];
		}

		// The built-in Mollie binding answers to its id as it always did, also
		// when the registry was built without it.
		$binding = null;
		if (is_string($provider) === true) {
			$binding = ($this->providers->find(providerId: $provider) ?? ($this->builtIns[$provider] ?? null));
		}

		if ($binding !== null) {
			return $binding;
		}

		throw new PaymentProviderException(
			message: $this->l->t('Unknown payment provider') . ': "' . $this->providers->nameOf(value: $provider) . '". '
				. 'Known providers: ' . implode(', ', self::KNOWN_PROVIDERS) . '.'
		);
	}//end provider()
}//end class

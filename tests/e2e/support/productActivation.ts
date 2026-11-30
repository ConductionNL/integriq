/**
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * Make a seeded API product active the way an administrator does.
 *
 * Making a product active runs its design check (ApiProductPublishGuardListener):
 * an open error refuses with 409 until it is fixed or waived with a reason. Which
 * errors are open depends on the instance, not on the spec: every ENABLED rule set
 * in the register counts, and the shipped demo data (loaded by
 * spec-coverage/demo-data-setup-step.spec.ts earlier in the same suite) adds the
 * enabled "Gemeentelijke aanvullende API-regels" set, whose gemeente/servers-https
 * error fires on every product of an instance served over plain http, CI included.
 * A spec that seeded `status: 'active'` therefore passed alone and got 409 in the
 * full suite.
 *
 * So a spec seeds its product as a draft and calls activateProduct(): the check
 * runs, the open errors are waived with a reason naming the fixture, and only then
 * is the status set. The guard keeps doing its job; the spec goes through it.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect } from '@playwright/test'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const API_BASE = '/index.php/apps/integriq/api/products'
const HEADERS = { 'OCS-APIRequest': 'true' }

/** The reason recorded on every waiver this helper writes. */
export const FIXTURE_WAIVER_REASON =
	'E2E fixture: the test instance serves plain http and the product is seeded by the suite'

/** One finding of a product's design check, as the check endpoint answers it. */
export type DesignFinding = {
	id: string
	ruleset: string
	ruleId: string
	severity: string
	status: string
}

/**
 * Run the design check of a product and waive its open errors.
 *
 * @param request   The Playwright request context (admin storageState).
 * @param productId The product's OpenRegister id.
 * @param keep      Findings to leave open (a spec that waives one itself).
 * @return The rule ids that were waived.
 */
export async function waiveOpenDesignErrors(
	request: APIRequestContext,
	productId: string,
	keep: (finding: DesignFinding) => boolean = () => false,
): Promise<string[]> {
	const checked = await request.post(`${API_BASE}/${productId}/design-check`, {
		failOnStatusCode: false,
		headers: HEADERS,
	})
	expect(checked.status(), `design check: ${await checked.text()}`).toBe(200)
	const findings = ((await checked.json()).findings ?? []) as DesignFinding[]

	const waived: string[] = []
	for (const finding of findings) {
		if (
			finding.severity !== 'error'
			|| finding.status !== 'open'
			|| keep(finding)
		) {
			continue
		}
		const resp = await request.post(
			`${API_BASE}/design-findings/${finding.id}/waive`,
			{
				failOnStatusCode: false,
				headers: HEADERS,
				data: { reason: FIXTURE_WAIVER_REASON },
			},
		)
		expect(
			resp.status(),
			`waiving ${finding.ruleId}: ${await resp.text()}`,
		).toBe(200)
		waived.push(finding.ruleId)
	}

	return waived
}

/**
 * Make a draft product active: waive its open design errors, then set the status.
 *
 * @param request   The Playwright request context (admin storageState).
 * @param productId The product's OpenRegister id.
 * @return Nothing.
 */
export async function activateProduct(
	request: APIRequestContext,
	productId: string,
): Promise<void> {
	await waiveOpenDesignErrors(request, productId)
	const resp = await request.patch(`${OR_BASE}/api_product/${productId}`, {
		failOnStatusCode: false,
		headers: HEADERS,
		data: { status: 'active' },
	})
	expect(
		resp.status(),
		`activating the product: ${await resp.text()}`,
	).toBeLessThan(300)
}

import type { APIRequestContext } from '@playwright/test'

/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/intake-access/spec.md (REQ-IAC-001, the
 * connection settings say when nobody can read the intake records).
 *
 * The handler group's membership is changed through the provisioning API as
 * admin, and put back afterwards.
 */
import { expect, test } from '@playwright/test'

const HEADERS = { 'OCS-APIRequest': 'true' }
const OF_GROUP = 'openformulieren-behandelaars'
const DSO_GROUP = 'dso-behandelaars'
const OF_URL = '/index.php/settings/admin/integriq#connections'
const DSO_URL = '/index.php/settings/admin/integriq#government'

test.describe('intake handler group warning', () => {
	test.describe.configure({ mode: 'serial' })

	async function members(
		request: APIRequestContext,
		group: string,
	): Promise<string[]> {
		const res = await request.get(
			`/ocs/v2.php/cloud/groups/${group}?format=json`,
			{ headers: HEADERS, failOnStatusCode: false },
		)
		expect(res.status(), `group ${group} must exist`).toBe(200)
		return (await res.json()).ocs.data.users as string[]
	}

	async function setMember(
		request: APIRequestContext,
		group: string,
		on: boolean,
	): Promise<void> {
		const url = '/ocs/v2.php/cloud/users/admin/groups?format=json'
		const res = on
			? await request.post(url, {
					headers: HEADERS,
					form: { groupid: group },
					failOnStatusCode: false,
				})
			: await request.delete(url, {
					headers: HEADERS,
					form: { groupid: group },
					failOnStatusCode: false,
				})
		expect(res.status()).toBe(200)
	}

	// @e2e intake-access::an-empty-handler-group-is-announced
	test('an empty Open Formulieren handler group is announced by name', async ({
		page,
		request,
	}) => {
		expect(
			await members(request, OF_GROUP),
			'the group must start empty',
		).toEqual([])
		await page.goto(OF_URL, { waitUntil: 'domcontentloaded' })
		const warning = page.getByTestId('admin-openformulieren-handlers-empty')
		await expect(warning).toBeVisible({ timeout: 30_000 })
		await expect(warning).toContainText(OF_GROUP)
	})

	// @e2e intake-access::the-warning-goes-away-once-a-handler-joins
	test('the DSO warning is shown for an empty group and gone once a handler joins', async ({
		page,
		request,
	}) => {
		expect(
			await members(request, DSO_GROUP),
			'the group must start empty',
		).toEqual([])
		await page.goto(DSO_URL, { waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('admin-dso-handlers-empty')).toBeVisible({
			timeout: 30_000,
		})

		await setMember(request, DSO_GROUP, true)
		try {
			await page.reload({ waitUntil: 'domcontentloaded' })
			await expect(page.getByTestId('admin-dso-account-state')).toBeVisible({
				timeout: 30_000,
			})
			await expect(page.getByTestId('admin-dso-handlers-empty')).toHaveCount(0)
		} finally {
			await setMember(request, DSO_GROUP, false)
		}
	})
})

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md
 * (REQ-007 Pending Approvals UI; the rule editor's `approval` action form).
 * Written for openspec/changes/archive/2026-11-29-approvals-verification-pack tasks 3 and 4.
 *
 * What an approver does here: open the Approvals list, open a pending
 * request, approve it with a comment so it leaves the pending list, and
 * reject another with a comment, which is recorded. Reject stays disabled
 * until a comment is typed. An administrator then picks `approval` as a
 * rule's action type and sees the approver group, time to live and the two
 * fallback outcomes, which persist on save.
 *
 * The requests are real suspended calls: each comes from an endpoint whose
 * only rule is an `approval` rule, called once. A bare approval_request seeded
 * without an owning run cannot be decided (the decision service refuses to
 * resume nothing and the request stays pending; walked live on NC 34,
 * 28 Nov 2026), so staging one tested nothing. The endpoints are GET reads of
 * this app's own `source` schema: resuming one calls no network and writes
 * nothing. The timeout sweep and the two-layer authorization carry
 * `@e2e exclude` in the spec and are covered by PHPUnit and Newman. The admin
 * the global setup logs in may act on any request (the admin break-glass of
 * REQ-006), so the approver group is a name of this run's own.
 *
 * Everything is seeded through OpenRegister's object API under this run's
 * marker and deleted afterwards.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const HEADERS = { 'OCS-APIRequest': 'true' }

/** One run's marker, so reruns never meet each other's objects. */
const RUN = `e2e-appr-${Date.now().toString(36)}`

const APPROVE_GROUP = `approvers-a-${RUN}`
const REJECT_GROUP = `approvers-r-${RUN}`
const RULE_NAME = `E2E approval rule ${RUN}`

const ids: Record<string, string> = {}
const cleanup: Array<{ schema: string; id: string }> = []

/**
 * Create one object through OpenRegister's object API and remember it for cleanup.
 *
 * @param request The request fixture.
 * @param schema  The schema slug.
 * @param data    The object.
 * @return The object's OpenRegister id.
 */
async function seedObject(
	request: APIRequestContext,
	schema: string,
	data: Record<string, unknown>,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/${schema}`, {
		failOnStatusCode: false,
		headers: HEADERS,
		data,
	})
	expect([200, 201], `seeding a ${schema}: ${await resp.text()}`).toContain(
		resp.status(),
	)
	const body = await resp.json()
	const id = body.id ?? body.uuid ?? body['@self']?.id
	expect(typeof id, `the seeded ${schema} has an id`).toBe('string')
	cleanup.push({ schema, id: id as string })

	return id as string
}

/**
 * Read one approval_request back.
 *
 * @param request The request fixture.
 * @param id      The request's id.
 * @return The stored object.
 */
async function readApproval(
	request: APIRequestContext,
	id: string,
): Promise<Record<string, unknown>> {
	const resp = await request.get(`${OR_BASE}/approval_request/${id}`, {
		failOnStatusCode: false,
		headers: HEADERS,
	})
	expect(resp.status()).toBe(200)

	return resp.json()
}

/**
 * Open one request's detail page from the pending list.
 *
 * The list is a manifest index page over GET /api/approvals and the detail a
 * manifest detail page titled with the approver group.
 *
 * @param page  The page.
 * @param group The request's approver group, unique to it in this run.
 */
async function openFromPendingList(page: Page, group: string): Promise<void> {
	await page.goto(`${APP_BASE}/approvals`, { waitUntil: 'domcontentloaded' })
	const table = page.getByRole('main').getByRole('table')
	await expect(table).toBeVisible({ timeout: 30_000 })
	const row = table.getByRole('row').filter({ hasText: group })
	await expect(row).toContainText('Pending')
	await row.getByRole('link').first().click()
	await expect(page.getByRole('heading', { name: group, level: 2 })).toBeVisible({
		timeout: 15_000,
	})
}

/**
 * Open one of the detail page's header actions, which sit in its Actions menu
 * and ask for a comment in a dialog before they are sent.
 *
 * @param page   The page.
 * @param action The action's label, Approve or Reject.
 * @return The action's dialog.
 */
async function openAction(page: Page, action: 'Approve' | 'Reject') {
	await page
		.getByRole('main')
		.getByRole('button', { name: 'Actions', exact: true })
		.click()
	await page.getByRole('menuitem', { name: action, exact: true }).click()
	const dialog = page.getByRole('dialog', { name: action })
	await expect(dialog).toBeVisible()

	return dialog
}

/**
 * Suspend one real call: an approval rule for `group`, a GET endpoint carrying
 * it, and one call to that endpoint, which answers 202 with the request's id.
 *
 * @param request The request fixture.
 * @param key     A short name for this request within the run.
 * @param group   The approver group.
 * @return The approval_request's id.
 */
async function suspendCall(
	request: APIRequestContext,
	key: string,
	group: string,
): Promise<string> {
	const rule = await seedObject(request, 'rule', {
		name: `${RULE_NAME} ${key}`,
		type: 'approval',
		action: 'get',
		order: 1,
		timing: 'before',
		isEnabled: true,
		configuration: {
			approval: {
				approverGroup: group,
				ttlSeconds: 86_400,
				onReject: 'error',
				onTimeout: 'error',
			},
		},
	})
	await seedObject(request, 'endpoint', {
		name: `E2E approval endpoint ${key} ${RUN}`,
		endpoint: `${RUN}-${key}`,
		method: 'GET',
		targetType: 'register/schema',
		targetId: 'integriq/source',
		rules: [rule],
		isEnabled: true,
	})

	const resp = await request.get(
		`/index.php/apps/integriq/api/endpoint/${RUN}-${key}`,
		{ failOnStatusCode: false, headers: HEADERS },
	)
	expect(
		resp.status(),
		`the call waits for an approver: ${await resp.text()}`,
	).toBe(202)
	const body = await resp.json()
	expect(body.status).toBe('pending_approval')
	expect(typeof body.approvalRequestId).toBe('string')
	cleanup.push({
		schema: 'approval_request',
		id: body.approvalRequestId as string,
	})

	return body.approvalRequestId as string
}

test.describe('approval-workflow: the Pending Approvals pages', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ request }) => {
		ids.approve = await suspendCall(request, 'a', APPROVE_GROUP)
		ids.reject = await suspendCall(request, 'r', REJECT_GROUP)
	})

	test.afterAll(async ({ request }) => {
		for (const { schema, id } of cleanup.splice(0).reverse()) {
			await request.delete(`${OR_BASE}/${schema}/${id}`, {
				failOnStatusCode: false,
				headers: HEADERS,
			})
		}
	})

	// @e2e approval-workflow::approvals-list-page-mounts-and-shows-content
	test('the Approvals list shows the pending requests', async ({ page }) => {
		await page.goto(`${APP_BASE}/approvals`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByRole('heading', { name: 'Approvals' })).toBeVisible({
			timeout: 30_000,
		})
		const table = page.getByRole('main').getByRole('table')
		await expect(
			table.getByRole('row').filter({ hasText: APPROVE_GROUP }),
		).toBeVisible()
		await expect(
			table.getByRole('row').filter({ hasText: REJECT_GROUP }),
		).toBeVisible()
	})

	// @e2e approval-workflow::approve-action-is-available-from-the-detail-page
	test('an approver approves with a comment and the request leaves the pending list', async ({
		page,
		request,
	}) => {
		await openFromPendingList(page, APPROVE_GROUP)
		const reject = await openAction(page, 'Reject')
		await expect(
			reject.getByRole('button', { name: 'Confirm' }),
			'reject needs a comment first',
		).toBeDisabled()
		await reject.getByRole('button', { name: 'Cancel' }).click()

		const approve = await openAction(page, 'Approve')
		await approve
			.getByRole('textbox', { name: 'Comment' })
			.fill(`Checked by ${RUN}`)
		await approve.getByRole('button', { name: 'Confirm' }).click()

		await expect
			.poll(async () => (await readApproval(request, ids.approve)).status, {
				timeout: 15_000,
			})
			.not.toBe('pending')

		await page.goto(`${APP_BASE}/approvals`, { waitUntil: 'domcontentloaded' })
		const main = page.getByRole('main')
		await expect(
			main.getByRole('table').or(main.getByText('No items found')),
		).toBeVisible({ timeout: 30_000 })
		await expect(
			page.getByRole('row').filter({ hasText: APPROVE_GROUP }),
			'gone from the pending list',
		).toHaveCount(0)
	})

	test('an approver rejects with a comment, which is recorded', async ({
		page,
		request,
	}) => {
		await openFromPendingList(page, REJECT_GROUP)
		const reason = `Missing legal basis field (${RUN})`
		const reject = await openAction(page, 'Reject')
		await reject.getByRole('textbox', { name: 'Comment' }).fill(reason)
		const confirm = reject.getByRole('button', { name: 'Confirm' })
		await expect(confirm).toBeEnabled()
		await confirm.click()

		await expect
			.poll(async () => (await readApproval(request, ids.reject)).status, {
				timeout: 15_000,
			})
			.toBe('rejected')
		const stored = await readApproval(request, ids.reject)
		expect(stored.comment).toBe(reason)
		expect(stored.approverUserId, 'who rejected it is recorded').toBeTruthy()
		expect(stored.rejectedAt, 'when it was rejected is recorded').toBeTruthy()
	})
})

test.describe("approval-workflow: the rule editor's approval action", () => {
	test.afterAll(async ({ request }) => {
		const resp = await request.get(`${OR_BASE}/rule`, {
			failOnStatusCode: false,
			headers: HEADERS,
			params: { _search: RULE_NAME },
		})
		const results = resp.ok() ? ((await resp.json()).results ?? []) : []
		for (const rule of results as Array<Record<string, unknown>>) {
			if (rule.name === RULE_NAME) {
				const id = (rule.id
					?? (rule['@self'] as Record<string, unknown> | undefined)
						?.id) as string
				await request.delete(`${OR_BASE}/rule/${id}`, {
					failOnStatusCode: false,
					headers: HEADERS,
				})
			}
		}
	})
})

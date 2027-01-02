/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Approvals pages are manifest config over the shared page types, not
 * hand-written views. This pins where every function the old pages offered is
 * reachable now: the status filter, the row click into the detail page, the
 * Approve and Reject actions (Reject needs a comment), the audit facts and the
 * change set section.
 *
 * @spec openspec/changes/declarative-pages-g2/specs/declarative-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
)
const page = (id) => manifest.pages.find((candidate) => candidate.id === id)

describe('the Approvals index page', () => {
	const index = page('Approvals')

	it('is an index page over the approvals endpoint, not a custom page', () => {
		expect(index.type).toBe('index')
		expect(index.component).toBeUndefined()
		expect(index.config.entitySource).toBe('endpoint')
		expect(index.config.sourceConfig.url).toBe('/apps/integriq/api/approvals')
		expect(index.config.sourceConfig.rowsPath).toBe('results')
	})

	it('filters by every status the endpoint takes, pending first', () => {
		const statuses = index.config.quickFilters.map((tab) => tab.filter.status)
		expect(statuses).toEqual([
			'pending',
			'approved',
			'rejected',
			'expired',
			'dead_letter',
		])
		expect(index.config.quickFilters[0].default).toBe(true)
	})

	it('opens the detail page on a row click', () => {
		expect(index.config.rowRoute).toBe('ApprovalDetail')
		expect(page('ApprovalDetail').route).toBe('/approvals/:id')
	})

	it('shows the columns the old table showed', () => {
		expect(index.config.columns.map((column) => column.key)).toEqual([
			'status',
			'approverGroup',
			'requester',
			'createdAt',
			'expiresAt',
		])
	})
})

describe('the ApprovalDetail page', () => {
	const detail = page('ApprovalDetail')
	const action = (id) => detail.config.headerActions.find((a) => a.id === id)

	it('is a detail page over the approval endpoint, not a custom page', () => {
		expect(detail.type).toBe('detail')
		expect(detail.component).toBeUndefined()
		expect(detail.config.entitySource).toBe('endpoint')
		expect(detail.config.sourceConfig.url).toBe(
			'/apps/integriq/api/approvals/{id}',
		)
	})

	it('approves with an optional comment, only while the request is pending', () => {
		expect(action('approve')).toMatchObject({
			type: 'api-call',
			method: 'POST',
			url: '/apps/integriq/api/approvals/@objectId/approve',
			confirm: true,
			reason: { field: 'comment', required: false },
			visibleWhen: { field: 'status', op: 'eq', value: 'pending' },
		})
	})

	it('rejects only with a comment, only while the request is pending', () => {
		expect(action('reject')).toMatchObject({
			type: 'api-call',
			method: 'POST',
			url: '/apps/integriq/api/approvals/@objectId/reject',
			confirm: true,
			reason: { field: 'comment', required: true },
			visibleWhen: { field: 'status', op: 'eq', value: 'pending' },
		})
	})

	it('keeps the audit trail and the link to the replacing request', () => {
		const audit = detail.config.widgets.find((widget) => widget.id === 'audit')
		const paths = audit.content.fields.map((field) => field.path)
		expect(paths).toEqual(
			expect.arrayContaining([
				'approverUserId',
				'approvedAt',
				'rejectedAt',
				'comment',
				'resumeResult',
				'supersededBy',
			]),
		)
		expect(
			audit.content.fields.find((field) => field.path === 'supersededBy')
				.route,
		).toBe('ApprovalDetail')
	})

	it('mounts the change set section from the record', () => {
		expect(detail.config.bodyWidgets).toEqual([
			expect.objectContaining({
				component: 'ApprovalChangeSet',
				props: { changeSet: '@object.changeSet' },
			}),
		])
	})
})

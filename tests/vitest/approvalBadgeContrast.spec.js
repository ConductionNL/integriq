/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The approval status badges pair each light Nextcloud status background with
 * its own text colour. Walked live on Nextcloud 34, the pending badge on the
 * Approvals page was white on --color-warning (#FFEEC5), about 1.2:1 and
 * unreadable; approved and rejected had the same defect on --color-success and
 * --color-error. Both the index and the detail page carry the badge.
 *
 * @spec openspec/specs/approval-workflow/spec.md
 * @spec openspec/changes/archive/2026-11-29-approvals-verification-pack/tasks.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const views = {
	index: {
		file: 'src/views/Approvals/ApprovalsIndex.vue',
		prefix: 'approvals__badge',
	},
	detail: {
		file: 'src/views/Approvals/ApprovalDetail.vue',
		prefix: 'approvalDetail__badge',
	},
}

/**
 * The declarations of one CSS rule, by its exact selector line.
 *
 * @param {string} source The SFC source.
 * @param {string} selector The selector the rule starts with.
 * @return {string} The text between the braces.
 */
function rule(source, selector) {
	const start = source.indexOf(`${selector} {`)
	expect(start, `${selector} must exist`).toBeGreaterThan(-1)
	return source.slice(start, source.indexOf('}', start))
}

describe.each(Object.entries(views))(
	'approval badge contrast on the %s page',
	(_name, { file, prefix }) => {
		const source = readFileSync(resolve(__dirname, '../..', file), 'utf8')

		it.each([
			['pending', 'warning'],
			['approved', 'success'],
			['dead_letter', 'error'],
		])('%s uses the text colour paired with --color-%s', (status, colour) => {
			const body = rule(source, `.${prefix}--${status}`)
			expect(body).toContain(`background: var(--color-${colour},`)
			expect(body).toContain(`color: var(--color-${colour}-text,`)
			expect(body).not.toContain('--color-primary-text')
		})
	},
)

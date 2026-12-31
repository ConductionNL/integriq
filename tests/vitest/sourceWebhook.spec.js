// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The "Register webhook" row action on the sources list: one POST to the
 * source's webhook endpoint, and a notice that says what happened.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { registerSourceWebhookHandler } from '@/handlers/actionHandlers.js'

const { post, showError, showSuccess } = vi.hoisted(() => ({
	post: vi.fn(),
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { post } }))
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess }))

const root = join(__dirname, '..', '..')

beforeEach(() => {
	post.mockReset()
	showError.mockReset()
	showSuccess.mockReset()
})

describe('register webhook', () => {
	it('is a row action on the sources list wired to a registry handler', () => {
		const manifest = JSON.parse(
			readFileSync(join(root, 'src/manifest.json'), 'utf8'),
		)
		const page = manifest.pages.find((candidate) => candidate.id === 'Sources')
		const action = page.config.actions.find(
			(candidate) => candidate.id === 'register-webhook',
		)
		expect(action.handler).toBe('registerSourceWebhookHandler')
		const registrySource = readFileSync(join(root, 'src/registry.js'), 'utf8')
		expect(
			registrySource.slice(registrySource.indexOf('export default')),
		).toMatch(/^\s*registerSourceWebhookHandler,$/m)
	})

	it('posts to the webhook endpoint of the row and reports the outcome', async () => {
		post.mockResolvedValue({ data: { outcome: 'registered' } })

		const result = await registerSourceWebhookHandler({ item: { id: 'src 1' } })

		expect(post).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/sources/src%201/webhook',
		)
		expect(result.outcome).toBe('registered')
		expect(showSuccess).toHaveBeenCalledWith(
			'The webhook is registered at the provider.',
		)
	})

	it('says why when the server refuses', async () => {
		post.mockRejectedValue({
			response: {
				data: {
					outcome: 'register-failed',
					error: 'The source answered HTTP 403.',
				},
			},
		})

		expect(
			await registerSourceWebhookHandler({ item: { id: 'src-1' } }),
		).toBeNull()
		expect(showError).toHaveBeenCalledWith(
			'The webhook was not registered: The source answered HTTP 403.',
		)
	})

	it('names a source without webhook configuration', async () => {
		post.mockRejectedValue({ response: { data: { outcome: 'not-configured' } } })

		await registerSourceWebhookHandler({ item: { id: 'src-1' } })
		expect(showError).toHaveBeenCalledWith('This source declares no webhook.')
	})

	it('posts nothing for a row without an id', async () => {
		expect(await registerSourceWebhookHandler({ item: {} })).toBeNull()
		expect(post).not.toHaveBeenCalled()
	})
})

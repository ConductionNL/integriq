/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for AddEndpointRuleModal (src/modals/v2/AddEndpointRuleModal.vue):
 * which rules it offers, how it merges the picked rules into the endpoint, and
 * what it shows when a request fails. The component logic runs over a plain
 * context; only HTTP and the toast helpers are mocked.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
const patch = vi.fn()
const post = vi.fn()
const showError = vi.fn()
const showSuccess = vi.fn()
vi.mock('@nextcloud/axios', () => ({ default: { get, patch, post } }))
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess }))
vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnDialog: defineComponent({
			name: 'CnDialog',
			props: ['name', 'size', 'noClose'],
			emits: ['closing'],
			render() {
				return h('div', { class: 'CnDialog' }, [
					this.$slots.default?.(),
					this.$slots.actions?.(),
				])
			},
		}),
	}
})
vi.mock('@nextcloud/vue', () => ({
	NcButton: {},
	NcLoadingIcon: {},
	NcNoteCard: {},
	NcSelect: {},
}))
vi.mock('vue-material-design-icons/Cancel.vue', () => ({ default: {} }))
vi.mock('vue-material-design-icons/ContentSaveOutline.vue', () => ({ default: {} }))
vi.mock('vue-material-design-icons/Plus.vue', () => ({ default: {} }))
vi.mock('@/modals/v2/RuleEditorModal.vue', () => ({
	default: { name: 'RuleEditorModal' },
}))

const modal = (await import('@/modals/v2/AddEndpointRuleModal.vue')).default

/**
 * A component context over the given props, with emits recorded.
 *
 * @param {object} props The modal props.
 * @return {object} The context.
 */
function vm(props) {
	const ctx = { open: false, endpoint: null, emitted: [], ...props }
	ctx.$emit = (...args) => ctx.emitted.push(args)
	Object.assign(ctx, modal.data.call(ctx))
	for (const [name, getter] of Object.entries(modal.computed)) {
		Object.defineProperty(ctx, name, { get: () => getter.call(ctx) })
	}
	for (const [name, method] of Object.entries(modal.methods)) {
		ctx[name] = method.bind(ctx)
	}
	return ctx
}

beforeEach(() => {
	globalThis.t = (app, text) => text
	get.mockReset()
	patch.mockReset()
	post.mockReset()
	showError.mockReset()
	showSuccess.mockReset()
	vi.spyOn(console, 'warn').mockImplementation(() => {})
})

afterEach(() => {
	delete globalThis.t
	vi.restoreAllMocks()
})

describe('endpoint identity', () => {
	it('names and identifies the endpoint by name or title, id or uuid', () => {
		expect(vm({ endpoint: { id: 3, name: 'Zaken', title: 'x' } })).toMatchObject(
			{ endpointName: 'Zaken', endpointId: 3 },
		)
		expect(vm({ endpoint: { uuid: 'e-1', title: 'Besluiten' } })).toMatchObject({
			endpointName: 'Besluiten',
			endpointId: 'e-1',
		})
		expect(vm({ endpoint: null })).toMatchObject({
			endpointName: '',
			endpointId: undefined,
		})
	})

	it("reads the endpoint's current rules as string ids, from objects or bare ids", () => {
		const form = vm({
			endpoint: {
				id: 1,
				rules: [{ id: 7 }, { uuid: 'r-8' }, 9, null, {}, 'r-10'],
			},
		})
		expect(form.existingRuleIds).toEqual(['7', 'r-8', '9', 'r-10'])
		expect(vm({ endpoint: { id: 1, rules: 'x' } }).existingRuleIds).toEqual([])
	})
})

describe('opening', () => {
	it('resets the form and loads the rules each time it opens', () => {
		const form = vm({})
		form.resetState = vi.fn()
		form.fetchRules = vi.fn()

		modal.watch.open.call(form, false)
		expect(form.fetchRules).not.toHaveBeenCalled()

		modal.watch.open.call(form, true)
		expect(form.resetState).toHaveBeenCalledOnce()
		expect(form.fetchRules).toHaveBeenCalledOnce()
	})

	it('clears a previous selection, success and error', () => {
		const form = vm({})
		Object.assign(form, {
			selectedRules: [{ id: '1' }],
			saving: true,
			success: true,
			error: 'old',
		})
		form.resetState()
		expect(form).toMatchObject({
			selectedRules: [],
			saving: false,
			success: false,
			error: '',
		})
	})

	it('closes on request', () => {
		const form = vm({})
		form.onClose()
		expect(form.emitted).toEqual([['close']])
	})
})

describe('fetchRules', () => {
	it('offers every rule the endpoint does not have yet, labelled by name or title', async () => {
		get.mockResolvedValueOnce({
			data: {
				results: [
					{ id: 7, name: 'Already there' },
					{ uuid: 'r-2', title: 'Second' },
					{ id: 3 },
				],
			},
		})
		const form = vm({ endpoint: { id: 1, rules: [7] } })

		await form.fetchRules()

		expect(get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/rule',
			{ params: { _limit: 500 } },
		)
		expect(form.availableRules).toEqual([
			{ id: 'r-2', label: 'Second' },
			{ id: '3', label: 3 },
		])
		expect(form.loadingRules).toBe(false)
	})

	it('accepts a bare list and reads anything else as no rules', async () => {
		get.mockResolvedValueOnce({ data: [{ id: 1, name: 'One' }] })
		get.mockResolvedValueOnce({ data: { results: 'x' } })
		const form = vm({ endpoint: { id: 9 } })

		await form.fetchRules()
		expect(form.availableRules).toEqual([{ id: '1', label: 'One' }])
		await form.fetchRules()
		expect(form.availableRules).toEqual([])
	})

	it('says it could not load the rules when the request fails', async () => {
		get.mockRejectedValueOnce(new Error('500'))
		const form = vm({ endpoint: { id: 9 } })

		await form.fetchRules()

		expect(form.error).toBe('Failed to load available rules.')
		expect(form.loadingRules).toBe(false)
	})
})

describe('onSave', () => {
	it('patches the endpoint with its rules plus the picked ones, without duplicates', async () => {
		patch.mockResolvedValueOnce({})
		const form = vm({ endpoint: { id: 'e-1', rules: [{ id: 7 }, 8] } })
		form.selectedRules = [{ id: 8 }, { id: 'r-9' }]

		await form.onSave()

		expect(patch).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/endpoint/e-1',
			{ rules: ['7', '8', 'r-9'] },
		)
		expect(form).toMatchObject({ success: true, saving: false, error: '' })
		expect(showSuccess).toHaveBeenCalledWith('1 rule added to the endpoint.')
	})

	it('does nothing without a picked rule or an endpoint id', async () => {
		const empty = vm({ endpoint: { id: 1 } })
		await empty.onSave()
		const anonymous = vm({ endpoint: {} })
		anonymous.selectedRules = [{ id: 1 }]
		await anonymous.onSave()

		expect(patch).not.toHaveBeenCalled()
		expect(empty.canSave).toBe(false)
		expect(anonymous.canSave).toBe(true)
	})

	it('shows the server message, the error message, or just the failure', async () => {
		const failWith = async (err) => {
			patch.mockRejectedValueOnce(err)
			const form = vm({ endpoint: { id: 1 } })
			form.selectedRules = [{ id: 2 }]
			await form.onSave()
			expect(form.saving).toBe(false)
			expect(form.success).toBe(false)
			return form.error
		}

		expect(
			await failWith({ response: { data: { message: 'Not allowed' } } }),
		).toBe('Failed to add rule to endpoint: Not allowed')
		expect(await failWith(new Error('Network down'))).toBe(
			'Failed to add rule to endpoint: Network down',
		)
		expect(await failWith({})).toBe('Failed to add rule to endpoint')
		expect(showError).toHaveBeenLastCalledWith('Failed to add rule to endpoint')
	})
})

describe('creating a rule from the dialog (REQ-RULEUI-006)', () => {
	it('mounts the rule editor in create mode, closed until New rule is pressed', () => {
		expect(modal.components.RuleEditorModal).toBeDefined()
		const form = vm({ open: true, endpoint: { id: 1 } })
		expect(form.creatingRule).toBe(false)
		form.creatingRule = true
		form.closeNewRule()
		expect(form.creatingRule).toBe(false)
	})

	it('posts the new rule to OpenRegister and offers it pre-selected', async () => {
		post.mockResolvedValue({
			data: { id: 'r-new', name: 'Weiger zonder token' },
		})
		const form = vm({ open: true, endpoint: { id: 1 } })
		form.availableRules = [{ id: 'r-1', label: 'Oud' }]
		const payload = {
			name: 'Weiger zonder token',
			type: 'error',
			action: 'POST',
			timing: 'before',
			order: 0,
		}

		const created = await form.createRule(payload)

		expect(post).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/rule',
			payload,
		)
		expect(created.id).toBe('r-new')
		expect(form.availableRules).toEqual([
			{ id: 'r-1', label: 'Oud' },
			{ id: 'r-new', label: 'Weiger zonder token' },
		])
		expect(form.selectedRules).toEqual([
			{ id: 'r-new', label: 'Weiger zonder token' },
		])
		expect(form.canSave).toBe(true)
	})

	it("throws the server's refusal so the editor shows it, and selects nothing", async () => {
		post.mockRejectedValue({
			response: { data: { message: 'A flow rule needs a flow' } },
		})
		const form = vm({ open: true, endpoint: { id: 1 } })

		await expect(form.createRule({ name: 'x' })).rejects.toThrow(
			'A flow rule needs a flow',
		)
		expect(form.selectedRules).toEqual([])
	})

	it('reads the stored id from uuid or @self and replaces a rule already offered', async () => {
		const form = vm({ open: true, endpoint: { id: 1 } })
		form.availableRules = [{ id: 'u-1', label: 'Old' }]
		form.selectedRules = [{ id: 'u-1', label: 'Old' }]

		post.mockResolvedValueOnce({ data: { uuid: 'u-1', name: 'Fresh' } })
		await form.createRule({ name: 'ignored' })
		expect(form.availableRules).toEqual([{ id: 'u-1', label: 'Fresh' }])
		expect(form.selectedRules).toEqual([{ id: 'u-1', label: 'Fresh' }])

		post.mockResolvedValueOnce({ data: { '@self': { id: 's-1' } } })
		await form.createRule({ name: 'From payload' })
		expect(form.availableRules.at(-1)).toEqual({
			id: 's-1',
			label: 'From payload',
		})

		post.mockResolvedValueOnce({ data: { id: 'bare' } })
		await form.createRule({})
		expect(form.availableRules.at(-1)).toEqual({ id: 'bare', label: 'bare' })
	})

	it('offers nothing when the response carries no id', async () => {
		post.mockResolvedValue({ data: { name: 'No id' } })
		const form = vm({ open: true, endpoint: { id: 1 } })

		await form.createRule({ name: 'No id' })

		expect(form.availableRules).toEqual([])
		expect(form.selectedRules).toEqual([])
	})

	it('falls back to the error message, then to a plain failure text', async () => {
		const form = vm({ open: true, endpoint: { id: 1 } })

		post.mockRejectedValueOnce(new Error('Network down'))
		await expect(form.createRule({})).rejects.toThrow('Network down')

		post.mockRejectedValueOnce({})
		await expect(form.createRule({})).rejects.toThrow(
			'Failed to create the rule',
		)
	})

	it('resetting on reopen closes a pending rule editor', () => {
		const form = vm({ open: true, endpoint: { id: 1 } })
		form.creatingRule = true
		form.resetState()
		expect(form.creatingRule).toBe(false)
	})
})

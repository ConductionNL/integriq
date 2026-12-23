// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Three small admin settings built on the adminSetting mixin: the Outlook
 * add-in mailbox, the developer portal group and the extra personal data
 * fields. Each shows what the server holds and saves what the form says.
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DeveloperPortalSettings from '@/views/admin/DeveloperPortalSettings.vue'
import OutlookAddinSettings from '@/views/admin/OutlookAddinSettings.vue'
import PersonalDataFieldsSettings from '@/views/admin/PersonalDataFieldsSettings.vue'

const { get, put, showSuccess } = vi.hoisted(() => ({
	get: vi.fn(),
	put: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => '/index.php' + url }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess }))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue', 'keyup'],
			render() {
				return h(
					'div',
					{ class: name, onClick: () => this.$emit('click') },
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcTextField: stub('NcTextField', ['modelValue', 'label']),
	}
})

enableAutoUnmount(afterEach)

/**
 * Answer the GET of each URL with its data.
 *
 * @param {object} answers Data per URL path (without /index.php).
 * @return {void}
 */
function answerGets(answers) {
	get.mockImplementation((url) => {
		const path = url.replace('/index.php', '')
		if (path in answers) {
			return Promise.resolve({ data: answers[path] })
		}
		return Promise.reject(new Error('unexpected ' + path))
	})
}

/**
 * Click the stubbed Save button.
 *
 * @param {object} wrapper The mounted page.
 * @return {Promise<void>}
 */
async function clickSave(wrapper) {
	await wrapper.findComponent({ name: 'NcButton' }).trigger('click')
	await flushPromises()
}

beforeEach(() => {
	get.mockReset()
	put.mockReset()
	showSuccess.mockReset()
})

describe('OutlookAddinSettings', () => {
	const SETTING = '/apps/integriq/api/admin/outlook-intake-source'
	const MAILBOXES = '/apps/integriq/api/mail-intake/import/options'

	it('lists the mailboxes and selects the stored one', async () => {
		answerGets({
			[SETTING]: { sourceId: 'mb-2' },
			[MAILBOXES]: {
				mailboxes: [
					{ id: 'mb-1', name: 'Post' },
					{ id: 'mb-2', name: '' },
				],
			},
		})
		const wrapper = mount(OutlookAddinSettings)
		await flushPromises()

		const options = wrapper.findAll(
			'[data-testid="admin-outlook-intake-source"] option',
		)
		expect(options.map((o) => o.text())).toEqual([
			'No mailbox (the add-in does not send)',
			'Post',
			'mb-2',
		])
		expect(wrapper.find('select').element.value).toBe('mb-2')
		expect(
			wrapper
				.find('[data-testid="admin-outlook-manifest-download"]')
				.attributes('href'),
		).toBe('/index.php/apps/integriq/outlook/manifest.xml')
	})

	it('keeps a stored mailbox that is no longer listed', async () => {
		answerGets({
			[SETTING]: { sourceId: 'gone' },
			[MAILBOXES]: { mailboxes: [{ id: 'mb-1', name: 'Post' }] },
		})
		const wrapper = mount(OutlookAddinSettings)
		await flushPromises()

		expect(wrapper.vm.mailboxOptions).toEqual([
			{ id: 'mb-1', name: 'Post' },
			{ id: 'gone', name: 'gone' },
		])
	})

	it('shows no mailboxes when they cannot be read, and saves the choice', async () => {
		answerGets({ [SETTING]: {} })
		put.mockResolvedValue({ data: { sourceId: '' } })
		const wrapper = mount(OutlookAddinSettings)
		await flushPromises()

		expect(wrapper.vm.mailboxes).toEqual([])
		expect(wrapper.vm.sourceId).toBe('')
		expect(wrapper.vm.mailboxOptions).toEqual([])

		await clickSave(wrapper)
		expect(put).toHaveBeenCalledWith('/index.php' + SETTING, { sourceId: '' })
		expect(showSuccess).toHaveBeenCalledWith('Saved.')
	})

	it('treats an answer without a mailbox list as none', async () => {
		answerGets({ [SETTING]: { sourceId: '' }, [MAILBOXES]: { mailboxes: 'x' } })
		const wrapper = mount(OutlookAddinSettings)
		await flushPromises()

		expect(wrapper.vm.mailboxes).toEqual([])
	})
})

describe('DeveloperPortalSettings', () => {
	const SETTING = '/apps/integriq/api/admin/developer-portal'

	it('shows the group and how many accounts are in it', async () => {
		answerGets({ [SETTING]: { group: 'devs', members: 3 } })
		const wrapper = mount(DeveloperPortalSettings)
		await flushPromises()

		expect(wrapper.vm.group).toBe('devs')
		expect(
			wrapper.find('[data-testid="admin-developer-portal-members"]').text(),
		).toBe('3 accounts are in this group.')
	})

	it('says one account in the singular', async () => {
		answerGets({ [SETTING]: { group: 'devs', members: 1 } })
		const wrapper = mount(DeveloperPortalSettings)
		await flushPromises()

		expect(
			wrapper.find('[data-testid="admin-developer-portal-members"]').text(),
		).toBe('1 account is in this group.')
	})

	it('warns when the group does not exist yet', async () => {
		answerGets({ [SETTING]: { group: 'integriq-developers', members: null } })
		const wrapper = mount(DeveloperPortalSettings)
		await flushPromises()

		expect(
			wrapper.find('[data-testid="admin-developer-portal-members"]').text(),
		).toBe(
			'The group integriq-developers does not exist yet, so nobody can use the developer portal.',
		)
	})

	it('saves the trimmed group id', async () => {
		answerGets({ [SETTING]: {} })
		put.mockResolvedValue({ data: { group: 'partners', members: 0 } })
		const wrapper = mount(DeveloperPortalSettings)
		await flushPromises()
		expect(wrapper.vm.group).toBe('')
		wrapper.vm.group = '  partners '

		await clickSave(wrapper)
		expect(put).toHaveBeenCalledWith('/index.php' + SETTING, {
			group: 'partners',
		})
		expect(wrapper.vm.saved).toBe('partners')
		expect(wrapper.vm.members).toBe(0)
	})
})

describe('PersonalDataFieldsSettings', () => {
	const SETTING = '/apps/integriq/api/admin/personal-data-fields'

	it('shows the fields always masked and the extra ones', async () => {
		answerGets({
			[SETTING]: { defaults: ['bsn', 'iban'], added: ['phone', 'email'] },
		})
		const wrapper = mount(PersonalDataFieldsSettings)
		await flushPromises()

		expect(
			wrapper.find('[data-testid="admin-personal-data-defaults"]').text(),
		).toBe('Always masked: bsn, iban')
		expect(wrapper.vm.fields).toBe('phone, email')
	})

	it('reads a malformed answer as no fields', async () => {
		answerGets({ [SETTING]: { defaults: 'bsn', added: null } })
		const wrapper = mount(PersonalDataFieldsSettings)
		await flushPromises()

		expect(wrapper.vm.defaults).toEqual([])
		expect(wrapper.vm.fields).toBe('')
	})

	it('saves the typed names as a trimmed list without blanks', async () => {
		answerGets({ [SETTING]: { defaults: [], added: [] } })
		put.mockResolvedValue({ data: { defaults: [], added: ['phone', 'email'] } })
		const wrapper = mount(PersonalDataFieldsSettings)
		await flushPromises()
		wrapper.vm.fields = ' phone, ,email ,'

		await clickSave(wrapper)
		expect(put).toHaveBeenCalledWith('/index.php' + SETTING, {
			fields: ['phone', 'email'],
		})
		expect(wrapper.vm.fields).toBe('phone, email')
	})
})

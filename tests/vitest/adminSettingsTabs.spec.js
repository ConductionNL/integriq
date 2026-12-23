// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin settings page: one CnAdminSettingsShell in the board look with
 * the six tabs of hydra admin-settings-tabs row 10, the open tab in the URL
 * fragment, lazy panels, the version card shown, and every section in a
 * titled CnSettingsSection on exactly one tab.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-settings-page-is-one-tabbed-shell-req-ast-001
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { adminSettingsTabs } from '@/views/admin/adminSettingsTabs.js'

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	const CnAdminSettingsShell = defineComponent({
		name: 'CnAdminSettingsShell',
		props: [
			'appId',
			'appName',
			'look',
			'tabs',
			'tabsVariant',
			'tabInFragment',
			'lazyTabs',
			'showVersionCard',
			'showReimport',
		],
		render() {
			// Draw every panel, so the test sees which sections sit on which tab.
			return h('div', { class: 'shell' }, [
				h('div', { 'data-panel': 'default' }, this.$slots.default?.()),
				...(this.tabs ?? []).map((tab) =>
					h(
						'div',
						{ 'data-panel': tab.id },
						this.$slots[`tab-${tab.id}`]?.(),
					),
				),
			])
		},
	})
	const CnSettingsSection = defineComponent({
		name: 'CnSettingsSection',
		props: ['name'],
		render() {
			return h(
				'section',
				{ class: 'section', 'data-name': this.name },
				this.$slots.default?.(),
			)
		},
	})
	return { CnAdminSettingsShell, CnSettingsSection }
})

// Each section component is stood in for by a stub that names itself.
const { sectionStub } = vi.hoisted(() => ({
	sectionStub: (name) => ({
		default: { name, template: `<div class="stub" data-component="${name}" />` },
	}),
}))
vi.mock('@/views/admin/ActionAuthMatrix.vue', () => sectionStub('ActionAuthMatrix'))
vi.mock('@/views/admin/BerichtenboxSettings.vue', () =>
	sectionStub('BerichtenboxSettings'),
)
vi.mock('@/views/admin/ConnectionAlertSettings.vue', () =>
	sectionStub('ConnectionAlertSettings'),
)
vi.mock('@/views/admin/DeveloperPortalSettings.vue', () =>
	sectionStub('DeveloperPortalSettings'),
)
vi.mock('@/views/admin/DigitalPostAccountSettings.vue', () =>
	sectionStub('DigitalPostAccountSettings'),
)
vi.mock('@/views/admin/DsoActivityMappingSettings.vue', () =>
	sectionStub('DsoActivityMappingSettings'),
)
vi.mock('@/views/admin/DsoPkiSettings.vue', () => sectionStub('DsoPkiSettings'))
vi.mock('@/views/admin/ErrorSinkSettings.vue', () =>
	sectionStub('ErrorSinkSettings'),
)
vi.mock('@/views/admin/EudiIssuerKeySettings.vue', () =>
	sectionStub('EudiIssuerKeySettings'),
)
vi.mock('@/views/admin/ExpressionSourceSettings.vue', () =>
	sectionStub('ExpressionSourceSettings'),
)
vi.mock('@/views/admin/GitHubAppConnectionSettings.vue', () =>
	sectionStub('GitHubAppConnectionSettings'),
)
vi.mock('@/views/admin/IdpRegistrationSettings.vue', () =>
	sectionStub('IdpRegistrationSettings'),
)
vi.mock('@/views/admin/IssueTrackerSyncSettings.vue', () =>
	sectionStub('IssueTrackerSyncSettings'),
)
vi.mock('@/views/admin/MappingLookupSettings.vue', () =>
	sectionStub('MappingLookupSettings'),
)
vi.mock('@/views/admin/OpenFormulierenConnectionSettings.vue', () =>
	sectionStub('OpenFormulierenConnectionSettings'),
)
vi.mock('@/views/admin/OtelSettings.vue', () => sectionStub('OtelSettings'))
vi.mock('@/views/admin/OutlookAddinSettings.vue', () =>
	sectionStub('OutlookAddinSettings'),
)
vi.mock('@/views/admin/PersonalDataFieldsSettings.vue', () =>
	sectionStub('PersonalDataFieldsSettings'),
)
vi.mock('@/views/admin/RetentionSettings.vue', () =>
	sectionStub('RetentionSettings'),
)
vi.mock('@/views/admin/WebhookConnectionsSettings.vue', () =>
	sectionStub('WebhookConnectionsSettings'),
)
vi.mock('@/views/admin/InformationCategoryStarterSetSettings.vue', () =>
	sectionStub('InformationCategoryStarterSetSettings'),
)

const { default: AdminSettings } = await import('@/views/admin/AdminSettings.vue')

const COMPONENTS = adminSettingsTabs().flatMap((tab) =>
	tab.sections.map((section) => section.component),
)

/**
 * Mount the admin root over the section stubs.
 *
 * @return {import('@vue/test-utils').VueWrapper} The wrapper.
 */
function mountPage() {
	return mount(AdminSettings)
}

describe('adminSettingsTabs', () => {
	it('draws the six tabs of hydra row 10 in order', () => {
		expect(adminSettingsTabs().map((tab) => tab.id)).toEqual([
			'general',
			'connections',
			'government',
			'developer',
			'observability',
			'retention',
		])
	})

	it('puts every section on exactly one tab, each with a title', () => {
		expect(new Set(COMPONENTS).size).toBe(COMPONENTS.length)
		expect(COMPONENTS).toHaveLength(21)
		for (const tab of adminSettingsTabs()) {
			expect(tab.label).not.toBe('')
			expect(tab.sections.length).toBeGreaterThan(0)
			for (const section of tab.sections) {
				expect(section.title).not.toBe('')
			}
		}
	})

	it('names only components the admin root registers', () => {
		expect(Object.keys(AdminSettings.components)).toEqual(
			expect.arrayContaining(COMPONENTS),
		)
	})
})

describe('AdminSettings', () => {
	it('is one board shell with underline tabs in the fragment, lazy panels and the version card', () => {
		const shell = mountPage().findComponent({ name: 'CnAdminSettingsShell' })
		expect(shell.props('appId')).toBe('integriq')
		expect(shell.props('look')).toBe('board')
		expect(shell.props('tabsVariant')).toBe('underline')
		expect(shell.props('tabInFragment')).toBe(true)
		expect(shell.props('lazyTabs')).toBe(true)
		expect(shell.props('showVersionCard')).toBeUndefined()
		expect(shell.props('tabs')).toEqual(
			adminSettingsTabs().map(({ id, label }) => ({ id, label })),
		)
	})

	it('draws the first tab in the default slot and each other tab in its own slot', () => {
		const wrapper = mountPage()
		for (const [index, tab] of adminSettingsTabs().entries()) {
			const panel = wrapper.find(
				`[data-panel="${index === 0 ? 'default' : tab.id}"]`,
			)
			const drawn = panel
				.findAll('.stub')
				.map((stub) => stub.attributes('data-component'))
			expect(drawn).toEqual(tab.sections.map((section) => section.component))
		}
		expect(wrapper.find('[data-panel="general"]').findAll('.stub')).toHaveLength(
			0,
		)
	})

	it('wraps each section in a CnSettingsSection named by its title', () => {
		const names = mountPage()
			.findAll('section.section')
			.map((section) => section.attributes('data-name'))
		expect(names).toEqual(
			adminSettingsTabs().flatMap((tab) =>
				tab.sections.map((section) => section.title),
			),
		)
	})
})

<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<template>
	<div class="integriq-admin__section" data-testid="admin-action-auth-section">
		<p class="integriq-admin__hint">
			{{
				t(
					'integriq',
					'Decide which Nextcloud groups may invoke each Integriq action (ADR-023). Admins always pass. Every action defaults to admin-only — tick a group to broaden it.',
				)
			}}
		</p>

		<div v-if="error" class="integriq-admin__action-error" role="alert">
			{{ error }}
		</div>

		<p v-if="loading" class="integriq-admin__hint">
			{{ t('integriq', 'Loading action matrix…') }}
		</p>

		<div v-else class="integriq-admin__matrix-wrapper">
			<section
				v-for="section in sections"
				:key="section.area"
				class="integriq-admin__matrix-section"
				:data-testid="`admin-action-area-${section.area}`">
				<h4 v-if="section.area" class="integriq-admin__matrix-area">
					{{ t('integriq', section.area) }}
				</h4>
				<table class="integriq-admin__matrix">
					<thead>
						<tr>
							<th scope="col">
								{{ t('integriq', 'Action') }}
							</th>
							<th
								v-for="group in columnsOf(section)"
								:key="group"
								scope="col"
								class="integriq-admin__matrix-group">
								{{ columnTitle(group) }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="action in section.actions" :key="action.name">
							<th scope="row" class="integriq-admin__matrix-action">
								<span class="integriq-admin__matrix-label">{{
									t('integriq', action.label)
								}}</span>
								<code class="integriq-admin__matrix-name">{{
									action.name
								}}</code>
								<span
									v-if="warnsOnGrant(action.name)"
									class="integriq-admin__matrix-warning"
									:data-testid="`admin-action-warning-${action.name}`">
									{{
										t(
											'integriq',
											'Granting this shows the configuration of these records; their secret fields stay write-only.',
										)
									}}
								</span>
							</th>
							<td
								v-for="group in columnsOf(section)"
								:key="`${action.name}-${group}`"
								class="integriq-admin__matrix-cell">
								<input
									type="checkbox"
									class="integriq-admin__matrix-checkbox"
									:checked="isChecked(action.name, group)"
									:disabled="group === 'admin'"
									:aria-label="cellLabel(action.name, group)"
									@change="
										toggle(
											action.name,
											group,
											$event.target.checked,
										)
									" />
							</td>
						</tr>
					</tbody>
				</table>
			</section>
		</div>

		<div class="integriq-admin__matrix-actions">
			<NcButton
				variant="primary"
				data-testid="admin-action-matrix-save"
				:disabled="loading || saving"
				@click="save">
				{{
					saving
						? t('integriq', 'Saving…')
						: t('integriq', 'Save action matrix')
				}}
			</NcButton>
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'
import {
	actionSections,
	editableMatrix,
	EVERY_SIGNED_IN_USER,
	savePayload,
	sectionColumns,
	warnsOnGrant,
} from './actionMatrix.js'

/**
 * Admin editor for the ADR-023 action-authorization matrix.
 *
 * Renders one section per area, one row per declared action (its label, with
 * the action name beneath) and one column per Nextcloud group.
 * Each cell is a checkbox: ticking it adds the group to the action's allowed
 * list. The cells are native checkboxes, not NcCheckboxRadioSwitch: the
 * matrix holds ~150 actions x up to 13 columns (1,836 cells on a demo
 * install), and one component per cell cost ~380 ms of script and ~240 ms of
 * style and layout on every load of the admin page's first tab. The synthetic `admin` column is always-on and disabled because
 * Nextcloud admins always pass ActionAuthService::requireAction().
 *
 * @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-2-live
 */
export default {
	name: 'ActionAuthMatrix',

	components: {
		NcButton,
	},

	data() {
		return {
			loading: true,
			saving: false,
			error: '',
			actions: [],
			groups: [],
			// labels / areas: { '<action>': 'text', ... } from the seed.
			labels: {},
			areas: {},
			// matrix: { '<action>': ['group', ...], ... }
			matrix: {},
		}
	},

	computed: {
		/**
		 * The cell label, translated once per render instead of once per cell
		 * (each interpolating t() call sanitises its result; 1,836 cells).
		 *
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-2-live
		 */
		cellLabelTemplate() {
			return this.t('integriq', 'Allow group {group} to perform {action}')
		},

		/** @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-the-screen-groups-actions-by-area-with-labels-req-arc-002 */
		sections() {
			return actionSections(this.actions, {
				areas: this.areas,
				labels: this.labels,
			})
		},
	},

	/** @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one */
	async mounted() {
		await this.load()
	},

	methods: {
		warnsOnGrant,

		/**
		 * The group columns of one section; `admin` is always shown first as a
		 * disabled, always-on column, and a section of object rights adds every
		 * signed-in user.
		 *
		 * @param {{actions: Array<{name: string}>}} section The section.
		 *
		 * @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-object-rights-per-configuration-schema-are-set-on-the-screen-req-arc-003
		 */
		columnsOf(section) {
			return sectionColumns(section, this.groups)
		},

		/**
		 * The heading of a group column.
		 *
		 * @param {string} group The group id.
		 *
		 * @spec openspec/changes/archive/2026-11-25-platform-action-rights-coverage/specs/action-authorization/spec.md#requirement-object-rights-per-configuration-schema-are-set-on-the-screen-req-arc-003
		 */
		columnTitle(group) {
			return group === EVERY_SIGNED_IN_USER
				? this.t('integriq', 'Every signed-in user')
				: group
		},

		/**
		 * The accessible name of one cell's checkbox.
		 *
		 * @param {string} action Action name identifying the matrix row.
		 * @param {string} group Nextcloud group id identifying the column.
		 * @return {string} 'Allow group <group> to perform <action>', translated.
		 *
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#task-2-live
		 */
		cellLabel(action, group) {
			return this.cellLabelTemplate
				.replace('{group}', () => this.columnTitle(group))
				.replace('{action}', () => action)
		},

		/** @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one */
		async load() {
			this.loading = true
			this.error = ''
			try {
				const { data } = await axios.get(
					generateUrl('/apps/integriq/api/admin/action-matrix'),
				)
				this.actions = Array.isArray(data.actions) ? data.actions : []
				this.groups = Array.isArray(data.groups) ? data.groups : []
				this.labels =
					data.labels && typeof data.labels === 'object' ? data.labels : {}
				this.areas =
					data.areas && typeof data.areas === 'object' ? data.areas : {}
				// Clone the matrix into a plain editable map keyed by action.
				this.matrix = editableMatrix(this.actions, data.matrix)
			} catch (e) {
				console.error('Failed to load action matrix', e)
				this.error = this.t('integriq', 'Failed to load the action matrix.')
			} finally {
				this.loading = false
			}
		},

		/**
		 * Decide whether one cell of the matrix renders as ticked. `admin` is
		 * always allowed, whatever the stored list says.
		 *
		 * @param {string} action Action name identifying the matrix row.
		 * @param {string} group Nextcloud group id identifying the column.
		 *
		 * @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one
		 */
		isChecked(action, group) {
			// Admins always pass regardless of the stored list.
			if (group === 'admin') {
				return true
			}
			const allowed = this.matrix[action] || []
			return allowed.includes(group)
		},

		/**
		 * Add or remove one group from an action's allow-list in the local
		 * matrix (persisted later by `save`). The `admin` column is fixed and
		 * ignored here.
		 *
		 * @param {string} action Action name identifying the matrix row.
		 * @param {string} group Nextcloud group id identifying the column.
		 * @param {boolean} checked New checkbox state — true grants the group
		 *   the action, false revokes it.
		 *
		 * @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one
		 */
		toggle(action, group, checked) {
			// The admin column is fixed and never persisted as a toggle.
			if (group === 'admin') {
				return
			}
			const allowed = Array.isArray(this.matrix[action])
				? [...this.matrix[action]]
				: []
			const index = allowed.indexOf(group)
			if (checked === true && index === -1) {
				allowed.push(group)
			} else if (checked === false && index !== -1) {
				allowed.splice(index, 1)
			}
			this.matrix = { ...this.matrix, [action]: allowed }
		},

		/** @spec openspec/specs/action-authorization/spec.md#requirement-the-matrix-is-editable-by-an-administrator-and-only-by-one */
		async save() {
			this.saving = true
			try {
				const { data } = await axios.put(
					generateUrl('/apps/integriq/api/admin/action-matrix'),
					{ matrix: savePayload(this.actions, this.matrix) },
				)
				this.matrix = editableMatrix(this.actions, data && data.matrix)
				showSuccess(this.t('integriq', 'Action matrix saved.'))
				const notApplied =
					data && Array.isArray(data.notApplied) ? data.notApplied : []
				if (notApplied.length > 0) {
					showError(
						this.t(
							'integriq',
							'The object rights of these schemas were not applied: {schemas}',
							{ schemas: notApplied.join(', ') },
						),
					)
				}
			} catch (e) {
				console.error('Failed to save action matrix', e)
				showError(this.t('integriq', 'Failed to save the action matrix.'))
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.integriq-admin__hint {
	color: var(--color-text-maxcontrast);
	margin-bottom: 16px;
}

.integriq-admin__action-error {
	background: var(--color-error);
	color: var(--color-primary-element-text);
	padding: 8px 12px;
	border-radius: var(--border-radius);
	margin-bottom: 16px;
}

.integriq-admin__matrix-wrapper {
	overflow-x: auto;
	margin-bottom: 16px;
}

.integriq-admin__matrix {
	border-collapse: collapse;
	width: 100%;
}

.integriq-admin__matrix th,
.integriq-admin__matrix td {
	border: 1px solid var(--color-border);
	padding: 6px 10px;
	text-align: start;
}

.integriq-admin__matrix-group {
	text-align: center;
	white-space: nowrap;
}

.integriq-admin__matrix-section {
	margin-bottom: 16px;
}

.integriq-admin__matrix-area {
	margin: 12px 0 8px;
}

.integriq-admin__matrix-action {
	white-space: nowrap;
}

.integriq-admin__matrix-label {
	display: block;
}

.integriq-admin__matrix-name {
	display: block;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

.integriq-admin__matrix-warning {
	display: block;
	font-size: 0.85em;
	color: var(--color-warning-text, var(--color-text-maxcontrast));
	white-space: normal;
}

.integriq-admin__matrix-cell {
	text-align: center;
}

.integriq-admin__matrix-checkbox {
	width: 20px;
	height: 20px;
	margin: 0;
	accent-color: var(--color-primary-element);
	cursor: pointer;
}

.integriq-admin__matrix-checkbox:disabled {
	cursor: default;
	opacity: 0.6;
}

.integriq-admin__matrix-checkbox:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}

.integriq-admin__matrix-actions {
	display: flex;
	justify-content: flex-end;
}
</style>

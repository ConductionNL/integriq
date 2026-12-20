<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  Add Rule to Endpoint modal, manifest-driven. Renders an NcSelect
  of available rules (those not already on the endpoint) and PATCHes the
  endpoint via OR.

  Closes #836.

  Backend contract: the endpoint is an OR object (register=integriq,
  schema=endpoint). The modal lists rules from
    GET /api/objects/integriq/rule
  and updates the endpoint via
    PATCH /api/objects/integriq/endpoint/{id}
  with `{ rules: [...string ids...] }`. Multi-select is supported so the
  user can attach several rules in one trip.

  "New rule" opens RuleEditorModal on top of this dialog (create mode). The
  Rules index that used to host that modal went with the old-pages removal
  (Ruben, 7 Dec 2026), which left no screen that creates a rule; this is
  where one is needed, because a rule only runs once an endpoint carries it.
  The new rule is POSTed to OpenRegister and comes back pre-selected, so one
  Save attaches it. REQ-RULEUI-006.
-->
<template>
	<CnDialog
		v-if="open"
		:name="t('integriq', 'Add rule to endpoint')"
		size="normal"
		@closing="onClose">
		<div class="cn-add-endpoint-rule-modal">
			<NcNoteCard v-if="endpointName" type="info">
				<p>
					{{
						t('integriq', 'Endpoint: {name}', {
							name: endpointName,
						})
					}}
				</p>
			</NcNoteCard>

			<NcNoteCard v-if="success" type="success">
				<p>
					{{
						n(
							'integriq',
							'%n rule added to the endpoint.',
							'%n rules added to the endpoint.',
							addedCount,
						)
					}}
				</p>
			</NcNoteCard>
			<NcNoteCard v-if="error" type="error">
				<p>{{ error }}</p>
			</NcNoteCard>

			<form v-if="!success" @submit.prevent="onSave">
				<label for="cn-add-endpoint-rule-select">
					{{ t('integriq', 'Select rules to add') }}
				</label>
				<NcSelect
					id="cn-add-endpoint-rule-select"
					v-model="selectedRules"
					:aria-label-combobox="t('integriq', 'Select rules to add')"
					:options="availableRules"
					:loading="loadingRules"
					:multiple="true"
					:clearable="true"
					:placeholder="t('integriq', 'Pick one or more rules')"
					inputId="cn-add-endpoint-rule-select" />
				<NcButton
					class="cn-add-endpoint-rule-modal__new"
					variant="tertiary"
					data-testid="add-endpoint-rule-new"
					@click="creatingRule = true">
					<template #icon>
						<PlusIcon :size="20" />
					</template>
					{{ t('integriq', 'New rule') }}
				</NcButton>
			</form>
		</div>
		<RuleEditorModal
			:show="creatingRule"
			:item="null"
			:confirm="createRule"
			:close="closeNewRule" />
		<template #actions>
			<NcButton v-if="!success" @click="onClose">
				<template #icon>
					<CancelIcon :size="20" />
				</template>
				{{ t('integriq', 'Cancel') }}
			</NcButton>
			<NcButton
				v-if="!success"
				variant="primary"
				:disabled="!canSave || saving"
				@click="onSave">
				<template #icon>
					<NcLoadingIcon v-if="saving" :size="20" />
					<ContentSaveOutline v-else :size="20" />
				</template>
				{{ t('integriq', 'Save') }}
			</NcButton>
			<NcButton v-if="success" @click="onClose">
				{{ t('integriq', 'Close') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcLoadingIcon, NcNoteCard, NcSelect } from '@nextcloud/vue'
import CancelIcon from 'vue-material-design-icons/Cancel.vue'
import ContentSaveOutline from 'vue-material-design-icons/ContentSaveOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import RuleEditorModal from './RuleEditorModal.vue'

export default {
	name: 'AddEndpointRuleModal',

	components: {
		CnDialog,
		NcButton,
		NcSelect,
		NcLoadingIcon,
		NcNoteCard,
		CancelIcon,
		ContentSaveOutline,
		PlusIcon,
		RuleEditorModal,
	},

	props: {
		/** Whether the modal is mounted/visible. */
		open: { type: Boolean, default: false },
		/** Endpoint row from the row-action context. */
		endpoint: { type: Object, default: null },
	},

	data() {
		return {
			selectedRules: [],
			availableRules: [],
			loadingRules: false,
			saving: false,
			success: false,
			addedCount: 0,
			error: '',
			creatingRule: false,
		}
	},

	computed: {
		/** @spec openspec/specs/rule-editor-ui/spec.md */
		endpointName() {
			return this.endpoint?.name || this.endpoint?.title || ''
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		canSave() {
			return this.selectedRules.length > 0
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		endpointId() {
			return this.endpoint?.id || this.endpoint?.uuid
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		existingRuleIds() {
			const raw = this.endpoint?.rules
			if (!Array.isArray(raw)) return []
			return raw
				.map((r) =>
					typeof r === 'object' && r !== null ? r.id || r.uuid : r,
				)
				.filter((id) => id !== undefined && id !== null)
				.map((id) => String(id))
		},
	},

	watch: {
		/**
		 * @param value
		 * @spec openspec/specs/rule-editor-ui/spec.md
		 */
		open(value) {
			if (value) {
				this.resetState()
				this.fetchRules()
			}
		},
	},

	methods: {
		n,

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		onClose() {
			this.$emit('close')
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		resetState() {
			this.selectedRules = []
			this.saving = false
			this.success = false
			this.addedCount = 0
			this.error = ''
			this.creatingRule = false
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md#requirement-rules-index-offers-a-complete-createedit-modal-req-ruleui-006 */
		closeNewRule() {
			this.creatingRule = false
		},

		/**
		 * RuleEditorModal's `confirm`: create the rule in OpenRegister, then
		 * offer it pre-selected so the next Save attaches it to the endpoint.
		 * A refusal is thrown with the server's message, which the editor shows.
		 *
		 * @param {object} payload The rule the editor built.
		 * @return {Promise<object>} The stored rule.
		 * @spec openspec/specs/rule-editor-ui/spec.md#requirement-rules-index-offers-a-complete-createedit-modal-req-ruleui-006
		 */
		async createRule(payload) {
			let created
			try {
				const response = await axios.post(
					generateUrl('/apps/openregister/api/objects/integriq/rule'),
					payload,
				)
				created = response.data
			} catch (err) {
				throw new Error(
					err?.response?.data?.message
						|| err?.message
						|| t('integriq', 'Failed to create the rule'),
					{ cause: err },
				)
			}
			const id = String(
				created?.id || created?.uuid || created?.['@self']?.id || '',
			)
			if (id) {
				const option = { id, label: created.name || payload.name || id }
				this.availableRules = [
					...this.availableRules.filter((rule) => rule.id !== id),
					option,
				]
				this.selectedRules = [
					...this.selectedRules.filter((rule) => rule.id !== id),
					option,
				]
			}
			return created
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		async fetchRules() {
			this.loadingRules = true
			try {
				const response = await axios.get(
					generateUrl('/apps/openregister/api/objects/integriq/rule'),
					// `_limit`, not `limit` — an unprefixed param is a PROPERTY
					// FILTER in OpenRegister and silently returns `total: 0`
					// under HTTP 200. See requestCollection() in src/views/Rule/actionForms/shared.js.
					{ params: { _limit: 500 } },
				)
				const data = response.data
				const list = Array.isArray(data?.results)
					? data.results
					: Array.isArray(data)
						? data
						: []
				const existing = new Set(this.existingRuleIds)
				this.availableRules = list
					.filter((rule) => {
						const id = String(rule.id || rule.uuid)
						return !existing.has(id)
					})
					.map((rule) => ({
						id: String(rule.id || rule.uuid),
						label: rule.name || rule.title || rule.id,
					}))
			} catch (err) {
				// eslint-disable-next-line no-console
				console.warn('[AddEndpointRuleModal] rules fetch failed', err)
				this.error = t('integriq', 'Failed to load available rules.')
			} finally {
				this.loadingRules = false
			}
		},

		/** @spec openspec/specs/rule-editor-ui/spec.md */
		async onSave() {
			if (!this.canSave || !this.endpointId) return
			this.saving = true
			this.error = ''
			try {
				const newIds = this.selectedRules.map((rule) => String(rule.id))
				const merged = Array.from(
					new Set([...this.existingRuleIds, ...newIds]),
				)
				await axios.patch(
					generateUrl(
						`/apps/openregister/api/objects/integriq/endpoint/${this.endpointId}`,
					),
					{ rules: merged },
				)
				// Rules the endpoint already had are not counted as added.
				this.addedCount = merged.length - new Set(this.existingRuleIds).size
				this.success = true
				showSuccess(
					n(
						'integriq',
						'%n rule added to the endpoint.',
						'%n rules added to the endpoint.',
						this.addedCount,
					),
				)
			} catch (err) {
				const detail = err?.response?.data?.message || err?.message || ''
				this.error =
					t('integriq', 'Failed to add rule to endpoint')
					+ (detail ? `: ${detail}` : '')
				showError(this.error)
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.cn-add-endpoint-rule-modal {
	display: flex;
	flex-direction: column;
	gap: 16px;
	min-width: 480px;
	max-width: 720px;
}

.cn-add-endpoint-rule-modal__new {
	margin-top: 8px;
}
</style>

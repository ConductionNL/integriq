<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->
<!--
  ScriptForm — configures a `script` rule: the function body and its time and
  memory limits. The values live at the root of the rule's `configuration`
  (`source`, `timeoutMs`, `memoryMb`), which is what
  EndpointService::processScriptRule reads. The script runs in OpenRegister's
  flow-code-runner app, never in Nextcloud (sandboxed-tenant-scripts).
-->
<template>
	<div class="action-form" data-testid="rule-action-script">
		<label class="action-form__label" :for="'rule-action-script-source-' + uid">
			{{ t('integriq', 'Script') }}
		</label>
		<textarea
			:id="'rule-action-script-source-' + uid"
			class="action-form__code"
			:value="value.source || ''"
			rows="10"
			spellcheck="false"
			placeholder="item.body.reshaped = true&#10;return item"
			@input="(event) => patch('source', event.target.value)" />
		<p class="action-form__hint">
			{{ t('integriq', 'The script gets the request as item (method, path, query, headers and body) and returns it. It has no network and never sees credentials.') }}
		</p>
		<NcTextField
			:label="t('integriq', 'Time limit (ms)')"
			type="number"
			:modelValue="value.timeoutMs != null ? String(value.timeoutMs) : ''"
			placeholder="1000"
			@update:modelValue="(next) => onNumber('timeoutMs', next)" />
		<NcTextField
			:label="t('integriq', 'Memory limit (MB)')"
			type="number"
			:modelValue="value.memoryMb != null ? String(value.memoryMb) : ''"
			placeholder="32"
			@update:modelValue="(next) => onNumber('memoryMb', next)" />
	</div>
</template>

<script>
import { NcTextField } from '@nextcloud/vue'
import { patchMethod, valueProp } from './shared.js'

let uidCounter = 0

export default {
	name: 'ScriptForm',
	components: { NcTextField },
	props: { ...valueProp },
	data() {
		return { uid: ++uidCounter }
	},

	methods: {
		patch: patchMethod(),
		/**
		 * Store a limit as a number; an empty field removes it so the default applies.
		 *
		 * @param {string} key   The limit's key.
		 * @param {string} raw   The raw text of the number field.
		 * @spec openspec/changes/sandboxed-tenant-scripts/specs/rule-pipeline/spec.md#requirement-a-script-that-exceeds-a-limit-fails-the-request-req-gtp-005
		 */
		onNumber(key, raw) {
			if (raw === '' || raw === null || raw === undefined) {
				const next = { ...(this.value || {}) }
				delete next[key]
				this.$emit('update:value', next)
				return
			}
			const num = Number(raw)
			if (Number.isNaN(num)) return
			this.patch(key, num)
		},
	},
}
</script>

<style scoped src="./actionForm.css"></style>

<style scoped>
.action-form__code {
	width: 100%;
	padding: 8px;
	font-family: var(--font-face-monospace, monospace);
	font-size: 13px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
}

.action-form__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
}
</style>

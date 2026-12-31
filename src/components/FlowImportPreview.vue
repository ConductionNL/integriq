<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<!--
  FlowImportPreview: the flows of a configuration import, one line each, with
  what the import does to the flow and which version it leaves it on. Takes
  OpenRegister's report per flow slug, from the preview or from the import.

  @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-the-import-preview-shows-what-happens-to-each-flow
-->
<template>
	<div
		v-if="entries.length > 0"
		:class="`${block}__bucket`"
		data-testid="preview-flows">
		<h5>{{ t('integriq', 'Flows') }} ({{ entries.length }})</h5>
		<ul>
			<li
				v-for="entry in entries"
				:key="`f-${entry.slug}`"
				:data-action="entry.action">
				<strong>{{ entry.name || entry.slug }}</strong>
				{{ actionLabel(entry) }}
				<span v-if="outcome(entry)">. {{ outcome(entry) }}</span>
			</li>
		</ul>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'

/**
 * What the import does with one flow, in words.
 *
 * @param {object} entry One flow of OpenRegister's report.
 * @return {string} The label.
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-the-import-preview-shows-what-happens-to-each-flow
 */
export function actionLabel(entry) {
	switch (entry.action) {
		case 'create':
			return t('integriq', 'New')
		case 'update':
			return t('integriq', 'Changed')
		case 'unchanged':
			return t('integriq', 'Unchanged')
		default:
			return t('integriq', 'Failed')
	}
}

/**
 * Which version the import leaves the flow on, or why it failed.
 *
 * @param {object} entry One flow of OpenRegister's report.
 * @return {string} The outcome, empty when there is nothing to say.
 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-the-import-preview-shows-what-happens-to-each-flow
 */
export function outcome(entry) {
	if (entry.action === 'failed') {
		return entry.message || ''
	}
	if (entry.action === 'create') {
		return t('integriq', 'Created as a disabled draft. Publish it to use it.')
	}
	if (entry.draft === 'new') {
		return t(
			'integriq',
			'New draft version {version}. The published version keeps running until you publish the draft.',
			{ version: entry.draftVersion },
		)
	}
	if (entry.draft === 'existing') {
		return t('integriq', 'Updates draft version {version}.', {
			version: entry.draftVersion,
		})
	}
	if (entry.action === 'update') {
		return t('integriq', 'Details updated. The version stays the same.')
	}
	return ''
}

export default {
	name: 'FlowImportPreview',

	props: {
		/** BEM block of the host, used for the bucket class. */
		block: { type: String, required: true },
		/** OpenRegister's report per flow, keyed by slug. */
		flows: { type: [Object, Array], default: () => ({}) },
	},

	computed: {
		/**
		 * @return {Array<object>} The flows, each with its slug.
		 * @spec openspec/changes/portable-flows/specs/configuration-export-import/spec.md#requirement-the-import-preview-shows-what-happens-to-each-flow
		 */
		entries() {
			return Object.entries(this.flows || {}).map(([slug, entry]) => ({
				slug,
				...entry,
			}))
		},
	},

	methods: {
		t,
		actionLabel,
		outcome,
	},
}
</script>

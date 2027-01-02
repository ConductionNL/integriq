<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  TraceSteps: the body widget of the TraceDetail page. Draws one
  execution_trace's ordered step timeline and, on a trace with a mapping or
  synchronization step, the "Save as test case" button that opens
  SaveTestCaseModal (automation-integration-regression-tests REQ-IRT-002).

  Replay is not here: it is the page's header actions, declared in the manifest.

  @spec openspec/specs/execution-trace/spec.md#requirement-traces-ui--typed-list-and-detail-timeline-req-007
-->
<template>
	<section class="traceSteps" data-testid="trace-steps">
		<h3>{{ t('integriq', 'Steps') }}</h3>
		<TraceTimelineWidget :steps="steps" />

		<NcButton
			v-if="hasRecordableStep"
			variant="secondary"
			class="traceSteps__saveCase"
			data-testid="save-as-test-case"
			@click="savingCase = true">
			{{ t('integriq', 'Save as test case') }}
		</NcButton>
		<SaveTestCaseModal
			v-if="savingCase"
			:open="savingCase"
			:traceId="String(traceId)"
			:steps="steps"
			@close="savingCase = false" />
	</section>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton } from '@nextcloud/vue'
import { defineAsyncComponent } from 'vue'
import TraceTimelineWidget from './TraceTimelineWidget.vue'
import { recordableSteps } from '../regression/regressionCases.js'

export default {
	name: 'TraceSteps',

	components: {
		NcButton,
		TraceTimelineWidget,
		// Loaded when "Save as test case" is chosen, not with the page.
		SaveTestCaseModal: defineAsyncComponent(
			() => import('../../modals/SaveTestCaseModal.vue'),
		),
	},

	props: {
		/** The trace's id, sent to the test case recorder. */
		traceId: {
			type: [String, Number],
			default: '',
		},

		/** The trace's ordered steps. */
		steps: {
			type: Array,
			default: () => [],
		},
	},

	data() {
		return { savingCase: false }
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-24-automation-integration-regression-tests/specs/integration-regression-tests/spec.md#requirement-a-test-case-can-be-recorded-from-a-traced-execution-req-irt-002 */
		hasRecordableStep() {
			return recordableSteps(this.steps).length > 0
		},
	},

	methods: {
		t,
	},
}
</script>

<style scoped>
.traceSteps__saveCase {
	margin-top: 12px;
}
</style>

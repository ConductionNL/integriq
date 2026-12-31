<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<!--
  IssueSyncPointer: where the old issue sync screen was. GitHub issues sync
  through the github-issues configuration package, so this section only points
  at its flows.

  @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
-->
<template>
	<p class="integriq-admin__hint" data-testid="issue-sync-pointer">
		{{
			t(
				'integriq',
				'GitHub issues sync through the github-issues configuration package.',
			)
		}}
		<a :href="flowsUrl" data-testid="issue-sync-pointer-flows">
			{{ t('integriq', 'Open its flows') }}
		</a>
	</p>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

/**
 * Points an administrator at the flows that replaced the old issue sync screen.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
 */
export default {
	name: 'IssueSyncPointer',
	computed: {
		/**
		 * The flows page of integriq.
		 *
		 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
		 * @return {string} The URL.
		 */
		flowsUrl() {
			return generateUrl('/apps/integriq/flows')
		},
	},

	methods: { t },
}
</script>

#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2
#
# Live run of the Jira and Tempo sync against the synthetic fixture (openspec/changes/jira-tempo-sync, tasks 3.1/3.3).
# Needs a Nextcloud with openregister, dossiq (conduction-issues package installed) and humaniq enabled, served on
# $NC_URL, and this app enabled. Points the jira-cloud and tempo-cloud sources at a local fixture server, registers
# dummy broker credentials (not tokens), runs JiraTempoSyncJob once as a dry run and twice for real, and prints the
# run counts. Compare the written ids with tests/Unit/Service/JiraTempoSync/fixtures/convergence-ids.json.
# WITH_CRM=1 also runs the CRM read (task 2.4) over fixtures/crm-objects.json; it needs pipelinq with a Sales and a
# Service pipeline carrying the importer's stages (CrmPipelines::salesStages() / serviceStages()), and accounts whose
# e-mail or display name match the fixture's users; compare the leads and tickets with that fixture's `built`.
#   NC_ROOT=~/nextcloud NC_URL=http://localhost:8080 bash tests/scripts/jira-tempo-live-run.sh
set -euo pipefail
NC_ROOT=${NC_ROOT:?Nextcloud root}
NC_URL=${NC_URL:-http://localhost:8080}
PORT=${FIXTURE_PORT:-9090}
APP=$(cd "$(dirname "$0")/../.." && pwd)
FIXTURES=$APP/tests/Unit/Service/JiraTempoSync/fixtures
CRM=false; [ "${WITH_CRM:-0}" = 1 ] && CRM=true
CALLS=$(mktemp)
API=(-s -u "${NC_USER:-admin}:${NC_PASS:-admin}" -H 'OCS-APIREQUEST: true' -H 'Content-Type: application/json')
occ() { php "$NC_ROOT/occ" "$@"; }

python3 -I "$APP/tests/scripts/jira-tempo-fixture-server.py" "$FIXTURES/convergence.json" "$PORT" "$CALLS" "$FIXTURES/crm-objects.json" &
SERVER=$!
trap 'kill $SERVER' EXIT
sleep 1

occ config:app:set integriq egress_allowed_hosts --value=127.0.0.1 >/dev/null
for slug in jira-cloud tempo-cloud; do
	uuid=$(occ integriq:source:list | awk -v s="$slug" '$0 ~ s || tolower($0) ~ (s=="jira-cloud" ? "jira cloud" : "tempo cloud") {print $2; exit}')
	curl "${API[@]}" -o /dev/null -X PATCH "$NC_URL/index.php/apps/openregister/api/objects/integriq/source/$uuid" \
		-d "{\"location\":\"http://127.0.0.1:$PORT\",\"isEnabled\":true,\"auth\":\"none\",\"configuration\":{\"headers\":{\"Accept\":\"application/json\"},\"probeEndpoint\":\"/rest/api/3/myself\"}}"
done
known=$(curl "${API[@]}" "$NC_URL/index.php/apps/openregister/api/credentials" \
	| python3 -c "import json,sys; d=json.load(sys.stdin); print(' '.join(c.get('name','') for c in (d.get('results',[]) if isinstance(d,dict) else d)))")
for credential in "jira-cloud-api-token generic-basic" "tempo-cloud-api-token generic-bearer"; do
	set -- $credential
	# The source resolves its credential by name and refuses when two carry it.
	case " $known " in *" $1 "*) continue ;; esac
	curl "${API[@]}" -o /dev/null -X POST "$NC_URL/index.php/apps/openregister/api/credentials" \
		-d "{\"name\":\"$1\",\"provider\":\"$2\",\"secret\":\"fixture-not-a-token\",\"allowedApps\":[\"integriq\"]}"
done

caseType=$(curl "${API[@]}" "$NC_URL/index.php/apps/openregister/api/objects/dossiq/caseType?_limit=200" \
	| python3 -c "import json,sys; print(next(o['id'] for o in json.load(sys.stdin)['results'] if o.get('title') == 'Issue'))")
job=$(occ background-job:list | awk '/JiraTempoSyncJob/ {print $2; exit}')
occ user:info alice >/dev/null 2>&1 || OC_PASS=fixture-user-1234 occ user:add --password-from-env alice >/dev/null
occ config:app:delete integriq jira_tempo_sync_cursors >/dev/null || true

for mode in dry real real; do
	dry=false; [ "$mode" = dry ] && dry=true
	occ config:app:set integriq jira_tempo_sync --value="{\"enabled\":true,\"dryRun\":$dry,\"site\":\"http://127.0.0.1:$PORT\",\"projects\":[\"ABC\"],\"caseType\":\"$caseType\",\"userMap\":{\"acc-1\":\"alice\"},\"crm\":{\"enabled\":$CRM}}" >/dev/null
	occ background-job:execute "$job" --force-execute >/dev/null
	echo "== $mode run"
	grep '"jira-tempo-sync.run"' "$(occ config:system:get datadirectory)/nextcloud.log" | tail -1 \
		| python3 -c "import json,sys; d=json.loads(sys.stdin.read())['data']; [print(k, d[k]) for k in ('dryRun','jira-issues','tempo-worklogs')]"
	if [ "$CRM" = true ]; then
		grep '"jira-tempo-sync.crm"' "$(occ config:system:get datadirectory)/nextcloud.log" | tail -1 \
			| python3 -c "import json,sys; d=json.loads(sys.stdin.read())['data']; print('crm', d.get('changes'), d.get('error'))"
	fi
	echo "cursors: $(occ config:app:get integriq jira_tempo_sync_cursors 2>/dev/null || echo none)"
done
echo "== calls to the fixture (writes would show as REFUSED)"; sort "$CALLS" | uniq -c

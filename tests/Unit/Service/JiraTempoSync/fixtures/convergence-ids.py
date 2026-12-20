"""Compute the ids the jira-migration importer gives the synthetic convergence fixture.

Regenerate convergence-ids.json (jira-migration checked out at #10 or later):
    cd /tmp && python3 -I <this file> <jira-migration> <convergence.json> > convergence-ids.json
"""
import json, sys
root, fixture = sys.argv[1], sys.argv[2]
sys.path[:0] = [root, root + "/classifier"]
from importer import transform
from importer.pipelines import cases

data = json.load(open(fixture))
issues, worklogs = data["issues"], data["worklogs"]
user_map = {}
objs = [cases.issue_to_case(i, user_map=user_map, proposals={}) for i in issues]
objs = cases.keep_known_parents(objs)
cases.link_relations(objs, issues)
case_out = {}
for c in objs:
    case_out[c["@self"]["id"]] = {k: c[k] for k in ("identifier", "parentCase", "blockingCases", "associatedCases") if k in c}
results = {}
by_id = {transform.deterministic_uuid("case", i["id"]): i for i in issues}
for cid, issue in by_id.items():
    r = cases.case_result(issue, cid)
    if r:
        results[r["@self"]["id"]] = {"case": r["case"]}
issue_keys = {str(i["id"]): i["key"] for i in issues}
case_index = transform.case_index_from_objects(objs)
entries = {}
for w in worklogs:
    if transform.leave_type_for_account(transform.worklog_account(w)) is not None:
        continue
    for part in transform.split_humaniq_entry(transform.worklog_to_humaniq_entry(w, issue_keys=issue_keys, case_index=case_index)):
        entries[part["@self"]["id"]] = {k: part[k] for k in ("employeeId", "projectId", "domainObjectRef", "date")}
    assert list(entries)[-len(transform.humaniq_entry_ids(w)):] == transform.humaniq_entry_ids(w)
leave = transform.build_leave_objects(worklogs, user_map={"acc-1": "alice"}, display_names={})
leave_out = {r["@self"]["id"]: {"employeeId": r["employeeId"], "startDate": r["startDate"], "endDate": r["endDate"]} for r in leave["requests"]}
out = {"cases": dict(sorted(case_out.items())), "results": dict(sorted(results.items())), "timeEntries": dict(sorted(entries.items())), "leaveRequests": dict(sorted(leave_out.items()))}
print(json.dumps(out, indent=2, sort_keys=True))

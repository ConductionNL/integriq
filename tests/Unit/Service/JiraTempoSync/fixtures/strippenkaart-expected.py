# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2
"""Build what the jira-migration importer makes of the synthetic strippenkaart fixture.

Regenerate strippenkaart-expected.json (jira-migration checked out at #6 or later):
    cd /tmp && python3 -I <this file> <jira-migration> <strippenkaart.json> > strippenkaart-expected.json
"""
import json, sys
root, fixture = sys.argv[1], sys.argv[2]
sys.path[:0] = [root, root + "/classifier"]
from importer.pipelines import strippenkaart

data = json.load(open(fixture))


class Dump:
    def tempo_accounts(self):
        return data["accounts"]

    def has_project(self, project):
        return project == "BUDGET"

    def issue_list(self, project):
        return data["budgetIssues"]

    def projects(self):
        return ["ALL"]

    def issues(self, project):
        return data["cardIssues"]

    def worklogs(self):
        return iter(data["worklogs"])


class Ctx:
    dump = Dump()
    limit = None


print(json.dumps(strippenkaart.build_objects(Ctx()), indent=1, sort_keys=True))

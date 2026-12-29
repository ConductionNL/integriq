# Design

## D1. Events are mapped from the delivery, not fetched

A push delivery lists its commits with author, message, time and URL; a pull request and a
review delivery carry the action, the actor and the PR. So the mapper needs no extra API
call and costs nothing from the request budget. A commit with `distinct: false` was already
delivered on another branch and is skipped.

## D2. Who an event belongs to

A commit belongs to its author (login, then e-mail, through `userMap`). A pull request
action belongs to the delivery's sender; a review to the reviewer. Nobody else receives it:
an unmapped actor yields no event.

## D3. Issue references

`#n` belongs to the delivery's repository; `owner/name#n` names another. Keys are
`github:<owner/name lower-case>#n`, the external key of a synced issue's case, so the case
lookup is one exact match. A PR's references are read from its title and body; GitHub's
"linked issues" are not in the delivery and would cost an API call per PR, so they are left
for later.

## D4. Storage and access

Schema `code-activity` in integriq's register: `userId`, `occurredAt`, `kind`,
`repository`, `title`, `url`, `caseUuid` (nullable). Each object is owned by its `userId`
and the schema grants no group read, so OpenRegister answers nothing to anyone else,
administrators included. Integriq's own read endpoint resolves the user from the session,
never from a parameter.

## D5. Retention

A background job removes events older than 90 days. Code activity serves the day close;
older work is already booked or never will be.

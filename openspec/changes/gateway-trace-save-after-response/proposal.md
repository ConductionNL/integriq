# The gateway answers without waiting for its execution trace

## Why

A gateway call spends about 330 ms of its time writing its own execution trace: a full OpenRegister create of an `execution_trace` object, with validation, the insert and the created-event listeners (integriq#5783, profile of `GET /api/endpoint/j3-newman`). That write is the floor every gateway call pays, and it keeps the gateway over the 300 ms request budget of the release run.

Nextcloud does not end the response before shutdown functions run, so the only way to take the write out of the call is a background job.

## What changes

- A gateway call that ends in a final state (success, failed or short-circuited) queues its trace in a background job. The job writes the same `execution_trace` object, under the same `traceId`, and then queues the OpenTelemetry export.
- The trace therefore appears after the next background-job run, not when the response is returned.
- A suspended call (202, status running) and the approval resume still write in the request, so a queued write can never land after the resume and overwrite it.
- A trace whose JSON does not fit in a job argument (4000 characters on Nextcloud 32, the server's own limit on later versions) is still written in the request, so no trace is lost.
- Replays and the traces of events, jobs and synchronizations are not changed.

## Impact

- `ExecutionTraceService` gains `persistLater()` (taking a `TraceEnding`: status, error, resume) and `persistQueued()`; `persist()` is unchanged.
- New `ExecutionTracePersistJob` (a queued job), kept in `lib/Service` next to the service that queues it.
- `EndpointService::finalizeTrace()` queues a finished trace instead of writing it.
- Story: ConductionNL/integriq#5842.

## Measured

Sandbox stack (Nextcloud 35 on php -S, sqlite, OpenRegister and integriq enabled), `GET /api/endpoint/j3-newman` as in the J3 journey, admin with an app password, 20 calls per run after 2 warm-up calls:

| code | median | min |
|---|---:|---:|
| main 5fb07724, two runs | 792 ms, 768 ms | 515 ms, 680 ms |
| this change, three runs | 593 ms, 540 ms, 525 ms | 485 ms, 492 ms, 464 ms |

After `occ background-job:worker` ran the 66 queued jobs, the trace list held 66 more traces, one per call.

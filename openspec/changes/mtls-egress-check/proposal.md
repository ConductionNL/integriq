# Every mTLS request passes the egress check

`MtlsTransportService::request()` sends a request to any URL its caller hands it. Two callers, `WusDigipoortProvider` and `BerichtenboxValidatieClient`, check the egress rules first. The other four (`IStandardsClient`, `StufZknClient`, `DsoClient`, `FscDirectoryClient`) do not, so an endpoint configured in a source could point the instance at a host it may not call, and psalm flags the URL as TaintedSSRF.

The transport now asks `EgressGuardInterface` about the URL before it reads any certificate material. A refused URL raises the same `EgressRefusedException` the HTTP clients raise, and nothing is sent.

- The four callers that did not check now need a private-network host in `egress_allowed_hosts`, like every other outbound call.
- The two callers that checked keep their own check, which gives a clearer message for their endpoint. The second check in the transport answers the same way, so it is harmless.

Story: ConductionNL/integriq#5866.

# Draft issue for FirebirdSQL/firebird

Not filed yet. To file it: open <https://github.com/FirebirdSQL/firebird/issues/new>, paste the title below, and paste
everything under "Issue text" as the body. Attach or paste [repro.sh](repro.sh). Check first that nobody has reported
it already (search the issues for `p_sqlst_flags` and `AUTOTERM`), and rerun repro.sh against the newest snapshot. Last checked on 23 December 2026 against 6.0.0.2611: still there,
and no such issue (the closed #8325 and #8409 are about AUTOTERM in isql).

---

**Title:** Firebird 6 server applies stale prepare flags (PREPARE_REQUIRE_SEMICOLON) to clients with protocol < 20

## Issue text

### Summary

On a Firebird 6 server, a client that speaks protocol 19 or lower (for example Firebird 5 isql or fbclient) can have
its statements prepared with `IStatement::PREPARE_REQUIRE_SEMICOLON`, a flag it never sent. Its
`EXECUTE PROCEDURE p` then fails with `Unexpected end of command - line 1, column 20`. This happens once any protocol 20
client has prepared with that flag: isql 6 with `SET AUTOTERM ON` is enough. It continues after that client has
disconnected.

### Versions

- Server: Firebird 6.0.0.2611 snapshot (`LI-T6.0.0.2611 Firebird 6.0 54f9499`), and before it 6.0.0.2610, Docker image
  `firebirdsql/firebird:6-snapshot`, Linux x64, default configuration.
- Clients: isql 5.0.4 (image `firebirdsql/firebird:5`, protocol 19) and isql 6 from the server image (protocol 20).
- Also seen with a third-party driver that implements the wire protocol, with protocol 19 and 15.

### Steps to reproduce

Run the attached `repro.sh` (only Docker needed). It:

1. starts a Firebird 6 snapshot server;
2. creates a database with `create procedure p returns (t varchar(10)) as begin t = 'ok'; end`;
3. runs `execute procedure p;` 200 times in Firebird 5 isql, before anything else;
4. five times, runs isql 6 with `SET AUTOTERM ON` and 200 `select 1 from rdb$database;`, while Firebird 5 isql runs
   `execute procedure p;` 200 times again;
5. runs `execute procedure p;` 200 times in Firebird 5 isql alone.

### Expected

Every `execute procedure p;` in Firebird 5 isql prints `T = ok`.

### Actual

Output of one run (the numbers change from run to run):

```
before any SET AUTOTERM: 0 of 200 prepares in isql 5 fail
round 1, isql 6 with SET AUTOTERM ON at the same time: 0 of 200 prepares in isql 5 fail
round 2, isql 6 with SET AUTOTERM ON at the same time: 37 of 200 prepares in isql 5 fail
round 3, isql 6 with SET AUTOTERM ON at the same time: 4 of 200 prepares in isql 5 fail
round 4, isql 6 with SET AUTOTERM ON at the same time: 200 of 200 prepares in isql 5 fail
round 5, isql 6 with SET AUTOTERM ON at the same time: 0 of 200 prepares in isql 5 fail
afterwards, isql 5 alone: 200 of 200 prepares fail
the error isql 5 got (a prepare of 'execute procedure p', sent without the semicolon):
Statement failed, SQLSTATE = 42000
Dynamic SQL Error
-SQL error code = -104
-Unexpected end of command - line 1, column 20
```

The same happens with two connections in one process. Connection A uses protocol 20 and prepares
`select 1 from rdb$database;` with `PREPARE_REQUIRE_SEMICOLON`. Connection B uses protocol 19 and then prepares
`execute procedure p`. A and B take turns, 1,000 times. In the first such loop none of B's prepares failed; in the
second loop, with new connections, all 1,000 failed.

### Probable cause

In `src/remote/protocol.cpp`, `op_prepare_statement` and `op_exec_immediate` decode `p_sqlst_flags` only when
`port->port_protocol >= PROTOCOL_PREPARE_FLAG`. For older protocols the field keeps whatever the `PACKET` held before.

In `src/remote/server/server.cpp`, `alloc_request()` takes request blocks from the `free_requests` list. It calls
`zap_packet()` on `req_receive` only for a newly allocated block, not for a recycled one. So a recycled block still holds
`p_sqlst_flags` from an earlier protocol 20 prepare, possibly from another connection. `prepare_statement()` then ORs it
into the flags: `StatementMetadata::buildInfoFlags(...) | prepareL->p_sqlst_flags`.

A fix could do either of these:

- set `p_sqlst_flags = 0` when decoding for `port_protocol < PROTOCOL_PREPARE_FLAG`;
- zero the receive packet when a request block is recycled.

`op_execute` and `op_execute2` decode three more fields the same way: `p_sqldata_timeout` (protocol 16),
`p_sqldata_cursor_flags` (18) and `p_sqldata_inline_blob_size` (19). `op_exec_immediate2` does the same with
`p_sqlst_inline_blob_size` (19). I did not test whether those fields leak too. For example, a stale cursor flag could
give a protocol 17 client a scrollable cursor. They may be worth checking with the same fix.

### Smaller, maybe related

With `PREPARE_REQUIRE_SEMICOLON`, a prepare of `select 'a;` (a string left open) fails with `Unexpected end of command`,
as it should. But the line and column numbers in the message are nonsense, for example
`line 2126487392, column 31483`.

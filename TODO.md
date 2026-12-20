# To do

## Upstream (other projects)

- [ ] **Firebird 6: stale prepare flags for clients with protocol < 20.** The server can apply
  `PREPARE_REQUIRE_SEMICOLON` left over from another connection to the prepares of older clients, so their statements
  fail with "Unexpected end of command". The issue draft is ready but not filed:
  [upstream/firebird6-stale-prepare-flags/ISSUE.md](upstream/firebird6-stale-prepare-flags/ISSUE.md). The
  reproduction needs only Docker: `bash upstream/firebird6-stale-prepare-flags/repro.sh`. Before filing, rerun it
  against the newest snapshot and search the existing issues. Once it is fixed, update the note in README.md
  ("Firebird 6 snapshot 6.0.0.2610 has a server bug ...").

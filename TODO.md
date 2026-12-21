# To do

## Upstream (other projects)

- [ ] **Firebird 6: arrays with more than 360 bytes of data cannot be read.** Seen with the snapshot 6.0.0.2610, with fbclient
  5.0.4 as well as with this driver; Firebird 3, 4 and 5 are fine. `create table t (v integer[91])`, store an array, select it:
  "null or invalid array"; with 90 elements it works. Cause: `blb::get_array()` in `src/jrd/blb.cpp` refuses the array when
  `blob->blb_length > BufferArrayDesc::CAPACITY`, but `blb_length` is the length of the descriptor plus all the data, and
  the capacity is that of the descriptor. No issue drafted yet; check the newest snapshot first. Once fixed, remove the
  note in README.md ("Arrays") and the skip in `ArrayTest::testLargeArray()`.

- [ ] **Firebird 6: stale prepare flags for clients with protocol < 20.** The server can apply
  `PREPARE_REQUIRE_SEMICOLON` left over from another connection to the prepares of older clients, so their statements
  fail with "Unexpected end of command". The issue draft is ready but not filed:
  [upstream/firebird6-stale-prepare-flags/ISSUE.md](upstream/firebird6-stale-prepare-flags/ISSUE.md). The
  reproduction needs only Docker: `bash upstream/firebird6-stale-prepare-flags/repro.sh`. Before filing, rerun it
  against the newest snapshot and search the existing issues. Once it is fixed, update the note in README.md
  ("Firebird 6 snapshot 6.0.0.2610 has a server bug ...").

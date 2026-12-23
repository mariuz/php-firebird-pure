# To do

## Upstream (other projects)

- [ ] **Arrays with more than 360 bytes of data cannot be read** (Firebird 6.0.0.2611 and 5.0.5.2064 snapshots; the
  check is on the 4.0 branch too). A regression from commit a840db8 ("Fix stack-based buffer overflow"): `blb::get_array()`
  compares the length of the whole array blob with the size of the descriptor buffer. Filed on 23 December 2026 as
  [FirebirdSQL/firebird#9490](https://github.com/FirebirdSQL/firebird/issues/9490), from
  [upstream/large-arrays/ISSUE.md](upstream/large-arrays/ISSUE.md); reproduction: `bash upstream/large-arrays/repro.sh`.
  Once fixed, update the note in README.md ("Arrays") and the skip in `ArrayTest::testLargeArray()`.

- [ ] **Firebird 6: stale prepare flags for clients with protocol < 20.** The server can apply
  `PREPARE_REQUIRE_SEMICOLON` left over from another connection to the prepares of older clients, so their statements
  fail with "Unexpected end of command". Filed on 23 December 2026 as
  [FirebirdSQL/firebird#9491](https://github.com/FirebirdSQL/firebird/issues/9491), from
  [upstream/firebird6-stale-prepare-flags/ISSUE.md](upstream/firebird6-stale-prepare-flags/ISSUE.md); rerun on 23 December
  2026 against 6.0.0.2611, still there. The
  reproduction needs only Docker: `bash upstream/firebird6-stale-prepare-flags/repro.sh`. Before filing, rerun it
  against the newest snapshot and search the existing issues. Once it is fixed, update the note in README.md
  ("Firebird 6 snapshot 6.0.0.2610 has a server bug ...").

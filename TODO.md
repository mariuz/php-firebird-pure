# To do

## Upstream (other projects)

- [x] **Arrays with more than 360 bytes of data cannot be read** (Firebird 6.0.0.2611 and 5.0.5.2064 snapshots; the
  check is on the 4.0 branch too). A regression from commit a840db8 ("Fix stack-based buffer overflow"): `blb::get_array()`
  compares the length of the whole array blob with the size of the descriptor buffer. Filed on 23 December 2026 as
  [FirebirdSQL/firebird#9490](https://github.com/FirebirdSQL/firebird/issues/9490), from
  [upstream/large-arrays/ISSUE.md](upstream/large-arrays/ISSUE.md); fixed upstream and closed the same day. On 25 December
  2026 `bash upstream/large-arrays/repro.sh` read the `INTEGER[91]` array on the snapshots 6.0.0.2619 and 5.0.5.2079,
  through isql 6 and isql 5.
  - [x] README.md ("Arrays") updated on 25 December 2026. The skip in `ArrayTest::testLargeArray()` stays for the
    snapshots without the fix; no release has it yet.

- [x] **Firebird 6: stale prepare flags for clients with protocol < 20.** The server could apply
  `PREPARE_REQUIRE_SEMICOLON` left over from another connection to the prepares of older clients, so their statements
  failed with "Unexpected end of command". Filed on 23 December 2026 as
  [FirebirdSQL/firebird#9491](https://github.com/FirebirdSQL/firebird/issues/9491), from
  [upstream/firebird6-stale-prepare-flags/ISSUE.md](upstream/firebird6-stale-prepare-flags/ISSUE.md); closed as completed
  the same day. On 25 December 2026 `bash upstream/firebird6-stale-prepare-flags/repro.sh` against 6.0.0.2619: 0 of 200
  prepares of isql 5 failed in every round.
  - [x] README.md updated on 25 December 2026.

## php-firebird (pull requests, all merged)

- [x] [#121](https://github.com/FirebirdSQL/php-firebird/pull/121) `ibase_restore()`: the documented argument order,
  behind a legacy flag.
  - [ ] Read the same `ibase.legacy_flags` bit in this library's `ibase_restore()`.
- [x] [#122](https://github.com/FirebirdSQL/php-firebird/pull/122) service parameter blocks of any length.
- [x] [#123](https://github.com/FirebirdSQL/php-firebird/pull/123) `ibase_gen_id()`: long sequence names and 64-bit
  increments on Windows.
- [x] [#129](https://github.com/FirebirdSQL/php-firebird/pull/129) the size of the transaction parameter buffer.
- [ ] Remove the local worktrees of those branches (`php-firebird-genid`, `-tpb`, `-restore`, `-spb`).

## pdo_firebird (php-src)

- [x] `PDO::PARAM_BOOL` into a column that is not `BOOLEAN` failed with "Binding arrays/objects is not supported".
  Fixed by [php/php-src#26449](https://github.com/php/php-src/pull/26449), merged into PHP-8.4, 8.5, 8.6 and master; in
  NEWS for 8.4.30, 8.5.15 and 8.6.2.
  - [ ] Once those are released, run `PdoTest::testBoolIntoSmallint()` with one of them (it expects the fix from those
    versions on) and drop the remark in README.md.
- [ ] Branch `fix-bool-string` (accept only "true"/"false" as BOOLEAN strings, not prefixes such as "trueish"): one
  commit on PHP-8.4, pushed to the fork, merges cleanly into the current PHP-8.4; pull request not opened. Still needed on
  PHP-8.4, 8.5 and 8.6; master compares whole strings since "tree: use zend_string API when possible" (#24330).

## This library

- [ ] The two-phase commit tests sometimes print "could not drop ... lock time-out" when cleaning up (with Linux and
  Windows PHP alike); not a failure.
- [ ] Roadmap: see "What is not implemented" and "What was not tested" in README.md.

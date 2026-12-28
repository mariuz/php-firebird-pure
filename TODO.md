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
- [ ] Branch `fix-bool-string` (accept only "true"/"false" as BOOLEAN strings, not prefixes such as "trueish"): opened on
  25 December 2026 as [php/php-src#26526](https://github.com/php/php-src/pull/26526) against PHP-8.4. Needed on PHP-8.4,
  8.5 and 8.6; master compares whole strings since "tree: use zend_string API when possible" (#24330).
- [ ] [php/php-src#26359](https://github.com/php/php-src/pull/26359) (`Pdo\Firebird::LOCK_TIMEOUT`, not ours): reviewed
  on 25 December 2026 with three suggestions. This library has the attribute with the same number (1008); if the pull
  request is merged with another number or other behaviour, follow it, and compare the two in `PdoTest`.

## This library

- [ ] The two-phase commit tests sometimes print "could not drop ... lock time-out" when cleaning up (with Linux and
  Windows PHP alike); not a failure.
- [x] `LOCK_TIMEOUT` in `FirebirdPure\PDO`, and nbackup and trace in `Service` (25 December 2026).
- [ ] Roadmap: see "What is not implemented" and "What was not tested" in README.md, and the next section.

## Roadmap (suggested 25 December 2026)

- [ ] **Non-blocking I/O with Fibers**: an adapter for Revolt (AMPHP) or ReactPHP that suspends the fiber while
  `Channel` waits for the server, so that one worker can run queries on several connections at once. Something only
  a driver written in PHP can do; needs an API design first.
- [x] **Firebird 6 schemas** (done 27 December 2026, the 6 snapshot): check that `getColumnMeta()` and the ibase field info give the schema name, add a
  `search_path` connection option, and test both against the 6 snapshot. `ibase_field_info()` leaves the schema out, to
  stay identical to php-firebird.
- [x] **A Doctrine DBAL driver** (done 27 December 2026, `FirebirdPure\Dbal\Driver`) of this library's own, run against DBAL's functional tests, instead of one scenario
  through PDO.
- [x] **More services** (done 27 December 2026): `nfix` was tested only on a database locked in place, not on a file copy; user mapping
  (`isc_action_svc_set_mapping` / `drop_mapping`); the nbackup history clean-up of Firebird 5 (`isc_spb_nbk_clean_history`).
- [ ] **Testing gaps**: PHP on macOS; Windows with `pdo_firebird` and php-firebird loaded beside this library; a Symfony
  scenario (Doctrine ORM and Yii 2 scenarios are done: same results as on `pdo_firebird`, and the Yii one found two bugs,
  fixed in 0.9.0).

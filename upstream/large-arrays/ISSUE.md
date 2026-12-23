# Draft issue for FirebirdSQL/firebird

Not filed yet. To file it: open <https://github.com/FirebirdSQL/firebird/issues/new>, paste the title below, and paste
everything under "Issue text" as the body. Attach or paste [repro.sh](repro.sh) and [store.php](store.php). Check first
that nobody has reported it already (search the issues for `get_array`, `null or invalid array` and `BufferArrayDesc`),
and rerun repro.sh against the newest snapshots. Checked on 23 December 2026: no such issue, and the bug is in
6.0.0.2611 and 5.0.5.2064.

---

**Title:** Regression: arrays with more than 360 bytes of data cannot be read ("null or invalid array") after a840db8

## Issue text

### Summary

Since commit a840db8 ("Fix stack-based buffer overflow"), the server refuses to read an array whose stored data is longer
than about 360 bytes. `select a[91] from t` on an `INTEGER[91]` column fails with `null or invalid array`, and so does
any client reading the array with `isc_array_get_slice`. An `INTEGER[90]` (360 bytes) still works. The arrays are
stored fine; they can no longer be read. The check is also on `v5.0-release` and `v4.0-release`, so the next 5.0 and 4.0
releases would have it too.

### Versions

- Fails: Firebird 6.0.0.2611 snapshot (`LI-T6.0.0.2611 Firebird 6.0 54f9499`, image `firebirdsql/firebird:6-snapshot`)
  and Firebird 5.0.5.2064 snapshot (`LI-V5.0.5.2064 Firebird 5.0 e0329c7`, image `firebirdsql/firebird:5-snapshot`).
- Works: Firebird 5.0.4 (image `firebirdsql/firebird:5`), 4.0.7, 3.0.14.
- Linux x64, default configuration. The same with isql 6 and isql 5 as the client.

### Steps to reproduce

```sql
create table t (a90 integer[90], a91 integer[91]);
-- store one row with both arrays filled, with any client that can write arrays
select a90[90] from t;   -- 90
select a91[91] from t;   -- Statement failed, SQLSTATE = HY000 / null or invalid array
```

SQL cannot write an array, so the attached `repro.sh` stores the row with a PHP client (php-firebird-pure, which
implements the wire protocol) and then reads it with isql 6 and isql 5. Only Docker is needed:
`bash repro.sh firebirdsql/firebird:6-snapshot`, or `firebirdsql/firebird:5-snapshot`, or `firebirdsql/firebird:5` to see
it work.

### Probable cause

`blb::get_array()` in `src/jrd/blb.cpp` now begins:

```cpp
blb* blob = open2(tdbb, transaction, blob_id, 0, 0);

if (blob->blb_length < sizeof(Ods::InternalArrayDesc) ||
    blob->blb_length > BufferArrayDesc::CAPACITY)
{
    blob->BLB_close(tdbb);
    IBERROR(193);           // msg 193 null or invalid array
}
```

`blb_length` is the length of the whole array blob: the descriptor followed by all the elements. `CAPACITY`
(`IAD_LEN(16)`) is the size of the descriptor buffer. So the check refuses every array whose descriptor plus data is
longer than the largest possible descriptor, which for one dimension is about 360 bytes of data.

What has to fit in the buffer is the descriptor, whose length is `iad_length`. A fix could read the fixed part first and
check that:

```cpp
if (blob->blb_length < sizeof(Ods::InternalArrayDesc))
    ... IBERROR(193);

blob->BLB_get_segment(tdbb, desc, sizeof(Ods::InternalArrayDesc));

if (desc->iad_length < sizeof(Ods::InternalArrayDesc) ||
    desc->iad_length > BufferArrayDesc::CAPACITY ||
    desc->iad_length > blob->blb_length)
    ... IBERROR(193);
```

(The callers then read the data after the descriptor, `blb_length - iad_length` bytes, as before.)

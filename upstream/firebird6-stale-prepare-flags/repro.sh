#!/usr/bin/env bash
# Reproduce: Firebird 6 server applies PREPARE_REQUIRE_SEMICOLON left over from another connection
# to prepares of clients that speak protocol 19 or lower.
#
# Needs only Docker. Uses the official images: firebirdsql/firebird:6-snapshot (server and isql 6,
# protocol 20) and firebirdsql/firebird:5 (isql 5, protocol 19 at most).
# Usage: bash repro.sh [rounds]        (default 5)
set -u
ROUNDS=${1:-5}
NET=fb6-flags-repro
SRV=fb6-flags-repro-server
DB=$SRV:/var/lib/firebird/data/repro.fdb
PW=masterkey

docker network create $NET >/dev/null
docker run -d --name $SRV --network $NET -e FIREBIRD_ROOT_PASSWORD=$PW firebirdsql/firebird:6-snapshot >/dev/null
trap 'docker rm -f -v $SRV >/dev/null; docker network rm $NET >/dev/null; rm -f "${OUT:-}"' EXIT
sleep 8
echo "server: $(docker exec $SRV /opt/firebird/bin/isql -z -q </dev/null 2>&1 | head -1)"

isql6() { docker run --rm -i --network $NET firebirdsql/firebird:6-snapshot /opt/firebird/bin/isql -q -user SYSDBA -password $PW "$@"; }
isql5() { docker run --rm -i --network $NET firebirdsql/firebird:5 /opt/firebird/bin/isql -q -user SYSDBA -password $PW "$@"; }

isql6 <<SQL
create database '$DB';
set term ^;
create procedure p returns (t varchar(10)) as begin t = 'ok'; end^
set term ;^
commit;
SQL

# isql 5 (protocol 19): prepares "execute procedure p" (terminator stripped) 200 times
OUT=$(mktemp)
old_client() {
  for i in $(seq 200); do echo "execute procedure p;"; done | isql5 "$DB" >"$OUT" 2>&1
  grep -c "Unexpected end of command" "$OUT"
}
# isql 6 with SET AUTOTERM ON (protocol 20): prepares with PREPARE_REQUIRE_SEMICOLON 200 times
new_client() {
  { echo "set autoterm on;"; for i in $(seq 200); do echo "select 1 from rdb\$database;"; done; } | isql6 "$DB" >/dev/null 2>&1
}

echo "before any SET AUTOTERM: $(old_client) of 200 prepares in isql 5 fail"
for r in $(seq "$ROUNDS"); do
  new_client &
  n=$(old_client)
  wait
  echo "round $r, isql 6 with SET AUTOTERM ON at the same time: $n of 200 prepares in isql 5 fail"
done
echo "afterwards, isql 5 alone: $(old_client) of 200 prepares fail"
echo "the error isql 5 got (a prepare of 'execute procedure p', sent without the semicolon):"
grep -m1 -B3 "Unexpected end of command" "$OUT"

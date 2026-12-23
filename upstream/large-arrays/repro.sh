#!/usr/bin/env bash
# Reproduce: the snapshots of Firebird 6.0.0.2611 and 5.0.5.2064 cannot read an array whose data is longer than
# 360 bytes. An INTEGER[90] reads back; an INTEGER[91] fails with "null or invalid array", through isql 6 and isql 5
# (fbclient 6 and 5) alike. The release Firebird 5.0.4 reads both. The arrays are stored with php-firebird-pure (SQL cannot
# write arrays); any client that can write arrays will do.
# Needs Docker and the PHP image of php-firebird-pure (docker build -t fbpure-php:8.6 docker).
# Usage: bash repro.sh [server image]       (default firebirdsql/firebird:6-snapshot; also firebirdsql/firebird:5-snapshot, :5)
set -u
IMG=${1:-firebirdsql/firebird:6-snapshot}
NET=fb-array-repro
SRV=fb-array-repro-server
DB=/var/lib/firebird/data/repro.fdb
here="$(cd "$(dirname "$0")/../.." && pwd)"

docker network create $NET >/dev/null
docker run -d --name $SRV --network $NET -e FIREBIRD_ROOT_PASSWORD=masterkey "$IMG" >/dev/null
trap 'docker rm -f -v $SRV >/dev/null; docker network rm $NET >/dev/null' EXIT
sleep 8
echo "server: $(docker exec $SRV /opt/firebird/bin/isql -z -q </dev/null 2>&1 | head -1)"

isql() { docker run --rm -i --network $NET "$1" /opt/firebird/bin/isql -q -user SYSDBA -password masterkey "$SRV:$DB"; }

echo "create database '$SRV:$DB'; create table t (a90 integer[90], a91 integer[91]); commit;" \
  | docker run --rm -i --network $NET "$IMG" /opt/firebird/bin/isql -q -user SYSDBA -password masterkey
docker run --rm --network $NET -v "$here":/app fbpure-php:8.6 php /app/upstream/large-arrays/store.php $SRV $DB

for client in firebirdsql/firebird:6-snapshot firebirdsql/firebird:5; do
  echo "--- isql of $client:"
  echo "select a90[90] from t; select a91[91] from t; select a90 from t; select a91 from t;" | isql $client 2>&1
done

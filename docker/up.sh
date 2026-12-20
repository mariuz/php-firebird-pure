#!/usr/bin/env bash
# Start the Firebird servers used by the tests and the benchmark (Docker).
# Usage: docker/up.sh [3 4 5 6]     (default: 5)
set -euo pipefail
docker network inspect fbpure >/dev/null 2>&1 || docker network create fbpure >/dev/null
for v in "${@:-5}"; do
  name="fbpure-fb$v"
  image="firebirdsql/firebird:$v"
  [ "$v" = 6 ] && image="firebirdsql/firebird:6-snapshot"
  if ! docker ps --format '{{.Names}}' | grep -qx "$name"; then
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker run -d --name "$name" --network fbpure -e FIREBIRD_ROOT_PASSWORD=masterkey "$image" >/dev/null
  fi
  echo "$name ($image) running"
done

#!/usr/bin/env bash
# Start the Firebird servers used by the tests and the benchmark (Docker).
# Usage: docker/up.sh [25 3 4 5 6]     (default: 5; 25 is Firebird 2.5, an image of Jacob Alberty's, with
# its databases in /firebird/data and only Legacy_Auth: run the tests with FB_DIR=/firebird/data FB_AUTH_PLUGIN=Legacy_Auth)
set -euo pipefail
docker network inspect fbpure >/dev/null 2>&1 || docker network create fbpure >/dev/null
for v in "${@:-5}"; do
  name="fbpure-fb$v"
  image="firebirdsql/firebird:$v"
  env="FIREBIRD_ROOT_PASSWORD=masterkey"
  [ "$v" = 6 ] && image="firebirdsql/firebird:6-snapshot"
  [ "$v" = 25 ] && image="jacobalberty/firebird:2.5-ss" && env="ISC_PASSWORD=masterkey"
  if ! docker ps --format '{{.Names}}' | grep -qx "$name"; then
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker run -d --name "$name" --network fbpure -e "$env" "$image" >/dev/null
  fi
  echo "$name ($image) running"
done

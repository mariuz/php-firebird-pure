#!/usr/bin/env bash
# Run the benchmark for every driver against the Firebird servers started by docker/up.sh,
# then write benchmark/RESULTS.md. Everything runs in containers on one Docker network.
#   benchmark/run.sh            Firebird 3, 4, 5 and 6
#   benchmark/run.sh 5          Firebird 5 only
#   DRIVERS="pure-pdo pure-core" benchmark/run.sh 5
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
image="${PHP_IMAGE:-fbpure-php:8.6}"
versions="${*:-3 4 5 6}"
drivers="${DRIVERS:-pdo_firebird php-firebird pure-pdo pure-ibase pure-core pure-pdo+jit pure-pdo+zlib}"
# Without php.ini the two C extensions are not loaded, so ibase_* are this library's functions.
pure="-n -d extension=gmp"
jit="-d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M"
mkdir -p "$here/benchmark/results"
for v in $versions; do
  for d in $drivers; do
    options=()
    case "$d" in
      pdo_firebird|php-firebird) flags="" ;;
      *+zlib) flags="$pure"; options=(--options='{"wireCompression":true}') ;;
      *+noinline) flags="$pure"; options=(--options='{"inlineBlobSize":0}') ;;
      *+jit) flags="$pure $jit" ;;
      *) flags="$pure" ;;
    esac
    echo "== Firebird $v, $d"
    # shellcheck disable=SC2086
    docker run --rm --init --network fbpure -v "$here":/app -w /app "$image" \
      php $flags benchmark/bench.php --driver="${d%%+*}" --host="fbpure-fb$v" --out="benchmark/results/fb$v-$d.json" ${options[@]+"${options[@]}"} ${BENCH_ARGS:-}
  done
done
docker run --rm -v "$here":/app -w /app "$image" php benchmark/report.php

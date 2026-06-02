#!/usr/bin/env bash
set -euo pipefail

BASE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$BASE_DIR"

echo "==> Starting cluster"
docker compose up --build -d >/dev/null

echo "==> Waiting for services"
sleep 2

status_of() {
  local port="$1"
  curl -fsS "http://localhost:${port}/status"
}

leader_port() {
  local s1 s2 s3
  s1="$(status_of 8001)"
  s2="$(status_of 8002)"
  s3="$(status_of 8003)"

  if echo "$s1" | grep -q '"is_leader":true'; then
    echo "8001"
    return
  fi
  if echo "$s2" | grep -q '"is_leader":true'; then
    echo "8002"
    return
  fi
  if echo "$s3" | grep -q '"is_leader":true'; then
    echo "8003"
    return
  fi

  echo "No leader found in statuses:" >&2
  echo "8001: $s1" >&2
  echo "8002: $s2" >&2
  echo "8003: $s3" >&2
  return 1
}

echo "==> Initial statuses"
status_of 8001
echo
status_of 8002
echo
status_of 8003
echo

LEADER_BEFORE="$(leader_port)"
echo "==> Leader before failover: ${LEADER_BEFORE}"

echo "==> Write via replica (8002)"
POST1="$(curl -fsS -X POST "http://localhost:8002/data" \
  -H "Content-Type: application/json" \
  -d '{"id":"k1","value":"hello"}')"
echo "$POST1"
echo "$POST1" | grep -q '"ok":true'

echo "==> Read from node 8001"
GET1="$(curl -fsS "http://localhost:8001/data?id=k1")"
echo "$GET1"
echo "$GET1" | grep -q '"id":"k1"'

echo "==> Read from node 8003"
GET2="$(curl -fsS "http://localhost:8003/data?id=k1")"
echo "$GET2"
echo "$GET2" | grep -q '"id":"k1"'

service_name_from_port() {
  case "$1" in
    8001) echo "service1" ;;
    8002) echo "service2" ;;
    8003) echo "service3" ;;
    *) echo "unknown" ;;
  esac
}

OLD_LEADER_SERVICE="$(service_name_from_port "$LEADER_BEFORE")"
if [[ "$OLD_LEADER_SERVICE" == "unknown" ]]; then
  echo "Unknown leader port: $LEADER_BEFORE" >&2
  exit 1
fi

echo "==> Stopping old leader: ${OLD_LEADER_SERVICE}"
docker compose stop "$OLD_LEADER_SERVICE" >/dev/null

echo "==> Waiting for failover"
sleep 8

echo "==> Statuses after failover"
for p in 8001 8002 8003; do
  if [[ "$p" == "$LEADER_BEFORE" ]]; then
    echo "port $p is expected down"
    continue
  fi
  status_of "$p"
  echo
done

NEW_LEADER="$(leader_port || true)"
if [[ -z "${NEW_LEADER}" || "${NEW_LEADER}" == "${LEADER_BEFORE}" ]]; then
  echo "Failover did not elect a new leader" >&2
  docker compose start "$OLD_LEADER_SERVICE" >/dev/null || true
  exit 1
fi
echo "==> New leader: ${NEW_LEADER}"

WRITE_PORT="8003"
if [[ "$WRITE_PORT" == "$LEADER_BEFORE" ]]; then
  WRITE_PORT="8002"
fi

echo "==> Write after failover via ${WRITE_PORT}"
POST2="$(curl -fsS -X POST "http://localhost:${WRITE_PORT}/data" \
  -H "Content-Type: application/json" \
  -d '{"id":"k2","value":"after-failover"}')"
echo "$POST2"
echo "$POST2" | grep -q '"ok":true'

echo "==> Starting old leader back: ${OLD_LEADER_SERVICE}"
docker compose start "$OLD_LEADER_SERVICE" >/dev/null
sleep 2

echo "==> Final statuses"
status_of 8001
echo
status_of 8002
echo
status_of 8003
echo

echo "==> CHECK PASSED"

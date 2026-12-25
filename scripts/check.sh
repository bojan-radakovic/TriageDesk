#!/usr/bin/env bash
# Runs the checks of the project. Needs only Docker: no PHP and no Composer.
#   scripts/check.sh          all of them at the same time
#   scripts/check.sh <name>   one of them: style, static, vulnerable, test or compose
# CI runs the same checks, each on its own machine.
set -euo pipefail
cd "$(dirname "$0")/.."

checks="style static vulnerable test compose"

# Runs a script in the image with the tools. It works on a copy, so nothing reaches the repository.
in_image() {
  local image
  image=$(docker build --quiet --target dev .)
  docker run --rm --init "$image" sh -euc "$1"
}

style() { in_image 'composer validate --strict; vendor/bin/pint --test'; }

static() { in_image 'vendor/bin/phpstan analyse --no-progress --memory-limit=1G'; }

vulnerable() { in_image 'composer audit --locked'; }

# A project of its own, so a running system and its data are not touched.
own_project() {
  export MYSQL_PASSWORD=check MYSQL_PORT=0 API_PORT=0
  export APP_KEY=base64:MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU2Nzg5MDE=
  export COMPOSE_PROJECT_NAME="triagedesk-check-$1-$$" COMPOSE_ENV_FILES=/dev/null
  trap 'docker compose --profile tools down --volumes >/dev/null 2>&1 || true; docker image rm "$COMPOSE_PROJECT_NAME-app" "$COMPOSE_PROJECT_NAME-dev" >/dev/null 2>&1 || true' EXIT
}

# The tests use a real MySQL.
test() (
  own_project test
  docker compose --profile tools build --quiet test
  docker compose --profile tools run --rm --quiet-pull test
)

# Starts the whole system on an empty database.
compose() (
  own_project compose
  fail() { echo "$1"; docker compose logs --tail 30 api; exit 1; }
  docker compose up --build --detach --wait --quiet-pull api || { docker compose logs; exit 1; }
  API_URL="http://$(docker compose port api 8080)"
  export API_URL

  echo "== a team can be created"
  created=$(docker compose exec -T api php artisan team:create Acme Ana ana@acme.example)
  value() { echo "$created" | sed -n "s/^$1: //p"; }
  team=$(value Team) secret=$(value 'Webhook secret') token=$(value 'API token')

  echo "== the same message 20 times at once creates one ticket"
  answers=$(mktemp -d)
  pids=()
  for i in {1..20}; do scripts/send.sh "$team" "$secret" m1 >"$answers/$i" & pids+=($!); done
  for pid in "${pids[@]}"; do wait "$pid" || fail "a request got no answer"; done
  [ "$(sort -u "$answers"/*)" = '{"id":1} 202' ] || { sort "$answers"/* | uniq -c; fail "want the same answer 20 times"; }
  sql() { docker compose exec -T mysql mysql --user=triagedesk --password=check --batch --skip-column-names triagedesk -e "$1" 2>/dev/null; }
  [ "$(sql 'SELECT COUNT(*) FROM tickets')" = 1 ] || fail "want one ticket"

  echo "== the same id with other content is refused"
  [[ "$(scripts/send.sh "$team" "$secret" m1 'Something else')" == *' 409' ]] || fail "it was not"

  echo "== an old signature is refused"
  [[ "$(SIGNED_AT=$(($(date +%s) - 600)) scripts/send.sh "$team" "$secret" m2)" == *' 401' ]] || fail "it was not"

  echo "== the agent can read the ticket"
  curl --silent --max-time 10 -H "Authorization: Bearer $token" "$API_URL/api/tickets/1" |
    grep -q '"subject":"Invoice is wrong"' || fail "it cannot"

  echo "== the secret is not readable in the database"
  [[ "$(sql 'SELECT webhook_secret FROM teams')" != *whsec_* ]] || fail "it is"

  echo "== health follows the database"
  health() { curl --silent --output /dev/null --write-out '%{http_code}' --max-time 20 "$API_URL/up" || true; }
  [ "$(health)" = 200 ] || fail "not healthy with a database"
  docker compose stop mysql
  [ "$(health)" = 500 ] || fail "healthy without a database"
  docker compose up --detach --wait mysql
  [ "$(health)" = 200 ] || fail "not healthy again"

  echo "== the service must not run as root"
  [ "$(docker compose exec -T api id -u)" != 0 ] || fail "it does"

  echo "== the migrations can be undone and run again"
  docker compose run --rm migrate php artisan migrate:refresh --force

  echo "== the service must stop cleanly"
  docker compose stop api
  code=$(docker inspect --format '{{.State.ExitCode}}' "$(docker compose ps --all --quiet api)")
  [ "$code" = 0 ] || fail "it exited with $code"
)

case " $checks " in
  *" ${1:-all} "*) "$1"; exit ;;
esac
[ $# -eq 0 ] || { echo "usage: scripts/check.sh [${checks// /|}]" >&2; exit 2; }
docker info >/dev/null 2>&1 || { echo "Docker is not running." >&2; exit 2; }

logs=$(mktemp -d)
pids=()
for check in $checks; do
  scripts/check.sh "$check" >"$logs/$check.log" 2>&1 &
  pids+=($!)
done

failed=0
for check in $checks; do
  if wait "${pids[0]}"; then
    echo "PASS  $check"
  else
    failed=1
    echo "FAIL  $check   full log: $logs/$check.log"
    tail -25 "$logs/$check.log"
  fi
  pids=("${pids[@]:1}")
done
exit $failed

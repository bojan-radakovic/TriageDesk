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
  export MYSQL_PASSWORD=check MYSQL_PORT=0 API_PORT=0 REDIS_PORT=0
  export ANTHROPIC_API_KEY=fake ANTHROPIC_URL=http://fake-ai:8080/v1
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
  fail() { echo "$1"; docker compose --profile tools logs --tail 30 api worker fake-ai; exit 1; }
  docker compose --profile tools up --build --detach --wait --quiet-pull api worker fake-ai || { docker compose logs; exit 1; }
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

  echo "== the worker triages it, with one call to the AI"
  triaged() { # waits until a ticket is no longer new
    for _ in {1..60}; do
      [ "$(sql "SELECT status FROM tickets WHERE external_message_id = '$1'")" = new ] || return 0
      sleep 0.5
    done
    fail "the ticket is still new"
  }
  triaged m1
  sleep 1 # time for a second call, which would be wrong
  [ "$(sql 'SELECT outcome, input_tokens, output_tokens, cost_nano_usd FROM ai_calls')" = $'valid\t1000\t200\t200000' ] ||
    fail "want one call that costs 0.0002 dollars"

  echo "== the AI gets no address or phone number"
  scripts/send.sh "$team" "$secret" m3 'From bob@example.com' 'Call me: +381 64 123 4567' >/dev/null
  triaged m3
  requests=$(docker compose --profile tools logs --no-log-prefix fake-ai | grep REQUEST)
  [ "$(echo "$requests" | wc -l)" -eq 2 ] || fail "want two requests"
  [[ "$requests" == *'[email]'*'[phone]'* && "$requests" != *bob@* && "$requests" != *4567* ]] || fail "it does"

  echo "== the same id with other content is refused"
  [[ "$(scripts/send.sh "$team" "$secret" m1 'Something else')" == *' 409' ]] || fail "it was not"

  echo "== an old signature is refused"
  [[ "$(SIGNED_AT=$(($(date +%s) - 600)) scripts/send.sh "$team" "$secret" m2)" == *' 401' ]] || fail "it was not"

  echo "== the agent can read the ticket"
  curl --silent --max-time 10 -H "Authorization: Bearer $token" "$API_URL/api/tickets/1" |
    grep -q '"subject":"Invoice is wrong".*"category":"billing"' || fail "it cannot"

  echo "== the secret is not readable in the database"
  [[ "$(sql 'SELECT webhook_secret FROM teams')" != *whsec_* ]] || fail "it is"

  echo "== without the AI a ticket goes to a human"
  docker compose --profile tools stop fake-ai
  scripts/send.sh "$team" "$secret" m4 >/dev/null
  triaged m4
  [ "$(sql "SELECT status, needs_human_reason FROM tickets WHERE external_message_id = 'm4'")" = $'needs_human\tai_unavailable' ] ||
    fail "it did not"

  echo "== health follows the database and the queue"
  health() { curl --silent --output /dev/null --write-out '%{http_code}' --max-time 20 "$API_URL/up" || true; }
  [ "$(health)" = 200 ] || fail "not healthy with a database"
  docker compose stop mysql
  [ "$(health)" = 500 ] || fail "healthy without a database"
  docker compose up --detach --wait mysql
  [ "$(health)" = 200 ] || fail "not healthy again"
  docker compose stop redis
  [ "$(health)" = 500 ] || fail "healthy without a queue"
  docker compose up --detach --wait redis
  [ "$(health)" = 200 ] || fail "not healthy again"

  echo "== the service must not run as root"
  for service in api worker; do
    [ "$(docker compose exec -T "$service" id -u)" != 0 ] || fail "$service does"
  done

  echo "== the migrations can be undone and run again"
  docker compose run --rm migrate php artisan migrate:refresh --force

  echo "== the services must stop cleanly"
  docker compose up --detach --wait worker # it stops itself when it loses the database or Redis
  docker compose stop api worker
  for service in api worker; do
    code=$(docker inspect --format '{{.State.ExitCode}}' "$(docker compose ps --all --quiet "$service")")
    [ "$code" = 0 ] || fail "$service exited with $code"
  done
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

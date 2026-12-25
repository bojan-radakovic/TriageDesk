#!/usr/bin/env bash
# Runs the checks of the project. Needs only Docker: no PHP and no Composer.
#   scripts/check.sh          all of them at the same time
#   scripts/check.sh <name>   one of them: style, static, vulnerable, test, compose or reliability
# CI runs the same checks, each on its own machine.
set -euo pipefail
cd "$(dirname "$0")/.."

checks="style static vulnerable test compose reliability"

# Runs a script in the image with the tools. It works on a copy, so nothing reaches the repository.
in_image() {
  local image id
  id=$(mktemp) # not --quiet, which hides why a build fails
  docker build --progress plain --target dev --iidfile "$id" .
  image=$(cat "$id")
  docker run --rm --init "$image" sh -euc "$1"
}

style() { in_image 'composer validate --strict; vendor/bin/pint --test'; }

static() { in_image 'vendor/bin/phpstan analyse --no-progress --memory-limit=1G'; }

vulnerable() { in_image 'composer audit --locked'; }

# A project of its own, so a running system and its data are not touched.
own_project() {
  export MYSQL_PASSWORD=check MYSQL_PORT=0 API_PORT=0 REDIS_PORT=0 MEILI_PORT=0 REVERB_PORT=0
  export MEILI_MASTER_KEY=check-check-check-check REVERB_APP_SECRET=check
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

fail() { echo "$1"; docker compose --profile tools logs --tail 40 api worker scheduler reverb fake-ai; exit 1; }

sql() { docker compose exec -T mysql mysql --user=triagedesk --password=check --batch --skip-column-names triagedesk -e "$1" 2>/dev/null; }

# Starts the whole system on an empty database.
compose() (
  own_project compose
  docker compose --profile tools up --build --detach --wait --quiet-pull api worker scheduler reverb fake-ai || { docker compose logs; exit 1; }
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
  first=$(sql 'SELECT id FROM tickets') # not always 1, because a refused insert also uses a number
  [ "$(sort -u "$answers"/*)" = "{\"id\":$first} 202" ] || { sort "$answers"/* | uniq -c; fail "want the same answer 20 times"; }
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
  curl --silent --max-time 10 -H "Authorization: Bearer $token" "$API_URL/api/tickets/$first" |
    grep -q '"subject":"Invoice is wrong".*"category":"billing"' || fail "it cannot"

  echo "== the secret is not readable in the database"
  [[ "$(sql 'SELECT webhook_secret FROM teams')" != *whsec_* ]] || fail "it is"

  agent() { # <token> <method> <path> [<curl arguments>]
    local token=$1 method=$2 path=$3
    shift 3
    curl --silent --max-time 10 --request "$method" -H "Authorization: Bearer $token" -H 'Content-Type: application/json' "$@" "$API_URL/api/$path"
  }
  listen() { docker compose --profile tools exec -T fake-ai php tests/listen.php "$@"; }

  echo "== live events reach the agents of the team, and nobody else"
  other=$(docker compose exec -T api php artisan team:create Other Eva eva@other.example)
  other_token=$(echo "$other" | sed -n 's/^API token: //p') other_team=$(echo "$other" | sed -n 's/^Team: //p')
  [ "$(listen "$other_token" "$team" 1)" = refused ] || fail "another team can listen"
  listen "$token" "$team" 25 >"$answers/live" & listeners=($!)
  listen "$other_token" "$other_team" 25 >"$answers/other" & listeners+=($!)
  sleep 2
  scripts/send.sh "$team" "$secret" live 'Private words' >/dev/null
  triaged live
  live=$(sql "SELECT id FROM tickets WHERE external_message_id = 'live'")
  agent "$token" PATCH "tickets/$live" --data '{"assigned_to": 1}' >/dev/null
  sql "UPDATE tickets SET sla_due_at = '2026-01-01' WHERE external_message_id = 'live'"
  docker compose exec -T api php artisan sla:check
  wait "${listeners[@]}"
  events=$(grep "\"id\":$live," "$answers/live" | cut -d' ' -f1 | sort | tr '\n' ' ')
  [ "$events" = 'SlaBreached TicketAssigned TicketCreated TicketTriaged ' ] || { cat "$answers/live"; fail "want every event once"; }
  grep -q '"status":"triaged".*"priority":"P2"' "$answers/live" || fail "the event does not say what changed"
  ! grep -qE 'Private|charged|ana@' "$answers/live" || fail "the events contain text of the customer"
  grep -q subscription_succeeded "$answers/other" && ! grep -qv '^pusher' "$answers/other" || fail "the other team got something else"

  echo "== the search finds a word of the summary, but only for the own team"
  for _ in {1..20}; do found=$(agent "$token" GET 'tickets?search=charged'); [[ "$found" == *"\"id\":$first,"* ]] && break; sleep 0.5; done
  [[ "$found" == *"\"id\":$first,"* ]] || fail "it does not: $found"
  [[ "$(agent "$other_token" GET 'tickets?search=charged')" == '{"data":[]'* ]] || fail "another team finds it"

  echo "== the same reply 10 times at once is one mail"
  pids=()
  for i in {1..10}; do agent "$token" POST "tickets/$first/reply" -H 'Idempotency-Key: r1' --data '{}' >"$answers/$i" & pids+=($!); done
  for pid in "${pids[@]}"; do wait "$pid" || fail "a request got no answer"; done
  [ "$(for i in {1..10}; do cat "$answers/$i"; echo; done | sort -u | grep -c .)" = 1 ] && grep -q 'which invoice' "$answers/1" || fail "want the same answer 10 times"
  for _ in {1..40}; do [ "$(sql 'SELECT COUNT(sent_at) FROM replies')" = 1 ] && break; sleep 0.5; done
  sleep 4 # the worker looks for work every 3 seconds, so a second mail would come now
  [ "$(docker compose logs --no-log-prefix worker | grep -c 'Subject: Re: Invoice is wrong')" = 1 ] || fail "want one mail"

  echo "== an AI client can use the tools, but only of the own team"
  mcp_token() { docker compose exec -T api php artisan team:mcp-token "$@" | sed -n 's/^MCP token: //p'; }
  tool() { # <token> <tool> <arguments>
    curl --silent --max-time 10 -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
      --data "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$2\",\"arguments\":$3}}" "$API_URL/mcp"
  }
  writer=$(mcp_token ana@acme.example --write) stranger=$(mcp_token eva@other.example --write)
  [[ "$(tool "$writer" search_tickets '{"query":"charged"}')" == *'\"id\":'$first,* ]] || fail "it does not find the ticket"
  [[ "$(tool "$writer" add_internal_note "{\"id\":$first,\"note\":\"Ask the bank\"}")" == *'"isError":false'* ]] || fail "it cannot add a note"
  [[ "$(agent "$token" GET "tickets/$first")" == *'"source":"mcp","body":"Ask the bank"'* ]] || fail "the agent does not see the note"
  [[ "$(tool "$stranger" get_ticket "{\"id\":$first}")" == *'There is no such ticket.'* ]] || fail "another team sees the ticket"
  [ "$(sql "SELECT GROUP_CONCAT(tool, ' ', outcome ORDER BY id) FROM mcp_calls")" = 'search_tickets done,add_internal_note done,get_ticket refused' ] || fail "the audit log is wrong"
  pids=()
  for i in {1..10}; do tool "$writer" set_priority "{\"id\":$first,\"priority\":\"P1\",\"reason\":\"Urgent\"}" >/dev/null & pids+=($!); done
  wait "${pids[@]}"
  [ "$(sql "SELECT COUNT(*) FROM internal_notes WHERE body = 'Priority changed from P2 to P1: Urgent'")" = 1 ] || fail "want one note for the same change 10 times at once"
  [ "$(sql "SELECT COUNT(*) FROM mcp_calls WHERE tool = 'set_priority' AND outcome = 'done'")" = 10 ] || fail "want 10 entries in the audit log"

  echo "== without live events and search the rest still works"
  docker compose stop reverb meilisearch
  scripts/send.sh "$team" "$secret" m5 >/dev/null
  triaged m5
  [ "$(sql "SELECT status FROM tickets WHERE external_message_id = 'm5'")" = triaged ] || fail "it does not"
  [ "$(agent "$token" POST "tickets/$first/reply" -H 'Idempotency-Key: r2' --data '{}' --output /dev/null --write-out '%{http_code}')" = 201 ] || fail "no reply"
  [ "$(agent "$token" GET 'tickets?search=charged' --output /dev/null --write-out '%{http_code}')" = 503 ] || fail "want 503 for the search"
  [[ "$(tool "$writer" search_tickets '{"query":"charged"}')" == *'The search does not work'* ]] || fail "no clear error for the AI client"
  [[ "$(tool "$writer" get_ticket "{\"id\":$first}")" == *'"isError":false'* ]] || fail "the other tools do not work without the search"
  docker compose up --detach --wait reverb meilisearch

  echo "== the dashboard of the queue is closed"
  [ "$(curl --silent --output /dev/null --write-out '%{http_code}' "$API_URL/horizon")" = 403 ] || fail "it is open"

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
  for service in api worker scheduler reverb; do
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

# What happens when something breaks, or when there is too much work. Uses short times, see scripts/fast.yml.
reliability() (
  own_project reliability
  export COMPOSE_FILE=docker-compose.yml:scripts/fast.yml
  docker compose --profile tools up --build --detach --wait --quiet-pull api worker scheduler fake-ai || { docker compose logs; exit 1; }
  API_URL="http://$(docker compose port api 8080)"
  export API_URL

  # Every case has a team of its own, because the limits are per team. Sets $team and $secret.
  new_team() {
    local created
    created=$(docker compose exec -T api php artisan team:create "$1" Ana "$1@example.com")
    team=$(echo "$created" | sed -n 's/^Team: //p') secret=$(echo "$created" | sed -n 's/^Webhook secret: //p')
  }
  send() { # <number of tickets> <subject>
    local i
    for ((i = 1; i <= $1; i++)); do
      [[ "$(scripts/send.sh "$team" "$secret" "m$i" "$2")" == *' 202' ]] || fail "$2: the message was not accepted"
    done
  }
  until_sql() { # <seconds> <wanted> <query> <what it means>
    local got i
    for ((i = 0; i < $1 * 2; i++)); do
      got=$(sql "$3") && [ "$got" = "$2" ] && return
      sleep 0.5
    done
    fail "$4: want $2, got $got"
  }

  echo "== a worker that is killed during a call leaves no ticket behind"
  new_team killed
  send 1 'sleep=2'
  until_sql 10 started "SELECT outcome FROM ai_calls WHERE team_id = $team" "the call has started"
  docker compose kill worker
  docker compose up --detach worker
  until_sql 40 triaged "SELECT status FROM tickets WHERE team_id = $team" "the ticket after the crash"
  until_sql 1 'started,valid' "SELECT GROUP_CONCAT(outcome ORDER BY id) FROM ai_calls WHERE team_id = $team" "its calls"

  echo "== a message is accepted while Redis is down"
  new_team no-redis
  docker compose stop redis
  send 1 'no redis'
  until_sql 1 new "SELECT status FROM tickets WHERE team_id = $team" "the ticket without a queue"
  docker compose up --detach --wait redis worker
  without_redis=$team # triage:recover runs once a minute, so the result is checked at the end

  echo "== three timeouts, and an error that goes on"
  new_team timeout
  send 1 'sleep=5'
  timeout=$team
  new_team error
  send 1 'status=500'
  error=$team

  echo "== more tickets than a team may triage in a minute"
  new_team busy
  send 13 'busy'
  busy=$team

  echo "== parallel calls, and money for two or three"
  new_team poor
  sql "UPDATE teams SET daily_budget_nano_usd = 7000000 WHERE id = $team"
  send 9 'costly sleep=1'
  poor=$team

  until_sql 60 0 "SELECT COUNT(*) FROM tickets WHERE team_id = $poor AND status = 'new'" "poor: tickets that are still new"
  echo "$(sql "SELECT COUNT(*), SUM(cost_nano_usd) FROM ai_calls WHERE team_id = $poor") calls and their cost"
  # The third call fits only if it starts after the first two have ended.
  until_sql 1 1 "SELECT COUNT(*) IN (2, 3) FROM ai_calls WHERE team_id = $poor AND outcome = 'valid'" "poor: two or three calls"
  until_sql 1 9 "SELECT SUM(status = 'triaged') + SUM(needs_human_reason = 'budget_exceeded') FROM tickets WHERE team_id = $poor" "poor: tickets with an answer or without money"
  until_sql 1 1 "SELECT used_nano_usd = (SELECT SUM(cost_nano_usd) FROM ai_calls WHERE team_id = $poor) AND used_nano_usd <= 7000000 FROM ai_budgets WHERE team_id = $poor" "poor: the budget is right"

  for team in $timeout $error; do
    until_sql 60 $'needs_human\tai_unavailable' "SELECT status, needs_human_reason FROM tickets WHERE team_id = $team" "the ticket after three failures"
    until_sql 1 'failed,failed,failed' "SELECT GROUP_CONCAT(outcome) FROM ai_calls WHERE team_id = $team" "its calls"
  done

  until_sql 100 13 "SELECT COUNT(*) FROM tickets WHERE team_id = $busy AND status = 'triaged'" "busy: triaged tickets"
  until_sql 1 13 "SELECT COUNT(*) FROM ai_calls WHERE team_id = $busy" "busy: calls"
  until_sql 1 10 "SELECT COUNT(*) FROM ai_calls WHERE team_id = $busy AND created_at < (SELECT MIN(created_at) + INTERVAL 50 SECOND FROM tickets WHERE team_id = $busy)" "busy: calls in the first minute"

  until_sql 80 triaged "SELECT status FROM tickets WHERE team_id = $without_redis" "the ticket that came while Redis was down"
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

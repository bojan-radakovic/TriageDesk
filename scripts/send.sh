#!/usr/bin/env bash
# Signs a message as a mail provider would, and sends it to the webhook. Prints the answer and its status.
#   scripts/send.sh <team> <webhook secret> <message id> [<subject> [<body>]]
# API_URL is where the API runs. SIGNED_AT is the time of the signature, by default now.
set -euo pipefail
[ $# -ge 3 ] || { sed -n '2,4p' "$0" >&2; exit 2; }

team=$1 secret=$2 id=$3
json() { # a JSON string of one argument
  local s=$1
  s=${s//\\/\\\\} s=${s//\"/\\\"} s=${s//$'\n'/\\n}
  printf '"%s"' "$s"
}
body="{\"subject\":$(json "${4:-Invoice is wrong}"),\"body\":$(json "${5:-I was charged twice in December.}"),\"customer_email\":\"ana@example.com\"}"
time=${SIGNED_AT:-$(date +%s)}

key=$(printf '%s' "${secret#whsec_}" | openssl base64 -d -A | od -An -vtx1 | tr -d ' \n')
signature=$(printf '%s' "$id.$time.$body" | openssl dgst -sha256 -mac HMAC -macopt "hexkey:$key" -binary | openssl base64 -A)

curl --silent --show-error --max-time 30 --write-out ' %{http_code}\n' \
  -H 'Content-Type: application/json' -H "webhook-id: $id" -H "webhook-timestamp: $time" \
  -H "webhook-signature: v1,$signature" --data-binary "$body" \
  "${API_URL:-http://localhost:8086}/api/inbound/$team"

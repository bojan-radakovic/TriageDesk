# TriageDesk

A helpdesk backend in Laravel where incoming support messages will be triaged by AI. It is built
in phases, described in [SPEC.md](SPEC.md). This is the first one: a signed webhook turns messages
into tickets, and agents can read the tickets of their own team. There is no AI in it yet.

## Run it

This needs only Docker.

```bash
cp .env.example .env
```

Set `APP_KEY` in `.env` (the file says how), then start the system and create a team:

```bash
docker compose up --build --detach --wait api
docker compose exec api php artisan team:create Acme Ana ana@acme.example
```

The command prints the team's number, its webhook secret and an API token. Send a signed
message, and read the ticket:

```bash
scripts/send.sh <team> <webhook secret> message-1 "Invoice is wrong" "I was charged twice."
curl -H "Authorization: Bearer <token>" http://localhost:8086/api/tickets/1
```

Sending `message-1` again returns the same ticket. Sending it with another text returns `409`.

The ports 8086 and 3307 are open only on this computer. `API_PORT` and `MYSQL_PORT` change them.

## The webhook

`POST /api/inbound/{team}` follows [Standard Webhooks](https://www.standardwebhooks.com).

| Answer | When |
|---|---|
| `202` | The ticket was created, or the same message was already received |
| `401` | The signature is missing, wrong, of another team or more than 5 minutes off, or the team does not exist |
| `409` | The `webhook-id` was already used for another message |
| `413` | The body is over 256 KB |
| `422` | A field is missing or invalid |

A unique index, not a lookup before the insert, makes sure that two simultaneous deliveries
create one ticket.

## Tests

```bash
scripts/check.sh
```

It runs the style check, static analysis, the search for known vulnerabilities, the tests on a
real MySQL, and a check that starts the whole system on an empty database and sends the same
message 20 times at once. CI runs the same script.

## License

[MIT](LICENSE)

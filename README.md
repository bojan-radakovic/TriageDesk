# TriageDesk

A helpdesk backend in Laravel where incoming support messages are triaged by AI. It is built in
phases, described in [SPEC.md](SPEC.md). So far a signed webhook turns messages into tickets, and
the AI gives each one a category, a priority, a summary and a suggested reply. When its answer
cannot be used, the ticket goes to a human. Agents can read the tickets of their own team.

## Run it

This needs only Docker.

```bash
cp .env.example .env
```

Set `APP_KEY` in `.env` (the file says how). `ANTHROPIC_API_KEY` is optional: without it nothing is
sent to the AI, and every ticket goes to a human. With it, every new ticket is a paid call.

Then start the system and create a team:

```bash
docker compose up --build --detach --wait api worker
docker compose exec api php artisan team:create Acme Ana ana@acme.example
```

The command prints the team's number, its webhook secret and an API token. Send a signed
message, and read the ticket:

```bash
scripts/send.sh <team> <webhook secret> message-1 "Invoice is wrong" "I was charged twice."
curl -H "Authorization: Bearer <token>" http://localhost:8086/api/tickets/1
```

Sending `message-1` again returns the same ticket. Sending it with another text returns `409`.

The ports 8086, 3307 and 6380 are open only on this computer. `API_PORT`, `MYSQL_PORT` and
`REDIS_PORT` change them.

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

## The triage

The webhook only stores the ticket and puts a job in the queue. A worker does the rest:

- **The text is data.** It goes to the model as JSON in a block that it cannot close. This makes
  injection harder, not impossible, so the answer is never trusted either.
- **Personal data is hidden.** Email addresses and phone numbers are replaced before the text leaves
  the system. Names, addresses and phone numbers in unusual formats are not, and some order numbers
  look like phone numbers. The database keeps the original.
- **The answer is checked.** The category must be one of the team's, and the priority, language,
  lengths and confidence must be valid. A bad answer is asked for once more, with the errors.
- **A human gets the rest.** The ticket becomes `needs_human` with a reason: `invalid_answer`,
  `low_confidence` or `ai_unavailable`.
- **An agent wins.** A result is stored only while the ticket is still `new`.
- **Every call is counted.** `ai_calls` has the tokens and the cost in billionths of a dollar, also
  for bad answers, because they are billed.

**The real API was never called.** The request follows the documentation of Anthropic, but it was tested
only against fake answers. So how good the triage is, and whether the model resists injection, was
not measured.

Not there yet: an error of the AI service is not retried, there is no budget, and a worker that is
killed leaves its ticket in `new`. That is the next phase.

## Tests

```bash
scripts/check.sh
```

It runs the style check, static analysis, the search for known vulnerabilities, the tests on a
real MySQL, and a check that starts the whole system on an empty database and sends the same
message 20 times at once. A small fake server answers instead of the AI, so no check costs money.
CI runs the same script.

## License

[MIT](LICENSE)

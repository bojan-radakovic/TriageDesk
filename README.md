# TriageDesk

A helpdesk backend in Laravel where incoming support messages are triaged by AI. It is built in
phases, described in [SPEC.md](SPEC.md). So far a signed webhook turns messages into tickets, and
the AI gives each one a category, a priority, a summary and a suggested reply. When its answer
cannot be used, the ticket goes to a human. Agents list, search, assign and answer the tickets of
their own team, and get live events. An agent's own AI client can help with the tickets over MCP.

## Run it

This needs only Docker.

```bash
cp .env.example .env
```

Set `APP_KEY`, `MEILI_MASTER_KEY` and `REVERB_APP_SECRET` in `.env` (the file says how). `ANTHROPIC_API_KEY` is optional: without it nothing is
sent to the AI, and every ticket goes to a human. With it, every new ticket is a paid call.

Then start the system and create a team:

```bash
docker compose up --build --detach --wait api worker scheduler reverb
docker compose exec api php artisan team:create Acme Ana ana@acme.example
```

The command prints the team's number, its webhook secret and an API token. Send a signed
message, and read the ticket:

```bash
scripts/send.sh <team> <webhook secret> message-1 "Invoice is wrong" "I was charged twice."
curl -H "Authorization: Bearer <token>" http://localhost:8086/api/tickets/1
```

Sending `message-1` again returns the same ticket. Sending it with another text returns `409`.

The ports 8086, 8087, 3307, 6380 and 7701 are open only on this computer. `API_PORT`,
`REVERB_PORT`, `MYSQL_PORT`, `REDIS_PORT` and `MEILI_PORT` change them. With `HORIZON_DASHBOARD=true` in `.env` the queue can be watched on
http://localhost:8086/horizon. That page has no login, so it is off by default.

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
  `low_confidence`, `ai_unavailable`, `budget_exceeded` or `not_triaged`.
- **An agent wins.** A result is stored only while the ticket is still `new`.
- **Every call is counted.** `ai_calls` has the tokens and the cost in billionths of a dollar, also
  for bad answers, because they are billed.

**The real API was never called.** The request follows the documentation of Anthropic, but it was tested
only against fake answers. So how good the triage is, and whether the model resists injection, was
not measured.

### When something breaks

| What happens | What the system does |
|---|---|
| The AI service fails or does not answer | Tries at most 3 times, after about 10 and 60 seconds, then a human takes over |
| The key is wrong or the credit is gone | A human takes over at once, because trying again cannot help |
| A team gets more than 30 tickets in a minute | The others wait. Waiting is not counted as a failure |
| A worker is killed | Another one gets the job after 3 minutes. The crash counts as a failure |
| Redis is down | The webhook still accepts messages. A command that runs every minute queues them later |
| A ticket is still `new` after an hour | A human takes over |

### The budget

A team can spend $1 a day (UTC). Before a call, its highest possible cost is reserved with a single
`UPDATE` that also checks the limit, so parallel jobs cannot spend the same money. Afterwards the
real cost replaces it. When it is not known whether a call is billed, for example after a timeout,
the reservation stays until the day is over: a team may stop a little early, but never too late.

A job can run twice, for example when a worker dies between the answer and storing it. Then the
call is paid twice, and both are in the budget. The result is still stored only once.

## The work of the agents

Every request needs the API token. A ticket of another team answers `404`, like one that does not exist.

| Request | What it does |
|---|---|
| `GET /api/tickets` | The tickets of the team. Filters: `status`, `priority`, `category`, `assigned_to`, `search`, `per_page` |
| `GET /api/tickets/{id}` | One ticket with its replies and internal notes |
| `PATCH /api/tickets/{id}` | Changes `status` (`open`, `waiting`, `resolved`), `priority` or `assigned_to` |
| `POST /api/tickets/{id}/reply` | Sends `body`, or the suggested reply when there is no `body` |
| `GET /api/usage` | Calls, tokens and cost of the AI per day, for 30 days |

- **A reply is stored once.** It needs an `Idempotency-Key` header. The same key and text again
  return the first reply, and another text returns `409`. The mail goes only to the log, never to a
  customer: `docker compose logs worker` shows it. If a worker dies between sending the mail and
  noting that it was sent, the mail goes out twice.
- **The first reply has a deadline:** 1 hour for P1, 4 for P2, a day for P3 and 3 days for P4, counted
  from the arrival. Without a priority it is 4 hours. A command marks late tickets every minute. A reply
  that is late, but comes before the next run of the command, is not marked.
- **Live events** are `TicketCreated`, `TicketTriaged`, `TicketAssigned` and `SlaBreached` on the
  private channel `teams.{id}`, for any Pusher client on port 8087 with the key `triagedesk`. They have
  no text of the customer. An event can get lost, for example when Redis is down, and two
  events can arrive in the wrong order. So a client should take an event as a hint to read the ticket
  again, and read the list again after it connects.
- **The search never decides who sees what.** Meilisearch returns only numbers, and the tickets are
  read from the database with the check of the team. It considers the 200 best matches, and it is
  a moment behind the database. When it is down, a search returns `503` and everything else works.
- **The last change wins** when two agents change the same field at once.

If the index is lost or tickets are missing in it, this fills it again:

```bash
docker compose exec api php artisan scout:import "App\\Models\\Ticket"
```

## AI clients (MCP)

[MCP](https://modelcontextprotocol.io) lets an AI client, such as Claude Code, use the tools of another
program. The server is at `POST /mcp` and needs a token of its own:

```bash
docker compose exec api php artisan team:mcp-token ana@acme.example --write
claude mcp add --transport http triagedesk http://localhost:8086/mcp --header "Authorization: Bearer <MCP token>"
```

| Tool | What it does | Ability |
|---|---|---|
| `search_tickets` | Finds up to 20 tickets by words, status and priority | `mcp:read` |
| `get_ticket` | Returns one ticket with its replies and notes | `mcp:read` |
| `set_priority` | Changes the priority and the deadline. The reason becomes an internal note | `mcp:write` |
| `add_internal_note` | Adds a note that only agents can read | `mcp:write` |

- **No tool of this server can contact a customer**, and only a token created with `--write` can
  change anything.
- **The other tools of the client are a risk.** The text of a ticket may try to give orders to the AI
  client. It is marked as untrusted, but that is no guarantee. If the client can also browse the web, run
  commands or send mail, such a text could make it leak tickets, even with a token that only reads. Use a
  client without such tools, or approve every call.
- **Personal data is hidden** like in the triage, with the same gaps, and the customer's address is
  left out. The search works on the original text, so a client can test whether a known address is
  mentioned in the tickets of its team.
- **Every call of a tool is logged** in `mcp_calls`, also a refused one: who, with which token, which tool and
  ticket, and how it ended. The texts are not logged. The change and its entry are stored together
  or not at all. A request without a valid token, over the limit of 60 a minute, or that is not
  valid MCP never reaches a tool and is not logged.
- A token works for 90 days, only here. A token of the API does not work here.

Claude Code connects to it with the command above. The tools themselves were tested only with plain HTTP
requests, so how well an AI client uses them was not checked.

## Tests

```bash
scripts/check.sh
```

It runs the style check, static analysis, the search for known vulnerabilities, the tests on a
real MySQL, and a check that starts the whole system on an empty database and sends the same
message 20 times at once. There a real WebSocket client listens for the events, and the search and
the mails are checked too. One more check breaks things on purpose: it kills a worker during a call,
stops Redis, and starts more work than the limits allow. It takes about two minutes. A small fake server answers instead of the AI, so no
check costs money.
CI runs the same script.

## License

[MIT](LICENSE)

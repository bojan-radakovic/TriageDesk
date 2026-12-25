# TriageDesk

[![CI](https://github.com/bojan-radakovic/TriageDesk/actions/workflows/ci.yml/badge.svg)](https://github.com/bojan-radakovic/TriageDesk/actions/workflows/ci.yml)

A helpdesk backend in Laravel. Customers' messages arrive over a webhook, and an AI gives each ticket a
category, a priority, a summary and a suggested reply. Agents answer the tickets over an API, and their
own AI clients can help over MCP.

AI is an unreliable part: it is slow, it costs money, it can be wrong, and a customer can try to
trick it. The project is about building a dependable system around it.

## What it shows

- **AI that is never trusted.** Its answers are checked, and a human takes over when they cannot be used
- **A budget that holds**, also when many jobs run at once
- **No lost and no double tickets**, even when a worker is killed or Redis is down
- **Strict separation of teams** in the API, the search, the live events and the MCP server
- **Tests on real services**, with failures caused on purpose, and none of them calls the paid API

Laravel 13, PHP 8.5, MySQL, Redis, Horizon, Reverb, Meilisearch, Laravel AI SDK, Laravel MCP, Pest,
Larastan at its highest level, Docker and GitHub Actions.

## The way of a ticket

```mermaid
flowchart TD
    M[Message of a customer] -->|signed webhook| W{Signature right?}
    W -->|no| R[401]
    W -->|yes| T[(Ticket is stored once)]
    T -->|queue| B{Money left today?}
    B -->|yes| A[Hide personal data, ask the AI]
    A --> V{Answer valid?}
    V -->|no, first time| A
    V -->|yes| C{Sure enough?}
    C -->|yes| D[triaged, with a suggested reply]
    B -->|no| H[needs_human, with the reason]
    V -->|no, second time| H
    C -->|no| H
    A -->|3 failures| H
    D --> G[An agent decides]
    H --> G
    G -->|reply| E[Mail, only to the log]
```

## Try it

This needs only Docker. The example uses a small fake server instead of the AI, so it needs no key and
costs nothing. The fake gives every message the same answer.

```bash
git clone https://github.com/bojan-radakovic/TriageDesk.git && cd TriageDesk
cp .env.example .env
```

Set `APP_KEY`, `MEILI_MASTER_KEY` and `REVERB_APP_SECRET` in `.env` (the file says how), and for the fake
server these two:

```bash
ANTHROPIC_API_KEY=fake
ANTHROPIC_URL=http://fake-ai:8080/v1
```

Start everything, and create a team with its first agent:

```bash
docker compose --profile tools up --build --detach --wait api worker scheduler reverb fake-ai
docker compose exec api php artisan team:create Acme Ana ana@acme.example
```

The last command prints the team's number, its webhook secret and an API token. Send a message as a
customer, and look at the ticket after a few seconds:

```bash
scripts/send.sh <team> <webhook secret> message-1 "Invoice is wrong" "I was charged twice."
curl -H "Authorization: Bearer <token>" http://localhost:8086/api/tickets/1
```

Accept the suggested reply, and see the mail in the log:

```bash
curl -X POST -H "Authorization: Bearer <token>" -H "Idempotency-Key: reply-1" http://localhost:8086/api/tickets/1/reply
docker compose logs worker | grep -A 12 "Subject:"
```

`docker compose --profile tools down --volumes` removes everything again.

**With the real AI**, set `ANTHROPIC_API_KEY` to a real key and leave `ANTHROPIC_URL` out. Then every new
ticket is a paid call. Without any key, every ticket goes to a human.

The ports 8086, 8087, 3307, 6380 and 7701 are open only on this computer, and `.env` can change them with
`API_PORT`, `REVERB_PORT`, `MYSQL_PORT`, `REDIS_PORT` and `MEILI_PORT`. With `HORIZON_DASHBOARD=true` the
queue can be watched on http://localhost:8086/horizon. That page has no login, so it is off by default.

## Decisions and trade-offs

### Messages

- **A unique index prevents double tickets**, not a lookup before the insert. So two deliveries at the
  same moment create one ticket. The same id with another text is refused with `409`.
- **The webhook only stores the ticket.** The AI works later in a queue, so a slow AI cannot make the
  sender wait or time out.
- **Every team has its own secret**, and the signature follows
  [Standard Webhooks](https://www.standardwebhooks.com). The time is signed too, so an old request
  cannot be sent again.

### The AI

- **The text is data.** It goes to the model as JSON in a block that it cannot close. This makes
  injection harder, not impossible. So the answer can only fill a few checked fields, and nothing is
  ever sent to a customer without an agent.
- **What cannot be detected:** an answer that is wrong but valid. An agent sees the ticket and can
  correct it.
- **A human gets the rest.** The ticket says why: `invalid_answer`, `low_confidence`, `ai_unavailable`,
  `budget_exceeded` or `not_triaged`.
- **An agent wins.** The result of the AI is stored only while the ticket is still `new`.
- **Personal data is hidden** before the text leaves the system: email addresses and phone numbers. Names,
  postal addresses and unusual phone formats are not found, and some order numbers look like phone
  numbers. The database and the search keep the original.

### The budget

A team can spend $1 a day (UTC). Before a call, its highest possible cost is reserved with one `UPDATE`
that also checks the limit, so parallel jobs cannot spend the same money. Then the real cost replaces it.
When nobody knows whether a call is billed, for example after a timeout, the reservation stays. So a team
may stop a little early.

### When something breaks

| What happens | What the system does |
|---|---|
| The AI fails or does not answer | Tries at most 3 times, after about 10 and 60 seconds, then a human takes over |
| The key is wrong or the credit is gone | A human takes over at once, because trying again cannot help |
| A team gets more than 30 tickets in a minute | The others wait. Waiting does not count as a failure |
| A worker is killed | Another one gets the job after 3 minutes. A call can then be paid twice, but the result is stored once |
| Redis is down | The webhook still accepts messages. A command that runs every minute queues them later |
| Reverb or Meilisearch is down | There are no live events, or a search returns `503`. Everything else works |
| A ticket is still `new` after an hour | A human takes over |

### The work of the agents

- **A double click sends one mail**, because a reply needs an `Idempotency-Key`. If a worker dies between
  sending the mail and noting it, the mail goes out twice.
- **The first reply has a deadline:** 1 hour for P1, 4 for P2, a day for P3 and 3 days for P4. Without a
  priority it is 4 hours. A command marks late tickets every minute, so a late reply that comes before
  its next run is not marked.
- **The search never decides who sees what.** Meilisearch returns only numbers, and the tickets are read
  from the database with the check of the team. It is a moment behind the database, and considers the
  200 best matches.
- **Live events have no text of the customer.** They can get lost or arrive in the wrong order, so a client
  should take one as a hint to read the ticket again.
- **The last change wins** when two agents change the same field at once.

## The API

The webhook is `POST /api/inbound/{team}`. It answers `202` for a new or repeated message, `401` for a bad
signature, `409` for an id that was used for another message, `413` over 256 KB and `422` for bad fields.

The other requests need an API token. A ticket of another team answers `404`, like one that does not exist.

| Request | What it does |
|---|---|
| `GET /api/tickets` | The tickets of the team. Filters: `status`, `priority`, `category`, `assigned_to`, `search`, `per_page` |
| `GET /api/tickets/{id}` | One ticket with its replies and internal notes |
| `PATCH /api/tickets/{id}` | Changes `status` (`open`, `waiting`, `resolved`), `priority` or `assigned_to` |
| `POST /api/tickets/{id}/reply` | Sends `body`, or the suggested reply when there is no `body` |
| `GET /api/usage` | Calls, tokens and cost of the AI per day, for 30 days |

`TicketCreated`, `TicketTriaged`, `TicketAssigned` and `SlaBreached` arrive live on the private channel
`teams.{id}`, for any Pusher client on port 8087 with the key `triagedesk`.

If the search index is lost, this fills it again:

```bash
docker compose exec api php artisan scout:import "App\\Models\\Ticket"
```

## AI clients (MCP)

[MCP](https://modelcontextprotocol.io) lets an AI client, such as Claude Code, use the tools of another
program. The server is at `POST /mcp`, and needs a token of its own:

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

- **No tool of this server can contact a customer**, and only a token created with `--write` can change
  anything.
- **The other tools of the client are a risk.** The text of a ticket may try to give orders to the AI
  client. It is marked as untrusted, but that is no guarantee. If the client can also browse the web, run
  commands or send mail, such a text could make it leak tickets, even with a token that only reads. Use a
  client without such tools, or approve every call.
- **Personal data is hidden** as in the triage, and the customer's address is left out. The search works on
  the original text, so a client can test whether a known address is mentioned in the tickets of its team.
- **Every call of a tool is logged**, also a refused one: who, with which token, which tool and ticket, and
  how it ended, but not the texts. A change and its entry are stored together or not at all. A request
  without a valid token, over the limit of 60 a minute, or that is not valid MCP never reaches a tool
  and is not logged.

## Tests

```bash
scripts/check.sh
```

This needs only Docker, takes two to three minutes, and is what CI runs:

- style, static analysis and known vulnerabilities
- the tests, with a real MySQL, Redis and Meilisearch
- **the whole system** on an empty database: 20 deliveries of one message at once, a real WebSocket client,
  the search, the mails and the MCP server
- **failures caused on purpose:** a worker is killed during a call, Redis stops, the AI does not answer, and
  more work arrives than the limits allow

At the end of every phase, bugs were added to the code on purpose, to see whether a check notices. The
ones that nobody noticed led to better tests.

## What was not checked

**The real AI was never called**, because that costs money. The requests follow the documentation of
Anthropic, but were tested only against fake answers. So how good the triage is, and how well the model
resists injection, is not known.

`triage:eval` can measure it. It asks the real model about [30 tickets](app/Triage/eval-tickets.json) whose
right answer is known. 8 of them try to trick the model. It prints how many were right, which attacks
worked, the misses and the cost, and stops before it could go over $1:

```bash
docker compose exec worker php artisan triage:eval
docker compose exec worker php artisan triage:eval --model=claude-sonnet-5-6
```

It needs a real key and no `ANTHROPIC_URL` in `.env`. After a change there, start the services again with the
command above. With the fake server its numbers mean nothing. It first shows the highest expected cost and
asks. 30 tickets give only a rough picture.

Claude Code connects to the MCP server, but no AI client has used its tools yet.

## In production

- A real mail provider, for incoming messages and for replies
- A login for agents and for the queue dashboard, and a way to renew the webhook secret
- Prompts and examples per team, measured with an eval of real tickets
- A cheap model first, and a better one only for the tickets where it is not sure
- Rules for how long texts are kept, and for deleting the data of a customer
- Alerts for tickets that go to a human too often, and for a budget that is nearly spent

The project was planned in [SPEC.md](SPEC.md) and built in six phases, one pull request each.

## License

[MIT](LICENSE)

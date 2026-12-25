# TriageDesk — spec

A small helpdesk backend in Laravel where incoming support messages are triaged by AI.
Each new ticket gets a category, a priority, a language, a short summary and a suggested
reply. Support agents see tickets update in real time, SLA timers flag tickets that are
running late, and an MCP server lets AI clients search and work with tickets.

The point of the project is production-grade Laravel around an unreliable component, not
the UI: queues and retries, validated structured output with a human fallback, cost limits,
prompt-injection hygiene, real-time updates, search, and tests that never call the real API.

Work phase by phase. Plan each phase before writing code, keep the code small and
readable, and ask before adding any dependency not listed here.

## Stack

- PHP 8.5, Laravel 13, served by FrankenPHP
- MySQL 8.4 LTS and Redis 8
- Queues on Redis with Laravel Horizon
- Laravel AI SDK (`laravel/ai`) with the Anthropic provider, using structured output.
  Provider, model and output limit are always set explicitly. The default model is
  `claude-haiku-5-5`, and it is a setting
- Laravel MCP (`laravel/mcp`) for the MCP server
- Laravel Reverb for WebSockets
- Laravel Scout with Meilisearch for search, with `meilisearch/meilisearch-php` 1.x
- Laravel Sanctum for API tokens
- Pest with `pestphp/pest-plugin-laravel` for tests, Larastan for static analysis, Pint for
  code style
- Docker Compose, GitHub Actions for CI

A service is added in the phase that first uses it.

## Domain

### Teams and agents

- A `Team` has many agents (`User`), and an agent belongs to one team. Every ticket belongs
  to one team.
- A team has its own webhook secret, categories, confidence threshold and daily AI budget.
- Access is enforced with policies and a private broadcast channel per team. An agent of
  team A can never read or change team B's tickets. The ticket of another team answers
  exactly like one that does not exist.
- `php artisan team:create` creates a team with its first agent, and shows the webhook secret
  and an API token once. The secret is stored encrypted, because checking a signature needs
  the original. Tokens expire after 90 days.

### Tickets

Fields: `subject`, `body`, `customer_email`, `channel` (`email` | `api`), `status`
(`new`, `triaged`, `needs_human`, `open`, `waiting`, `resolved`), `category`, `priority`
(`P1`–`P4`), `language`, `summary`, `suggested_reply`, `triage_confidence`,
`needs_human_reason`, `sla_due_at`, `sla_breached_at`, `first_replied_at`, `assigned_to`,
`external_message_id`.

Categories are a fixed list per team (for example `billing`, `bug`, `account`,
`feature_request`, `other`). No command or endpoint changes them yet. When one is added, it must
refuse names that differ only in case.

Replies, internal notes, AI usage per call and the MCP audit log have tables of their own.

Only the server sets `new` and `triaged`. An agent can move a ticket between `open`,
`waiting` and `resolved`, and from any status to one of these.

### Inbound messages

- `POST /api/inbound/{team}` is a webhook, as a mail provider would call it. It follows
  [Standard Webhooks](https://www.standardwebhooks.com): `webhook-id`, `webhook-timestamp` and
  `webhook-signature`, with HMAC-SHA256 over id, timestamp and raw body.
- The timestamp may differ from the clock by at most 5 minutes, so a recorded request cannot
  be used later. A sender signs every retry again.
- Every team has a secret of its own, so a message for one team cannot be sent to another.
- A missing, wrong or old signature returns `401`. So does a team that does not exist.
- The signature is checked first. Then a body over 256 KB returns `413` and invalid fields `422`.
- `webhook-id` is the `external_message_id`, unique per team and compared byte by byte:
  - the same message delivered twice, also at the same moment, creates one ticket and
    returns the same response, which contains only the ticket's id;
  - the same id with other content returns `409` and changes nothing.
- The endpoint stores the ticket, dispatches `TriageTicket` and returns `202 Accepted`.

### AI triage (`TriageTicket` job)

- Calls the model with a strict output schema: category, priority, language, summary,
  suggested reply, confidence (0–1).
- Only an answer that finished normally counts. A refused, cut off or empty answer is invalid.
- Validates the result: the category must be in the team's list (ignoring case), the priority
  must be `P1`–`P4`, the confidence 0–1, and the summary and reply must have sane lengths. The
  schema does not guarantee these. An invalid result is retried once with the validation
  errors in the prompt, then the ticket goes to `needs_human`.
- Confidence below the team's threshold (default 0.7) also sends the ticket to `needs_human`.
- Provider errors and timeouts retry with exponential backoff, at most 3 failures. Errors that
  a retry cannot fix (a wrong key, no credit, a rejected request) go to `needs_human` at once.
- A triage has 30 minutes. Waiting for the rate limit uses time, but not the 3 failures. A
  crashed worker counts as a failure.
- A ticket is never lost and never left in `new`. A command that runs every minute dispatches
  tickets again that are still `new` after 2 minutes, and after one hour moves them to `needs_human`.
- `ShouldBeUnique` per ticket with an expiry. The real guarantee is in the database: a result,
  or the move to `needs_human`, is stored only while the ticket is `new`. So a change by an
  agent always wins.
- One HTTP request ends before the job times out, the job before Horizon stops it, and that
  before Redis hands the job to another worker.
- Rate limited per team with a Redis limiter, 30 triages a minute by default.
- Tokens and cost are stored per call, also for invalid answers, because they are billed.
- Each team has a daily AI budget (default $1, days in UTC). Before a call its highest possible
  cost is reserved in one atomic step, and afterwards replaced by the real cost. After a
  timeout the reservation stays, because the cost is unknown. Without enough budget, new
  tickets skip AI and go to `needs_human` with a clear reason.
- Customer text is treated as data, not instructions: it is passed in a delimited block that
  it cannot close, and the system prompt says so.
- Emails and phone numbers in the subject and body are masked before the text is sent to the
  model. Names and addresses are not. The database and the search index keep the original.
- The model gets at most 20,000 characters of the body, so one message cannot cost much.
- Suggested replies are never sent automatically. An agent accepts or edits a reply;
  sending goes through the `log` mail driver.

### SLA

- The SLA is the time to the first reply. A reply or `resolved` stops it.
- Every ticket starts with 4 hours, so one without a priority can be late too. The priority
  then sets `sla_due_at`, counted from the arrival: P1 = 1 h, P2 = 4 h, P3 = 1 day,
  P4 = 3 days.
- A scheduled command runs every minute, marks breached tickets and fires `SlaBreached`, once
  per ticket.

### Real time

Reverb broadcasts `TicketCreated`, `TicketTriaged`, `TicketAssigned` and `SlaBreached` on
the team's private channel. The events contain no customer text.

### Search

Scout with Meilisearch indexes subject, body and summary, filtered by team. The index only
returns ids. The tickets are read from the database, where the team is checked again.

### MCP server

Exposed with `laravel/mcp` and authenticated with a Sanctum token of an agent, so it is
scoped to one team. Reading and writing are separate abilities of the token.

Tools:

- `search_tickets(query, status?, priority?)`
- `get_ticket(id)`
- `set_priority(id, priority, reason)`
- `add_internal_note(id, note)`

There is deliberately no tool that sends anything to a customer. Ticket text can contain
instructions for the AI client too, so it is masked, marked as untrusted, and comes without the
customer's address. The reason for a new priority is stored as an internal note. Tool arguments are validated, and every call, also a refused one, is
written to an audit log with the token's name.

## API

- `POST /api/inbound/{team}` (signed webhook)
- `GET /api/tickets` with filters (status, priority, category, assigned) and pagination
- `GET /api/tickets/{id}`
- `PATCH /api/tickets/{id}` (status, priority, assignee)
- `POST /api/tickets/{id}/reply` (accept or edit the suggested reply), with an
  `Idempotency-Key` header, so that a repeated request sends one mail
- `GET /api/usage` (AI tokens and cost per day for the team)

## Phases and acceptance criteria

Every phase ends with a check of its tests: bugs are added on purpose, and a test must fail
for each. CI runs style, static analysis and tests from the first phase on. It never calls the
real API.

### Phase 1 — foundation
- Laravel app with Docker Compose, teams, agents and tickets, Sanctum, policies, the signed
  and idempotent webhook, `GET /api/tickets/{id}`, CI. Tickets stay `new`.
- Accept: a signed request creates a ticket; the same message sent twice, also at the same
  moment, creates one ticket; the same id with other content returns 409; a bad, old or
  foreign signature returns 401; team A cannot read team B's ticket.

### Phase 2 — triage
- The agent with structured output, validation, one retry with feedback, confidence threshold,
  masking, tokens and cost per call.
- Accept, with fakes that report real token counts:
  - a valid response triages the ticket and stores the exact tokens and cost;
  - an invalid category twice ends in `needs_human`;
  - a refused and a cut off answer, faked as HTTP responses, end in `needs_human`;
  - a change by an agent during the triage is kept;
  - text that tries to give instructions stays inside its block, and an answer outside the
    rules is not stored.

### Phase 3 — reliability
- Backoff, uniqueness, rate limit, budget, recovery of stuck tickets, Horizon.
- Accept, with a real Redis and a real worker:
  - three provider timeouts end in `needs_human`;
  - waiting for the rate limit does not use up the failures;
  - parallel jobs cannot spend more than the budget, and without budget there is no AI call;
  - neither a killed worker nor a failed dispatch leaves a ticket in `new`.

### Phase 4 — work of the agents
- The rest of the API, replies, the SLA command, Reverb events, Scout indexing.
- Accept: triaging a ticket broadcasts `TicketTriaged` on the right channel only; a P1
  ticket older than 1 h fires `SlaBreached` once; search finds a ticket by a word from its
  summary, and never one of another team; a reply goes only to the log.

### Phase 5 — MCP server
- The four tools, abilities, argument validation, audit log. Internal notes are added here, because
  only `add_internal_note` writes them. `GET /api/tickets/{id}` then shows them to the agents.
- Accept, over HTTP with a real token: a client can search tickets and add a note; a token for
  team A cannot see team B's tickets; a token without the write ability cannot change
  anything; invalid arguments return a clear error; every call is in the audit log.

### Phase 6 — evals and docs
- `php artisan triage:eval`: runs 30 fixture tickets with expected category and priority, and
  some with injection attempts, against the real model. It prints accuracy, cost and the
  misses, and stops at $1. Run by hand, not in CI.
  It was never run against the real model, because there is no paid key for this project. Its
  own code is tested with fake answers.
- A faked model can only show that the prompt and the rules are right. Whether the model resists
  an injection is measured here. A wrong but valid priority cannot be detected reliably.
- README: what the project shows, a Mermaid diagram of the triage flow, how to run it,
  design decisions and trade-offs (why AI output is never trusted directly, fallback to
  humans, budget, masking, idempotent webhook), what was not measured, and what would change in
  production (a real mail provider, per-team prompts, model routing by cost).

## Out of scope

- A full agent UI (a Horizon dashboard and API calls with a REST client are enough;
  a tiny Blade page is optional).
- Real email sending and receiving.
- Billing and subscriptions.
- Fine-tuning or embeddings.

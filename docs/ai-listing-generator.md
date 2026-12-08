# AI listing generator console

`/admin/listings-generator` is the operator's side of
`php artisan listings:generate`. The command already picks a random agent and
falls through to the next one; this page is for the other job: **run one named
agent, with chosen options, and read what it printed.**

* one card per **configured and ready** agent in `config/ai-listings.php →
  agents` — a key, a model and no `enabled: false` — in config order. An agent
  the command would refuse never gets a button;
* each card shows the provider, model, endpoint, weight, temperature and JSON
  mode;
* each card has its own **listings** (1–`ai-listings.max_count`), **artwork**
  and **dry run** controls, and its own run button;
* the command the card would run is printed on the card, e.g.
  `php artisan listings:generate --count=1 --agent=groq-llama`;
* every agent that is *not* usable is named once, under the cards and the hero,
  in a call to action that links to **System settings → Environment** — the
  place the missing key belongs. When nothing is missing the hint disappears;
  when nothing is ready the page says so and points at the same place.

The page replaced nothing: the nightly/CLI workflow is unchanged, and every
button dispatches the same command.

## The command a card sends

| Card control | Option | Meaning |
| --- | --- | --- |
| Listings `1…max_count` | `--count=N` | How many listings to ask for (clamped by `ai-listings.max_count`, default 3). |
| Artwork → *Download* | *(nothing)* | Fetch icons/screenshots to `ai-listings.disk`. |
| Artwork → *Download & require* | `--require-images` | A failed download counts as an agent failure, so the pool falls through. |
| Artwork → *Keep remote URLs* | `--no-images` | Keep the agent's own image URLs; nothing is downloaded. |
| Dry run | `--dry-run` | Print the listings and save nothing (also skips artwork). |
| *(always)* | `--agent=<name>` | Only that agent is tried — no fallback to another provider. |

`--require-images` is OR'd with `ai-listings.require_images`, so a deployment
that sets `AI_LISTINGS_REQUIRE_IMAGES=true` requires artwork on every run
regardless of the card's choice. The preflight strip says so.

## Refusals happen on the page, not in the job

`POST …/listings-generator/run` answers `422` before anything is queued when:

* no published review-question template version exists (the command would fail
  immediately — the page disables every button and links to the templates
  console);
* the agent is not in `config/ai-listings.php` any more;
* the agent has no API key, no model, or is disabled (`enabled: false`) — the
  same three rules `AgentPool::candidates()` applies, so the page can never
  offer a button the command would skip. Such an agent has no card at all; the
  configure hint names it and the variable to set;
* `count` is outside `1…max_count`.

`409` is returned when that agent already has a `queued` or `running` run: two
presses would pay for the same listing twice.

## Why the work is queued

One listing costs a model call (`ai-listings.timeout`, 180s by default) plus up
to four artwork downloads. That outlives any gateway or browser, so the request
only records the run and dispatches `GenerateAppListingsJob`; the page polls
`GET …/listings-generator/runs` every three seconds until nothing is left
queued or running.

Consequences an operator must know:

* **A queue worker must be running** (`php artisan queue:work`). Without one the
  run sits on *Queued* forever and the page says so.
* `QUEUE_CONNECTION=sync` (local/tests) runs the command inside the request; the
  output appears when the response returns.
* The job has `tries = 1` (a retry would be a second paid generation),
  `timeout = 900` and `failOnTimeout`, so a killed worker leaves the run
  `failed` instead of lying *Generating*.

## Runs and output

Every press is a row in `listing_generation_runs`:

`admin_id`, `agent`, `count`, `download_images`, `require_images`, `dry_run`,
`status` (`queued → running → succeeded|failed`), `exit_code`, `output`
(the command's whole console output), `message` (its last line), `started_at`,
`finished_at`.

The table shows the last 15 runs with the agent, the request, the status, the
exact command, who pressed it and the duration. Expanding a row shows the full
console output — the agent lines, the generated-listing table and the
`Saved N app listing(s)…` summary — so a bad key or a truncated JSON reply is
readable without shelling into the server.

The press is audited as `listing_generation.queued` against the run, with the
agent, the count and the command line in `after_values` (API keys are never
part of it).

## Access

Area `listings-generator` in `config/admin_permissions.php` (group
*Configuration*, roles `developer`, `super_admin`, `admin`). It spends provider
credit and writes catalog rows, so it is not part of the content team's areas.
The page has no sidebar entry: the dashboard carries the shortcut at the top of
the page, next to *Platform operations*, and it is shown only to roles with the
`listings-generator` area.

## Config knobs it reads

| Key | Effect on the page |
| --- | --- |
| `ai-listings.agents` | One card per *ready* entry; the rest are named in the configure hint. |
| `ai-listings.max_count` | The cap in the listings select (`1…max_count`). The select defaults to **1**: a button press buys one listing unless the operator asks for more. |
| `ai-listings.require_images` | Shown in the preflight strip and on each card's artwork choice. |
| `ai-listings.disk`, `ai-listings.timeout` | Preflight facts. |
| `queue.default` | Whether the page says "queued, needs a worker" or "runs inline". |

## Tests

`tests/Feature/AppListingGeneratorConsoleTest.php` covers: every configured
agent listed with its controls and readiness reason; the template/app agent
refusals; the exact option array and command line per artwork mode; the
duplicate-run guard; the recorded output/exit code/headline; a thrown error
being recorded; a finished run not running twice; the polling payload; and the
role gate.

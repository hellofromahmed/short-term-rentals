# Development

For working on the app itself. To run it, see the [README](../README.md).

## Agent tooling

[Laravel Boost](https://laravel.com/docs/boost) provides the guidelines in `CLAUDE.md` and an MCP server (`.mcp.json`). The server runs inside Sail, so start it with `vendor/bin/sail up -d` first.

The guidelines block in `CLAUDE.md` is generated. Do not edit it: change the files in `.ai/guidelines/`, regenerate, and commit the result.

```bash
vendor/bin/sail artisan boost:update --no-discover
```

`config/boost.php` turns these off for every machine, whatever `.env` says:

- project rules and the `record-rule` tool
- the `tinker` and `browser-logs` tools
- the browser logs watcher
- the generated test-enforcement guideline
- the `infer-conventions` skill
- custom executable paths

Use only fake data locally, because Boost's database and log tools put rows and logs into agent context.

## Checks

The everyday commands are in the [README](../README.md#checks).

## Tests on MySQL

Tests use in-memory SQLite, whatever `DB_*` variables your shell exports. Only `TEST_DB_CONNECTION=mysql` runs them on MySQL. `EXPECTED_DB_DRIVER=mysql` tells `DatabaseDriverTest` that MySQL is expected, so a MySQL run needs both. For a run on the host, set both on the command itself (do not put them in `.env`, and do not `export` them, or later test runs in that shell also use MySQL). The host needs a MySQL it can reach: the one in Sail publishes no port, so use the Sail command below for that one, or set `DB_HOST` (and the port and credentials if needed) to another server:

```bash
TEST_DB_CONNECTION=mysql EXPECTED_DB_DRIVER=mysql php artisan test
```

Sail does not forward your shell's variables, so `vendor/bin/sail test` stays on SQLite. In Sail, pass both to the container:

```bash
vendor/bin/sail exec -u sail -e TEST_DB_CONNECTION=mysql -e EXPECTED_DB_DRIVER=mysql laravel.test php artisan test
```

A MySQL run erases the database it uses: `testing`, or `TEST_DB_DATABASE`, never `DB_DATABASE`. Host, port and credentials still come from `DB_*`. The database must already exist and the `DB_USERNAME` user needs access to it.

Sail creates `testing` and gives that user access when it first creates the MySQL volume. If your volume is older, run these two commands once. They keep your data:

```bash
vendor/bin/sail up -d
vendor/bin/sail exec mysql bash /docker-entrypoint-initdb.d/10-create-testing-database.sh
```

GitHub Actions runs the tests, PHPCS, Pint and `composer audit --locked` on pull requests and pushes to `develop` and `trunk`. An advisory published for a locked package fails the audit check, even on a change that touches no dependency.

## Delivery process

Work is tracked on the [delivery board](https://github.com/users/hellofromahmed/projects/2) and run by [Claude Code](https://claude.com/claude-code) agents from `.claude/`.

### Commands

| Command | What it does |
|---|---|
| `/create-issue <idea>` | Creates a GitHub issue in Needs Grooming |
| `/orchestrate <issue number>` | Takes one issue from grooming to Done |
| `/release <version>` | Opens the release PR; after it is merged, publishes the release |

The commands need the GitHub CLI (`gh`) signed in with the `repo` and `project` scopes.

### Board

The orchestrator first decides the issue's size. **S** (a few files, obvious approach, easy to revert) gets a short grooming note and code review only, with no architect, challenger, test plan or QA. **M or larger** goes through every step below. A change that handles feeds, secrets or the API also gets a security review, whatever its size. When unsure, it is M.

Every new issue lands in **Needs Grooming**, however it was created. After that the orchestrator moves it, and comments on the issue at each move.

| Column | What happens |
|---|---|
| Needs Grooming | Waiting |
| Grooming In Progress | The architect proposes an approach, the developer checks effort, the challenger pushes back until it approves. Security joins for feeds, secrets or the API |
| Todo | Approach, acceptance criteria and effort are posted on the issue |
| In Progress | The developer branches from `develop` and opens a draft PR. QA posts the test plan on the issue meanwhile |
| Ready for Review | PR open and CI green |
| Review In Progress | The code reviewer (and security) post a verdict on the PR. Changes requested goes back to In Progress |
| Ready for QA | Review approved |
| QA In Progress | QA runs the test plan and posts results on the PR. Rejected goes back to In Progress, then through review again |
| QA Done | PR marked ready. Follow-up issues are opened from review and QA comments. **The orchestrator waits for the owner to check and approve the merge** |
| Done | Merged into `develop` and the issue closed |

Approve the merge by replying in the Claude Code chat. Claude Code also asks for permission before running `gh pr merge` (`.claude/settings.json`).

After three failed rounds in any loop, the orchestrator stops and asks the owner.

### Team

Product manager, solution architect, challenger, Laravel developer, DevOps engineer, code reviewer, security analyst, QA engineer and docs engineer. Each is defined in `.claude/agents/`.

### Branches and releases

- `feature/<issue>-<slug>` is cut from `develop` and squash-merged back.
- `trunk` holds releases. Only the owner merges into it.

1. `/release` opens a PR from `develop` into `trunk`.
2. The owner merges it with a merge commit.
3. `/release` again: the docs engineer writes the user-facing changelog and the developer publishes the GitHub release with it.

A review approval is a PR comment ending in `Verdict: APPROVED`, because GitHub does not let an account approve its own PR.

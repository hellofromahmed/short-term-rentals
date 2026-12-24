# Short-term rentals calendar sync

A host who lists one property on several sites can get double-booked. This app imports the iCal feeds, detects overlapping bookings and sends an email. It is built with Laravel and queues. See [PLAN.md](PLAN.md) for the scope.

**Status:** project setup. The features above are not built yet.

## Run it locally

Requires PHP 8.4.1+, Composer and Node.js.

```bash
composer setup   # dependencies, .env, app key, migrations, assets
composer dev     # local development server and workers
```

## Checks

```bash
composer test            # PHPUnit
vendor/bin/phpcs         # PSR-12 (phpcs.xml)
vendor/bin/pint --test   # Laravel code style; drop --test to fix
```

GitHub Actions runs all three on pull requests and pushes to `develop` and `trunk`.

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
| QA Done | PR marked ready. Follow-up issues are opened from review and QA comments |
| Done | Merged into `develop` and the issue closed |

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

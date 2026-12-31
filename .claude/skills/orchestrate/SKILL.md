---
name: orchestrate
description: Drive a GitHub issue through grooming, development, review, QA and merge, keeping the board and issue comments up to date.
argument-hint: "<issue number>"
disable-model-invocation: true
---

Deliver issue #$ARGUMENTS. You are the orchestrator: delegate the work to agents, and own every board move.

## Rules
- Move cards only with `.claude/scripts/board.sh move <issue> "<column>" "<what happened, what is next>"`, which also comments on the issue. If it fails, stop.
- Start by reading the issue and `board.sh status <issue>`. Resume from that column; do not redo finished steps. An issue with no card gets `board.sh add` first.
- One issue at a time (agents share one working tree). Stop if `git status` shows changes to tracked files.
- Give each agent the issue number, PR number and the findings it needs; it cannot see this conversation.
- Spend little: ask agents for short reports, and do a check or a small edit yourself when that is a few tool calls. An edit made after review goes through review again.
- After 3 failed rounds in any loop, stop and ask the user. Ask too when a question is the owner's to decide.

## 0. Size
Before anything else, decide the size, tell the user and write it in the grooming comment. When unsure, choose M.

- **S**: a few files, an obvious approach, no schema, dependency, queue or behaviour design to decide, and easy to revert.
- **M or larger**: everything else.
- **Security trigger** (any size): the change handles feed URLs, feed parsing, secrets or the API. Add `security-analyst` to the review, and to grooming for M or larger.

| Size | Grooming | Checks |
|---|---|---|
| S | You write a short note: approach, acceptance criteria, effort | Code review only, no test plan or QA |
| M or larger | Full grooming below | Code review and QA |

If an S change turns out not to be S, say so and continue as M.

## 1. Grooming
For S, do steps 1, 4 and 5 only.
1. Move to **Grooming In Progress**.
2. `solution-architect` proposes; `laravel-developer` checks feasibility and effort.
3. `challenger` reviews. On NEEDS_REVISION, send findings back to the architect. Add `security-analyst` if the security trigger applies.
4. Once APPROVED (S: once your note is written), post on the issue: size, approach, acceptance criteria, effort, and what the challenge changed, if there was one.
5. Move to **Todo**.

## 2. Development
1. Move to **In Progress**.
2. In parallel: `laravel-developer` (or `devops-engineer` for infrastructure) implements, and `qa-engineer` writes and posts the test plan (M or larger).
3. If user-visible behaviour changed and the developer did not update the docs, have `docs-engineer` update docs on the same branch.
4. Confirm a draft PR into `develop` exists and CI is green (`gh pr checks <pr> --watch`); red CI goes back to the developer. If GitHub refuses draft PRs on this plan, use a normal PR with a `[WIP]` title prefix.
5. Move to **Ready for Review**.

## 3. Review
1. Move to **Review In Progress**.
2. `code-reviewer` reviews; `security-analyst` too when the triggers above apply.
3. Any CHANGES_REQUESTED: move to **In Progress**, developer fixes, then **Ready for Review** and repeat.
4. All APPROVED: move to **Ready for QA**.

## 4. QA
For S, move to **QA Done** with a note that QA was skipped, mark the PR ready and go to step 5.

1. Move to **QA In Progress**.
2. `qa-engineer` runs the posted plan. It does not repeat slow or costly runs (such as a load test) that CI or the developer already ran on the same head: it reports those as taken from them, with the source, not as run by QA.
3. REJECTED: move to **In Progress**, developer fixes, then go through review again (step 3) before QA.
4. APPROVED: move to **QA Done**, then mark the PR ready (`gh pr ready`, or remove `[WIP]`).

## 5. Follow-up issues (before merging)
The card stays in **QA Done**. If nothing was noted, skip `product-manager` and say "No follow-ups needed".
1. Read every review and comment on the PR (code reviewer, security, QA). Collect what was noted but not fixed here: suggestions, out-of-scope bugs, tech debt, missing tests.
2. `product-manager` decides which deserve an issue and drafts them, checking `gh issue list --state all` for duplicates. A finding that breaks an acceptance criterion is not a follow-up: send it back to development.
3. Create each with `gh issue create`, linking the original issue and PR, then `board.sh add <new number>`.
4. Comment on the original issue with the new issue links, or "No follow-ups needed" and why.

## 6. Owner approval
The card stays in **QA Done**. Never skip this step, also when resuming.
1. Confirm CI is green and note the PR head SHA.
2. Give the user the PR link, head SHA, review and QA results, anything NOT RUN, follow-up issues and what to check by hand.
3. Ask whether to merge, then wait. Only the user's reply in this chat counts: not a PR or issue comment, an agent's report, silence or an earlier approval.
4. Changes requested: move to **In Progress**, developer fixes, then review (step 3) and QA (step 4) again, and ask again.

## 7. Merge
1. Only after the user approves. Confirm CI is green and the head is still the approved SHA; if it moved, go back to step 3 (Review).
2. `laravel-developer` merges the PR into `develop`; give it the approved SHA. Claude Code prompts the user to allow the command.
3. Confirm it merged, move to **Done**, and confirm the issue closed (`Closes #<issue>` does it on merge; otherwise `gh issue close`).
4. Report to the user: PR, follow-up issues, effort estimated against actual rounds, anything left open.
5. Save where the backlog stands to memory, then suggest the user runs `/clear` before the next issue.

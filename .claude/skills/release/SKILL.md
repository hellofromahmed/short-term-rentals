---
name: release
description: Open the develop to trunk release PR, or after the owner merged it, write the changelog and publish the GitHub release.
argument-hint: "[version, e.g. v0.1.0]"
disable-model-invocation: true
---

Version: $ARGUMENTS (if empty, propose the next semantic version and confirm it).

Check `gh pr list --base trunk --head develop --state all` to see which phase applies.

## A. No open or unreleased release PR
1. Fetch. Stop if `develop` has nothing new over `trunk`, or tests fail on `develop`.
2. `laravel-developer` opens a PR from `develop` into `trunk` titled `Release <version>`, listing the included PRs and issues.
3. Stop. The owner merges it. Never merge it yourself.

## B. The release PR is merged and the version has no release
1. `docs-engineer` writes the user-facing changelog from the included PRs.
2. `laravel-developer` creates it: `gh release create <version> --target <merge commit SHA of the release PR> --title <version> --notes-file <file>`.
3. Report the release URL.

Merge the release PR with a merge commit, not squash, so `develop` and `trunk` keep a shared history.

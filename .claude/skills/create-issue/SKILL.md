---
name: create-issue
description: Create a well-formed GitHub issue and put it on the board in Needs Grooming.
argument-hint: "[rough idea or bug description]"
disable-model-invocation: true
---

Input: $ARGUMENTS

1. If the input is too thin to state a problem and a testable outcome, ask the user up to 3 questions.
2. Have the `product-manager` agent draft a title and body: **Problem**, **Proposed outcome**, **Acceptance criteria** (checkboxes), **Out of scope**. Bugs also get steps, expected and actual.
3. Check for duplicates: `gh issue list --state all --search "<keywords>"`.
4. Never include real feed URLs or secrets.
5. Create it with `gh issue create --title ... --body-file ...` and a `bug`, `enhancement` or `documentation` label.
6. Every new issue starts in **Needs Grooming**. The board adds issues automatically; still run `.claude/scripts/board.sh add <number>`, which confirms it and comments on the issue. Report the issue URL.

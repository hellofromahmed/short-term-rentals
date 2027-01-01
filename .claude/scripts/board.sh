#!/usr/bin/env bash
# Usage: board.sh add <issue>                        add to board as Needs Grooming
#        board.sh move <issue> "<column>" "<note>"   move the card and comment on the issue
#        board.sh status <issue>                     print the current column
set -euo pipefail

OWNER=hellofromahmed
REPO=hellofromahmed/short-term-rentals
PROJECT=2

cmd=${1:?command}
issue=${2:?issue number}

# Single-purpose queries: listing the whole board with `gh project` costs about 100
# points of the hourly GraphQL limit per call.
card() {
  gh api graphql -F owner="$OWNER" -F name="${REPO#*/}" -F number="$issue" -f query='
    query($owner: String!, $name: String!, $number: Int!) {
      repository(owner: $owner, name: $name) { issue(number: $number) {
        id
        projectItems(first: 20) { nodes {
          id
          project { number owner { ... on User { login } ... on Organization { login } } }
          fieldValueByName(name: "Status") { ... on ProjectV2ItemFieldSingleSelectValue { name } }
        } }
      } }
    }' --jq ".data.repository.issue as \$i
      | ([\$i.projectItems.nodes[] | select(.project.number == $PROJECT and .project.owner.login == \"$OWNER\")][0]) as \$c
      | [\$i.id, \$c.id // \"-\", \$c.fieldValueByName.name // \"\"] | @tsv"
}

set_status() {
  local info content item meta project field option
  info=$(card)
  IFS=$'\t' read -r content item _ <<<"$info"

  meta=$(gh api graphql -F owner="$OWNER" -F number="$PROJECT" -f query='
    query($owner: String!, $number: Int!) {
      repositoryOwner(login: $owner) { ... on ProjectV2Owner { projectV2(number: $number) {
        id
        field(name: "Status") { ... on ProjectV2SingleSelectField { id options { id name } } }
      } } }
    }' --jq ".data.repositoryOwner.projectV2
      | [.id, .field.id, (.field.options[] | select(.name == \"$1\") | .id)] | @tsv")
  IFS=$'\t' read -r project field option <<<"$meta"
  [ -n "$option" ] || { echo "Unknown column: $1" >&2; exit 1; }

  if [ "$item" = "-" ]; then
    item=$(gh api graphql -F project="$project" -F content="$content" -f query='
      mutation($project: ID!, $content: ID!) {
        addProjectV2ItemById(input: {projectId: $project, contentId: $content}) { item { id } }
      }' --jq .data.addProjectV2ItemById.item.id)
  fi
  gh project item-edit --id "$item" --project-id "$project" --field-id "$field" --single-select-option-id "$option" >/dev/null
}

case $cmd in
  add)
    set_status "Needs Grooming"
    gh issue comment "$issue" -R "$REPO" --body "**Board:** added to **Needs Grooming**." >/dev/null
    ;;
  move)
    set_status "${3:?column}"
    gh issue comment "$issue" -R "$REPO" --body "**Board:** moved to **$3**. ${4:?note}" >/dev/null
    ;;
  status)
    info=$(card)
    cut -f3 <<<"$info"
    ;;
  *) echo "Unknown command: $cmd" >&2; exit 1 ;;
esac

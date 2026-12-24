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
url="https://github.com/$REPO/issues/$issue"

item_id() {
  gh project item-list "$PROJECT" --owner "$OWNER" --limit 500 --format json \
    --jq ".items[] | select(.content.url == \"$url\") | .id"
}

set_status() {
  local item project field option
  item=$(item_id)
  [ -n "$item" ] || item=$(gh project item-add "$PROJECT" --owner "$OWNER" --url "$url" --format json --jq .id)
  project=$(gh project view "$PROJECT" --owner "$OWNER" --format json --jq .id)
  field=$(gh project field-list "$PROJECT" --owner "$OWNER" --format json --jq '.fields[] | select(.name == "Status") | .id')
  option=$(gh project field-list "$PROJECT" --owner "$OWNER" --format json \
    --jq ".fields[] | select(.name == \"Status\") | .options[] | select(.name == \"$1\") | .id")
  [ -n "$option" ] || { echo "Unknown column: $1" >&2; exit 1; }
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
    gh project item-list "$PROJECT" --owner "$OWNER" --limit 500 --format json \
      --jq ".items[] | select(.content.url == \"$url\") | .status"
    ;;
  *) echo "Unknown command: $cmd" >&2; exit 1 ;;
esac

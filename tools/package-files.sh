#!/usr/bin/env bash
# Run from the repository root. Build from a pinned commit, audit the tracked worktree.
# One relative path per line. Patterns match root-relative paths or directory prefixes.
set -euo pipefail

case "${1:?expected worktree or commit}" in
	worktree)
		tracked="$(git -c core.quotePath=false ls-files)" || tracked=""
		rules="$(cat .distignore)" ;;
	*)
		tracked="$(git -c core.quotePath=false ls-tree -r --name-only "$1")"
		rules="$(git show "${1}:.distignore")" ;;
esac
[ -n "$tracked" ] || { echo "[ERROR] no tracked files, the shipped set is unknown" >&2; exit 1; }

patterns=()
while IFS= read -r pattern; do
	case "$pattern" in ''|'#'*) continue ;; esac
	patterns+=( "$pattern" )
done <<< "$rules"
[ "${#patterns[@]}" -gt 0 ] || { echo "[ERROR] .distignore has no rules" >&2; exit 1; }

count=0
while IFS= read -r path; do
	# Git quotes control characters. Refuse them instead of emitting a different filename.
	case "$path" in '"'*|'') echo "[ERROR] unsupported package path" >&2; exit 1 ;; esac
	for pattern in "${patterns[@]}"; do
		case "$path" in $pattern|$pattern/*) continue 2 ;; esac
	done
	printf '%s\n' "$path"
	count=$((count + 1))
done <<< "$tracked"
[ "$count" -gt 0 ] || { echo "[ERROR] empty package manifest" >&2; exit 1; }

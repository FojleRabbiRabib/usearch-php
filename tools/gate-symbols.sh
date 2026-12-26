#!/usr/bin/env bash
# tools/gate-symbols.sh — assert the shared object hides everything but get_module.
#
# Copyright 2026 Fojle Rabbi (Rabib)
# SPDX-License-Identifier: Apache-2.0
#
# The vendored USearch core, NumKong, StringZilla, and the C++ runtime all link
# into usearch.so. None of their symbols may be visible to the host process: a
# second extension linking a different copy would otherwise bind to ours.
#
# Usage: tools/gate-symbols.sh [path/to/usearch.so]
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MODULE="${1:-$ROOT/modules/usearch.so}"

if [ ! -f "$MODULE" ]; then
	echo "FAIL: $MODULE not found; build first" >&2
	exit 1
fi

if [ "$(uname -s)" != "Linux" ]; then
	echo "SKIP: symbol gate is ELF-specific; run on Linux" >&2
	exit 0
fi

# 1. Exactly one exported dynamic symbol: get_module.
EXPORTED="$(nm -D --defined-only "$MODULE" | awk '{print $3}' | grep -v '^$' || true)"
COUNT="$(printf '%s\n' "$EXPORTED" | grep -c . || true)"
if [ "$COUNT" != "1" ] || [ "$EXPORTED" != "get_module" ]; then
	echo "FAIL: expected exactly one exported symbol (get_module), got $COUNT:" >&2
	printf '%s\n' "$EXPORTED" >&2
	exit 1
fi

# 2. No vendored C++ symbol leaked into the undefined set in a way that would
#    bind to a system copy at load time (upstream API symbols are defined in the
#    module, never undefined; tools/gate-linkage.sh covers the C++ runtime).
if nm -D --undefined-only "$MODULE" | grep -qE ' (usearch_|nk_|sz_)'; then
	echo "FAIL: vendored symbols are undefined, not statically linked:" >&2
	nm -D --undefined-only "$MODULE" | grep -E ' (usearch_|nk_|sz_)' >&2
	exit 1
fi

# 3. Every entry point the pinned C header declares is renamed and re-published through a guarded
#    wrapper in the bridge. A name the pin adds and the bridge misses would be defined unguarded.
HEADER=""
for candidate in "$ROOT"/vendor-src/USearch-*/c/usearch.h; do
	[ -f "$candidate" ] && HEADER="$candidate"
done
if [ -z "$HEADER" ]; then
	echo "FAIL: pinned usearch.h not found under vendor-src; run tools/fetch-usearch.sh" >&2
	exit 1
fi
DECLARED="$(grep 'USEARCH_EXPORT' "$HEADER" | grep -v 'typedef' | grep -oE 'usearch_[a-z0-9_]+ *\(' | tr -d ' (' | sort -u)"
RENAMED="$(grep -oE '^[[:space:]]*#define usearch_[a-z0-9_]+ usearch_core_' "$ROOT/usearch_bridge.cpp" | grep -oE 'usearch_[a-z0-9_]+ ' | tr -d ' ' | sort -u)"
RESTORED="$(grep -oE '^[[:space:]]*#undef usearch_[a-z0-9_]+' "$ROOT/usearch_bridge.cpp" | grep -oE 'usearch_[a-z0-9_]+' | sort -u)"
if [ -z "$DECLARED" ] || [ "$DECLARED" != "$RENAMED" ] || [ "$DECLARED" != "$RESTORED" ]; then
	echo "FAIL: the bridge rename list differs from the entry points in $HEADER:" >&2
	diff <(printf '%s\n' "$DECLARED") <(printf '%s\n' "$RENAMED") >&2 || true
	diff <(printf '%s\n' "$DECLARED") <(printf '%s\n' "$RESTORED") >&2 || true
	exit 1
fi

echo "PASS: exactly one exported symbol (get_module); vendored core statically resolved; all $(printf '%s\n' "$DECLARED" | grep -c .) core entry points guarded"

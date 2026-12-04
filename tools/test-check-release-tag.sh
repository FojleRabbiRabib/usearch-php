#!/usr/bin/env bash
# tools/test-check-release-tag.sh — unit test for tools/check-release-tag.sh.
#
# Copyright 2026 Fojle Rabbi (Rabib)
# SPDX-License-Identifier: Apache-2.0
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CHECK="$ROOT/tools/check-release-tag.sh"

failures=0
expect() { # expected-exit expected-stdout label tag version
	local want="$1" want_out="$2" label="$3" got=0 out
	out="$("$CHECK" "$4" "$5" 2>/dev/null)" || got=$?
	if [ "$got" -eq "$want" ] && [ "$out" = "$want_out" ]; then
		printf '  %-58s PASS\n' "$label"
	else
		printf '  %-58s FAIL (exit %s, wanted %s, output %q)\n' "$label" "$got" "$want" "$out"
		failures=$((failures + 1))
	fi
}

nl=$'\n'
expect 0 "base=0.3.0${nl}prerelease=false" "a release tag equal to the header passes" v0.3.0 0.3.0
expect 0 "base=0.3.0-rc.1${nl}prerelease=true" "a release candidate equal to the header passes" v0.3.0-rc.1 0.3.0-rc.1
expect 0 "base=0.3.0${nl}prerelease=true" "a rehearsal tag uses the header version, as a prerelease" vrehearsal.1 0.3.0
expect 0 "base=0.3.0${nl}prerelease=true" "a multi-digit rehearsal number passes" vrehearsal.12 0.3.0
expect 1 "" "rehearsal with an empty header version fails" vrehearsal.1 ""
expect 1 "" "rehearsal with an invalid header suffix fails" vrehearsal.1 0.3.0-beta.1
expect 1 "" "rehearsal with a leading-zero header version fails" vrehearsal.1 01.3.0
expect 1 "" "a release tag that differs from the header fails" v0.3.1 0.3.0
expect 1 "" "a candidate tag against a plain header fails" v0.3.0-rc.1 0.3.0
expect 1 "" "a tag without the v prefix fails" 0.3.0 0.3.0
expect 1 "" "a version number with a leading zero fails" v01.3.0 1.3.0
expect 1 "" "a Composer-valid pre-release suffix fails" v0.3.0-beta.1 0.3.0-beta.1
expect 1 "" "rehearsal number zero fails" vrehearsal.0 0.3.0
expect 1 "" "rehearsal number with a leading zero fails" vrehearsal.01 0.3.0
expect 1 "" "rehearsal without a number fails" vrehearsal 0.3.0
expect 1 "" "rehearsal with a suffix fails" vrehearsal.1-rc.1 0.3.0
expect 1 "" "an empty tag fails" "" 0.3.0

got=0
"$CHECK" >/dev/null 2>&1 || got=$?
if [ "$got" -eq 2 ]; then
	printf '  %-58s PASS\n' "no arguments is a usage error"
else
	printf '  %-58s FAIL (exit %s, wanted 2)\n' "no arguments is a usage error" "$got"
	failures=$((failures + 1))
fi

if [ "$failures" -ne 0 ]; then
	echo "RELEASE TAG TEST FAILED ($failures)" >&2
	exit 1
fi
echo "RELEASE TAG TEST PASSED"

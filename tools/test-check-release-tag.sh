#!/usr/bin/env bash
# tools/test-check-release-tag.sh — unit test for tools/check-release-tag.sh.
#
# Copyright 2026 Fojle Rabbi (Rabib)
# SPDX-License-Identifier: Apache-2.0
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CHECK="$ROOT/tools/check-release-tag.sh"

failures=0
expect() { # expected-exit expected-stdout label tag version existing-tags
	local want="$1" want_out="$2" label="$3" got=0 out
	out="$("$CHECK" "$4" "$5" "$6" 2>/dev/null)" || got=$?
	if [ "$got" -eq "$want" ] && [ "$out" = "$want_out" ]; then
		printf '  %-66s PASS\n' "$label"
	else
		printf '  %-66s FAIL (exit %s, wanted %s, output %q)\n' "$label" "$got" "$want" "$out"
		failures=$((failures + 1))
	fi
}
# A repository whose only tag is the pushed one.
expect_alone() { expect "$1" "$2" "$3" "$4" "$5" "$4"; }

nl=$'\n'
expect_alone 0 "base=0.3.0${nl}prerelease=false" "a release tag equal to the header passes" v0.3.0 0.3.0
expect_alone 0 "base=0.3.0-rc.1${nl}prerelease=true" "a release candidate equal to the header passes" v0.3.0-rc.1 0.3.0-rc.1
expect_alone 0 "base=0.3.0${nl}prerelease=true" "a rehearsal tag uses the header version, as a prerelease" vrehearsal.1 0.3.0
expect_alone 0 "base=0.3.0${nl}prerelease=true" "a multi-digit rehearsal number passes" vrehearsal.12 0.3.0
expect_alone 1 "" "rehearsal with an empty header version fails" vrehearsal.1 ""
expect_alone 1 "" "rehearsal with an invalid header suffix fails" vrehearsal.1 0.3.0-beta.1
expect_alone 1 "" "rehearsal with a leading-zero header version fails" vrehearsal.1 01.3.0
expect_alone 1 "" "a release tag that differs from the header fails" v0.3.1 0.3.0
expect_alone 1 "" "a candidate tag against a plain header fails" v0.3.0-rc.1 0.3.0
expect_alone 1 "" "a tag without the v prefix fails" 0.3.0 0.3.0
expect_alone 1 "" "a version number with a leading zero fails" v01.3.0 1.3.0
expect_alone 1 "" "a Composer-valid pre-release suffix fails" v0.3.0-beta.1 0.3.0-beta.1
expect_alone 1 "" "rehearsal number zero fails" vrehearsal.0 0.3.0
expect_alone 1 "" "rehearsal number with a leading zero fails" vrehearsal.01 0.3.0
expect_alone 1 "" "rehearsal without a number fails" vrehearsal 0.3.0
expect_alone 1 "" "rehearsal with a suffix fails" vrehearsal.1-rc.1 0.3.0
expect_alone 1 "" "an empty tag fails" "" 0.3.0

# A rehearsal runs only before its release.
expect 1 "" "a rehearsal after its stable tag exists fails" vrehearsal.1 0.3.0 "v0.2.0${nl}v0.3.0${nl}vrehearsal.1"
expect 1 "" "a rehearsal after the stable tag, listed first, fails" vrehearsal.2 0.3.0 "v0.3.0${nl}vrehearsal.2"
expect 1 "" "a rehearsal after its release candidate tag exists fails" vrehearsal.1 0.3.0-rc.1 "v0.3.0-rc.1${nl}vrehearsal.1"
expect 0 "base=0.3.0${nl}prerelease=true" "a rehearsal beside only an older stable tag passes" vrehearsal.1 0.3.0 "v0.1.0${nl}v0.2.0${nl}vrehearsal.1"
expect 0 "base=0.3.0${nl}prerelease=true" "a second rehearsal beside the first passes" vrehearsal.2 0.3.0 "vrehearsal.1${nl}vrehearsal.2"
expect 0 "base=0.3.0${nl}prerelease=true" "tags that only look like the stable tag do not block it" vrehearsal.1 0.3.0 "v0.3.0-rc.1${nl}v0.3.00${nl}xv0.3.0${nl}v0.3.0.1${nl}vrehearsal.1"
expect 0 "base=0.3.0${nl}prerelease=true" "the dots of the stable tag are literal, not wildcards" vrehearsal.1 0.3.0 "v0x3x0${nl}vrehearsal.1"
expect 0 "base=0.3.0${nl}prerelease=false" "a stable tag beside a rehearsal and older tags passes" v0.3.0 0.3.0 "v0.2.0${nl}v0.3.0${nl}vrehearsal.1"

# A checkout that holds no tags must not pass.
expect 1 "" "a rehearsal missing from the tag list fails" vrehearsal.1 0.3.0 ""
expect 1 "" "a rehearsal missing from a non-empty tag list fails" vrehearsal.1 0.3.0 "v0.2.0"
expect 1 "" "a release missing from the tag list fails" v0.3.0 0.3.0 "v0.2.0"
expect 1 "" "a release missing from an empty tag list fails" v0.3.0 0.3.0 ""

got=0
"$CHECK" >/dev/null 2>&1 || got=$?
if [ "$got" -eq 2 ]; then
	printf '  %-66s PASS\n' "no arguments is a usage error"
else
	printf '  %-66s FAIL (exit %s, wanted 2)\n' "no arguments is a usage error" "$got"
	failures=$((failures + 1))
fi

got=0
"$CHECK" v0.3.0 0.3.0 >/dev/null 2>&1 || got=$?
if [ "$got" -eq 2 ]; then
	printf '  %-66s PASS\n' "two arguments, without the tag list, is a usage error"
else
	printf '  %-66s FAIL (exit %s, wanted 2)\n' "two arguments, without the tag list, is a usage error" "$got"
	failures=$((failures + 1))
fi

if [ "$failures" -ne 0 ]; then
	echo "RELEASE TAG TEST FAILED ($failures)" >&2
	exit 1
fi
echo "RELEASE TAG TEST PASSED"

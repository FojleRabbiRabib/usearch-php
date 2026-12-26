#!/usr/bin/env bash
# tools/check-release-tag.sh — classify a release tag and print what the release jobs need.
#
# Copyright 2026 Fojle Rabbi (Rabib)
# SPDX-License-Identifier: Apache-2.0
#
# Accepted shapes:
#   vX.Y.Z        a release; X.Y.Z must equal the extension version
#   vX.Y.Z-rc.N   a release candidate; the whole version must equal the extension version
#   vrehearsal.N  a rehearsal of the release jobs. Composer cannot parse the name as a
#                 version, so Packagist skips the tag and never lists it. The name carries
#                 no version, so the extension version stands in as the base, and the
#                 release is always a prerelease so it never becomes GitHub's "Latest". It
#                 builds packages under the extension version, so it is refused once the
#                 release tag v<extension-version> exists: a rehearsal runs only before its
#                 release, never beside it.
#
# <existing-tags> is the newline-separated list of the repository's tags. It must contain the
# pushed tag, so a checkout that fetched no tags is refused instead of passing the rule above.
#
# Prints "base=<version>" and "prerelease=<true|false>", ready for $GITHUB_OUTPUT.
#
# Usage: tools/check-release-tag.sh <tag> <extension-version> <existing-tags>
set -euo pipefail

[ "$#" -eq 3 ] || { echo "usage: tools/check-release-tag.sh <tag> <extension-version> <existing-tags>" >&2; exit 2; }
tag="$1"
ext_version="$2"
existing_tags="$3"

has_tag() { grep -Fxq -- "$1" <<<"$existing_tags"; }

num='(0|[1-9][0-9]*)'
version_re="^${num}\.${num}\.${num}(-rc\.[1-9][0-9]*)?$"
release_re="^v${num}\.${num}\.${num}(-rc\.[1-9][0-9]*)?$"
rehearsal_re='^vrehearsal\.[1-9][0-9]*$'

if ! [[ "$ext_version" =~ $version_re ]]; then
	echo "FAIL: PHP_USEARCH_VERSION '$ext_version' is not X.Y.Z or X.Y.Z-rc.N (numbers without leading zeros)" >&2
	exit 1
fi

if [[ "$tag" =~ $rehearsal_re ]]; then
	if ! has_tag "$tag"; then
		echo "FAIL: tag $tag is not in the tag list; fetch the tags before checking a release" >&2
		exit 1
	fi
	if has_tag "v$ext_version"; then
		echo "FAIL: v$ext_version already exists; a rehearsal runs only before its release" >&2
		exit 1
	fi
	printf 'base=%s\nprerelease=true\n' "$ext_version"
	exit 0
fi

if ! [[ "$tag" =~ $release_re ]]; then
	echo "FAIL: tag '$tag' is not vX.Y.Z, vX.Y.Z-rc.N or vrehearsal.N (numbers without leading zeros)" >&2
	exit 1
fi

if ! has_tag "$tag"; then
	echo "FAIL: tag $tag is not in the tag list; fetch the tags before checking a release" >&2
	exit 1
fi

base="${tag#v}"
if [ "$base" != "$ext_version" ]; then
	echo "FAIL: tag $tag base version '$base' != PHP_USEARCH_VERSION '$ext_version'" >&2
	exit 1
fi

prerelease=false
[[ "$tag" == *-* ]] && prerelease=true
printf 'base=%s\nprerelease=%s\n' "$base" "$prerelease"

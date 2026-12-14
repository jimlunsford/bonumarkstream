#!/usr/bin/env bash
# Build the release ZIP of one exact commit.
#
#   scripts/release/build.sh [-C REPOSITORY] COMMIT [OUTPUT_FOLDER]
#
# The ZIP is what git archive makes of COMMIT: bonumark-stream-vVERSION.zip,
# holding the one folder bonumark-stream-vVERSION/, where VERSION is the
# commit's VERSION file. .gitattributes leaves the repository-only paths out.
# The ZIP's bytes depend only on the commit: git archive stamps every file
# with the commit's time and writes the commit id as the ZIP comment, and
# the builder's git settings cannot change a file. git runs with no system
# or global configuration (GIT_CONFIG_NOSYSTEM, and GIT_CONFIG_GLOBAL, which
# Git 2.32 and later read), no system or personal attributes file, and no
# line-ending conversion, so only the commit's own .gitattributes applies.
# Its first rule, * -text -filter -ident, archives every file as committed.
# The repository's info/attributes would override it, so build.sh refuses
# to build while that file exists.
#
# It builds the ZIP twice and fails if the two differ. Then it prints the
# commit, the version, the ZIP's path, its SHA-256, and its size.
#
# REPOSITORY is this repository unless another is named. OUTPUT_FOLDER is a
# new temporary folder unless one is named; it may not be inside the
# repository, so a built ZIP is never committed by mistake. A built ZIP is
# not a release: deliver it only with the owner's approval, and record it in
# BUILDS.json when it is delivered.
#
# Exit codes: 0 built, 1 failed, 2 usage.
set -euo pipefail

usage() {
  echo "Usage: scripts/release/build.sh [-C REPOSITORY] COMMIT [OUTPUT_FOLDER]" >&2
  exit 2
}

repository="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
if [ "${1:-}" = "-C" ]; then
  [ $# -ge 2 ] || usage
  repository="$(cd "$2" && pwd)"
  shift 2
fi
[ $# -ge 1 ] && [ $# -le 2 ] || usage
case "$1" in -*) usage ;; esac

fail() {
  echo "$*" >&2
  exit 1
}

git_in() {
  GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 \
    git -C "$repository" -c core.autocrlf=false -c core.eol=lf -c core.attributesFile=/dev/null "$@"
}

commit="$(git_in rev-parse --verify --quiet "$1^{commit}")" || fail "No such commit in $repository: $1"
attributes="$(git_in rev-parse --git-path info/attributes)"
case "$attributes" in /*) ;; *) attributes="$repository/$attributes" ;; esac
[ ! -e "$attributes" ] || fail "$attributes exists. git archive reads it before the commit's .gitattributes, so the ZIP would depend on it. Move it out of the repository, then build again."
version="$(git_in show "$commit:VERSION" 2>/dev/null | tr -d '\r\n')" || fail "Commit $commit has no VERSION file."
[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]] || fail "Commit $commit's VERSION does not hold a version such as 1.2.3: $version"
name="bonumark-stream-v$version"

top="$(cd "$repository" && pwd -P)"
if [ $# -eq 2 ]; then
  created=""
  [ -d "$2" ] || { mkdir -p "$2" && created="$2"; }
  output="$(cd "$2" && pwd -P)"
  case "$output/" in
    "$top"/*)
      [ -z "$created" ] || rmdir "$created" 2>/dev/null || true
      fail "The output folder $output is inside the repository. Build into a folder outside it, so the ZIP is never committed." ;;
  esac
else
  output="$(mktemp -d "${TMPDIR:-/tmp}/bonumark-stream-build.XXXXXX")"
fi

sha256() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | cut -d' ' -f1
  else
    shasum -a 256 "$1" | cut -d' ' -f1
  fi
}

first="$(mktemp "${TMPDIR:-/tmp}/bonumark-stream-build-1.XXXXXX")"
second="$(mktemp "${TMPDIR:-/tmp}/bonumark-stream-build-2.XXXXXX")"
trap 'rm -f "$first" "$second"' EXIT
git_in archive --format=zip --prefix="$name/" -o "$first" "$commit"
git_in archive --format=zip --prefix="$name/" -o "$second" "$commit"
cmp -s "$first" "$second" || fail "The two builds of $commit differ, so this ZIP cannot be reproduced. Nothing was kept."

zip="$output/$name.zip"
[ ! -e "$zip" ] || cmp -s "$first" "$zip" || fail "$zip already exists with other bytes. Remove it or build into another folder."
mv "$first" "$zip"

echo "Commit:  $commit"
echo "Version: $version"
echo "ZIP:     $zip"
echo "SHA-256: $(sha256 "$zip")"
echo "Size:    $(wc -c < "$zip" | tr -d ' ') bytes"
echo "Built twice from the commit; the two ZIPs are identical."

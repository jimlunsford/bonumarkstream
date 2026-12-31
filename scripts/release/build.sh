#!/usr/bin/env bash
# Build the release ZIP of one exact commit.
#
#   scripts/release/build.sh [-C REPOSITORY] [--fetch] COMMIT [OUTPUT_FOLDER]
#
# The ZIP is what git archive makes of COMMIT: bonumark-stream-vVERSION.zip,
# holding the one folder bonumark-stream-vVERSION/, where VERSION is the
# commit's VERSION file. .gitattributes leaves the repository-only paths out.
# The ZIP's bytes depend only on the commit: git archive stamps every file
# with the commit's time and writes the commit id as the ZIP comment, and
# the builder's git settings cannot change a file. A ZIP holds local times,
# so git runs in UTC, whatever the machine's time zone. It runs with no system
# or global configuration (GIT_CONFIG_NOSYSTEM, and GIT_CONFIG_GLOBAL, which
# Git 2.32 and later read), no system or personal attributes file, and no
# line-ending conversion, so only the commit's own .gitattributes applies.
# Its first rule, * -text -filter -ident, archives every file as committed.
# The repository's info/attributes would override it, so build.sh refuses
# to build while that file exists.
#
# The bytes also depend on the zlib library git was built with: git
# compresses each file of a ZIP itself, and another library, such as
# zlib-ng, makes other bytes from the same files, which no git setting
# changes. So before it builds, build.sh rebuilds the last delivered build,
# the last build in BUILDS.json that names a build commit, as REPOSITORY's
# HEAD holds the ledger, and refuses to build unless that ZIP has the
# SHA-256 and the size BUILDS.json records. A machine whose git compresses
# differently stops there, before it makes a ZIP. With --fetch, a build
# commit that is not in REPOSITORY is fetched from origin first, alone and
# without history, as CI fetches the commits it needs. When origin does not
# give it, build.sh asks twice more, a few seconds apart, before it gives
# up. Reading BUILDS.json takes PHP.
#
# It builds the ZIP twice and fails if the two differ. Then it prints the
# commit, the version, the ZIP's path, its SHA-256, and its size, and the
# delivered build it rebuilt first.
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
  echo "Usage: scripts/release/build.sh [-C REPOSITORY] [--fetch] COMMIT [OUTPUT_FOLDER]" >&2
  exit 2
}

repository="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
if [ "${1:-}" = "-C" ]; then
  [ $# -ge 2 ] || usage
  repository="$(cd "$2" && pwd)"
  shift 2
fi
fetch=""
if [ "${1:-}" = "--fetch" ]; then
  fetch=1
  shift
fi
[ $# -ge 1 ] && [ $# -le 2 ] || usage
case "$1" in -*) usage ;; esac

fail() {
  echo "$*" >&2
  exit 1
}

git_in() {
  TZ=UTC GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 \
    git -C "$repository" -c core.autocrlf=false -c core.eol=lf -c core.attributesFile=/dev/null "$@"
}

commit="$(git_in rev-parse --verify --quiet "$1^{commit}")" || fail "No such commit in $repository: $1"
attributes="$(git_in rev-parse --git-path info/attributes)"
case "$attributes" in /*) ;; *) attributes="$repository/$attributes" ;; esac
[ ! -e "$attributes" ] || fail "$attributes exists. git archive reads it before the commit's .gitattributes, so the ZIP would depend on it. Move it out of the repository, then build again."
version="$(git_in show "$commit:VERSION" 2>/dev/null | tr -d '\r\n')" || fail "Commit $commit has no VERSION file."
[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]] || fail "Commit $commit's VERSION does not hold a version such as 1.2.3: $version"
name="bonumark-stream-v$version"

# Fetch the commit $1 from origin, alone and without history. An origin that
# does not give it is asked again: now and then GitHub leaves one of CI's
# runners without an answer, while the runners beside it get theirs.
fetch_commit() {
  local pause
  git -C "$repository" remote get-url origin >/dev/null 2>&1 || return 1
  for pause in 3 6 0; do
    # Fetched with the builder's own git settings, which may hold what origin
    # needs; the archives below use none of them.
    if git -C "$repository" fetch --no-tags --quiet --depth=1 origin "$1" >/dev/null 2>&1; then
      return 0
    fi
    sleep "$pause"
  done
  return 1
}

sha256() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | cut -d' ' -f1
  else
    shasum -a 256 "$1" | cut -d' ' -f1
  fi
}

first="$(mktemp "${TMPDIR:-/tmp}/bonumark-stream-build-1.XXXXXX")"
second="$(mktemp "${TMPDIR:-/tmp}/bonumark-stream-build-2.XXXXXX")"
delivered="$(mktemp "${TMPDIR:-/tmp}/bonumark-stream-build-delivered.XXXXXX")"
trap 'rm -f "$first" "$second" "$delivered"' EXIT

# The last delivered build, rebuilt from its build commit with the same git
# settings, must have the bytes BUILDS.json records, or nothing is built.
ledger="$(git_in show HEAD:BUILDS.json 2>/dev/null)" || fail "$repository's HEAD holds no BUILDS.json, so build.sh cannot rebuild the last delivered build to check that this machine's git makes the same bytes. Nothing was built."
command -v php >/dev/null 2>&1 || fail "build.sh reads BUILDS.json with PHP, and php is not on the PATH. Nothing was built."
last="$(printf '%s' "$ledger" | php -d display_errors=stderr -r '
  $ledger = json_decode((string)stream_get_contents(STDIN), true);
  $last = null;
  foreach (is_array($ledger) && is_array($ledger["builds"] ?? null) ? $ledger["builds"] : [] as $build) {
      if (is_array($build) && is_string($build["build_commit"] ?? null) && $build["build_commit"] !== "") {
          $last = $build;
      }
  }
  if ($last !== null) {
      echo implode(" ", [(string)($last["version"] ?? ""), $last["build_commit"], (string)($last["sha256"] ?? ""), (string)($last["size"] ?? "")]);
  }
' 2>/dev/null)" || last=""
read -r last_version last_commit last_sha256 last_size <<<"$last" || true
[[ "${last_version:-}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && "${last_commit:-}" =~ ^[0-9a-f]{40}$ && "${last_sha256:-}" =~ ^[0-9a-f]{64}$ && "${last_size:-}" =~ ^[0-9]+$ ]] \
  || fail "BUILDS.json at $repository's HEAD names no delivered build with a build commit, SHA-256 and size that build.sh can rebuild to check that this machine's git makes the same bytes. Nothing was built."
if ! git_in rev-parse --verify --quiet "$last_commit^{commit}" >/dev/null; then
  [ -z "$fetch" ] || fetch_commit "$last_commit" || true
  git_in rev-parse --verify --quiet "$last_commit^{commit}" >/dev/null \
    || fail "The last delivered build, v$last_version, was built from $last_commit, which is not in $repository$([ -n "$fetch" ] && echo ", and origin did not give it" || echo "; --fetch fetches it from origin"). build.sh rebuilds it first, to check that this machine's git makes the same bytes. Nothing was built."
fi
last_name="bonumark-stream-v$(git_in show "$last_commit:VERSION" 2>/dev/null | tr -d '\r\n')"
git_in archive --format=zip --prefix="$last_name/" -o "$delivered" "$last_commit" \
  || fail "git archive could not rebuild the last delivered build, v$last_version, from $last_commit. Nothing was built."
made_sha256="$(sha256 "$delivered")"
made_size="$(wc -c < "$delivered" | tr -d ' ')"
if [ "$made_sha256" != "$last_sha256" ] || [ "$made_size" != "$last_size" ]; then
  fail "This machine's git does not make the bytes of the last delivered build, v$last_version: BUILDS.json records SHA-256 $last_sha256 and $last_size bytes, and git archive of its build commit $last_commit makes SHA-256 $made_sha256 and $made_size bytes here. git compresses each file of a ZIP with the zlib library it was built with, and another library makes other bytes from the same files, so a ZIP built here would not have the bytes a build made elsewhere has, unless it is that entry in BUILDS.json that is wrong. Build where git rebuilds v$last_version to the bytes BUILDS.json records. Nothing was built."
fi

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
echo "Rebuilt first: v$last_version, the last delivered build, from $last_commit, with the SHA-256 and size BUILDS.json records."

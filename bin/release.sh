#!/usr/bin/env bash
# The version of a release, written into the plugin's files.
#
#   bin/release.sh <version> [--tested-up-to X.Y] [--requires-at-least X.Y]
#       owa-plugin.php: the Version header, OWA_WP_VERSION and, when given,
#       Requires at least. README.txt: Stable tag, the "= Unreleased ="
#       changelog heading (renamed to "= <version> ="), and, when given,
#       Tested up to and Requires at least. Prints the release's changelog
#       lines as Markdown, for the GitHub release.
#
#   bin/release.sh --check
#       Fails unless the Version header, OWA_WP_VERSION and Stable tag agree.
#
# Run by .github/workflows/release.yml; refuses a version that is not higher
# than the current one, and a release with no "= Unreleased =" lines.
set -euo pipefail

cd "$(dirname "$0")/.."

plugin_version() { sed -n 's/^Version: *\([0-9.]*\) *$/\1/p' owa-plugin.php; }
constant_version() { sed -n "s/^[[:space:]]*define( 'OWA_WP_VERSION', '\([0-9.]*\)' );/\1/p" owa-plugin.php; }
stable_tag() { sed -n 's/^Stable tag: *\([0-9.]*\) *$/\1/p' README.txt; }

# the lines under "= Unreleased =", up to the next heading
unreleased() { awk '/^= Unreleased =$/ { f = 1; next } /^=/ { f = 0 } f' README.txt; }

check() {
	local a b c
	a=$(plugin_version) b=$(constant_version) c=$(stable_tag)
	if [ -z "$a" ] || [ "$a" != "$b" ] || [ "$a" != "$c" ]; then
		echo "versions disagree: Version header '$a', OWA_WP_VERSION '$b', Stable tag '$c'" >&2
		return 1
	fi
	echo "$a"
}

if [ "${1:-}" = --check ]; then
	check
	exit
fi

version=${1:?usage: bin/release.sh <version> [--tested-up-to X.Y] [--requires-at-least X.Y]}
shift
tested='' requires=''

while [ $# -gt 0 ]; do
	case "$1" in
		--tested-up-to) tested=$2; shift 2 ;;
		--requires-at-least) requires=$2; shift 2 ;;
		*) echo "unknown argument: $1" >&2; exit 2 ;;
	esac
done

[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "not a version: $version" >&2; exit 1; }

for v in "$tested" "$requires"; do
	[ -z "$v" ] || [[ "$v" =~ ^[0-9]+\.[0-9]+$ ]] || { echo "not a WordPress branch: $v" >&2; exit 1; }
done

current=$(check)

if [ "$(printf '%s\n%s\n' "$current" "$version" | sort -V | tail -1)" != "$version" ] || [ "$version" = "$current" ]; then
	echo "$version is not higher than the current version $current" >&2
	exit 1
fi

notes=$(unreleased | sed '/^[[:space:]]*$/d')

if [ -z "$notes" ]; then
	echo 'README.txt has no lines under "= Unreleased =": nothing to release' >&2
	exit 1
fi

sed -i -e "s/^Version: .*/Version: $version/" \
       -e "s/define( 'OWA_WP_VERSION', '[0-9.]*' );/define( 'OWA_WP_VERSION', '$version' );/" owa-plugin.php
sed -i -e "s/^Stable tag: .*/Stable tag: $version/" \
       -e "s/^= Unreleased =$/= $version =/" README.txt

if [ -n "$tested" ]; then
	sed -i "s/^Tested up to: .*/Tested up to: $tested/" README.txt
fi

if [ -n "$requires" ]; then
	sed -i "s/^Requires at least: .*/Requires at least: $requires/" README.txt owa-plugin.php
fi

[ "$(check)" = "$version" ] || { echo "the version was not written everywhere" >&2; exit 1; }

# WordPress readme bullets to Markdown
printf '%s\n' "$notes" | sed 's/^\* /- /'

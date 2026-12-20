#!/bin/sh
set -eu

package_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
contracts_commit=295a6744006efc81a95c3b33a3b107703f13efe9
contracts_dir=$(mktemp -d)
trap 'rm -rf -- "$contracts_dir"' EXIT
git init -q "$contracts_dir"
git -C "$contracts_dir" fetch -q --depth=1 https://github.com/vnrlabs/beehive-platform-contracts.git "$contracts_commit"
git -C "$contracts_dir" checkout -q --detach FETCH_HEAD
test "$(git -C "$contracts_dir" rev-parse HEAD)" = "$contracts_commit"

export PLATFORM_CONTRACTS_PATH="$contracts_dir"
composer --working-dir="$package_dir" test
FOUNDATION_RUNTIME_ONLY=1 composer --working-dir="$package_dir" test

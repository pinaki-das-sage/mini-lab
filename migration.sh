#!/usr/bin/env sh
# Purpose: Launches the IntelliFlow Hub PHP migration runner from any directory.
# @author    Pinaki Das <pinaki.das@sage.com>
# @copyright 2026 Sage Intacct Corporation, All Rights Reserved

set -eu
project_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
exec "${PHP_BIN:-php}" "$project_dir/scripts/migrate.php" "$@"

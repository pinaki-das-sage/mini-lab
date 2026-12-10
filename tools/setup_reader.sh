#!/usr/bin/env bash
# Purpose: Creates (or updates) the portable Python used by the Team 2 server-side reader, inside the project folder:
# tools/python. No admin rights or system changes. Run over SSH from the project root on the build server:
#     bash tools/setup_reader.sh            # download Python if missing, install libraries, run the self-check
#     bash tools/setup_reader.sh --fresh    # remove tools/python first and start again
# @author    Team 2 (Ingestion)
# @copyright 2026 Sage Intacct Corporation, All Rights Reserved
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PYTHON_DIR="$ROOT/tools/python"
PYTHON="$PYTHON_DIR/bin/python3"
READER="$ROOT/tools/reader"

if [[ "${1:-}" == "--fresh" ]]; then
    echo "Removing $PYTHON_DIR"
    rm -rf "$PYTHON_DIR"
fi

if [[ ! -x "$PYTHON" ]]; then
    echo "Downloading portable Python 3.12 (python-build-standalone)..."
    RELEASES="$(mktemp)"
    trap 'rm -f "$RELEASES" "$ROOT/tools/python.tar.gz"' EXIT
    curl -fsSL https://api.github.com/repos/astral-sh/python-build-standalone/releases/latest -o "$RELEASES"
    URL="$(grep -oE 'https://[^"]*cpython-3\.12\.[0-9]+(%2B|\+)[0-9]+-x86_64-unknown-linux-gnu-install_only\.tar\.gz' "$RELEASES" | head -1 || true)"
    if [[ -z "$URL" ]]; then
        echo "Could not find a Python 3.12 download in the latest release. Check internet/proxy access to api.github.com." >&2
        exit 1
    fi
    echo "  $URL"
    curl -fL -o "$ROOT/tools/python.tar.gz" "$URL"
    tar -xzf "$ROOT/tools/python.tar.gz" -C "$ROOT/tools"
fi
echo "Python: $("$PYTHON" --version)"

echo "Installing libraries (about 600 MB in total)..."
"$PYTHON" -m pip install --quiet --upgrade pip
"$PYTHON" -m pip install --quiet --only-binary=:all: -r "$READER/requirements.txt"
"$PYTHON" -m pip install --quiet --only-binary=:all: --no-deps -r "$READER/requirements-nodeps.txt"

# The web server runs as a different user, so it must be able to read and run these files.
chmod -R a+rX "$PYTHON_DIR" "$READER"
echo "Size: $(du -sh "$PYTHON_DIR" | cut -f1)"

echo "Self-check (reads a generated test invoice):"
"$PYTHON" "$READER/reader.py" --self-check 2>/dev/null
echo "Done. Check the website can use it: Ingestion page, signed in as admin, shows 'Server reading: available'."

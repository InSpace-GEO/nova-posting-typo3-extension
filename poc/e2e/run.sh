#!/usr/bin/env bash
# Drives the TYPO3 backend through Layouts (news + page), saves, syncs, and screenshots each step.
# Requires the PoC stack running (docker compose -f poc/docker-compose.yml up -d) on a fresh state.
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p shots
docker run --rm --network nova-typo3-poc_default -v "$PWD":/e2e -w /e2e mcr.microsoft.com/playwright:v1.49.1-noble \
  bash -c 'npm i --silent --no-audit --no-fund >/dev/null 2>&1; node flow.mjs'

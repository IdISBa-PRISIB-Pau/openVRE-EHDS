#!/bin/bash
# Builds the Docker image of every tool under tools/<name>/docker (image name: <name>:latest).
# Run from the repository root:  bash scripts/build_tools.sh
set -e
cd "$(dirname "$0")/.."

for dockerfile in tools/*/docker/Dockerfile; do
    [ -f "$dockerfile" ] || continue
    tool=$(basename "$(dirname "$(dirname "$dockerfile")")")
    echo "== Building $tool:latest"
    docker build -t "$tool:latest" "$(dirname "$dockerfile")"
done
echo "Done. Images:"
docker images --format '{{.Repository}}:{{.Tag}}' | grep -E ':latest$' | grep -E "^($(ls tools | paste -sd'|' -)):" || true

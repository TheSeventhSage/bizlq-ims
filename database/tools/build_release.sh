#!/usr/bin/env bash
# Builds ims and core upload zips from committed code only.
set -euo pipefail
here="$(cd "$(dirname "$0")/../.." && pwd)"
out="${1:-$here/../releases}"
mkdir -p "$out"
cd "$here"
[ -z "$(git status --porcelain)" ] || { echo "ims has uncommitted changes; commit first." >&2; exit 1; }
ims="bizlq-ims-$(git rev-parse --short HEAD).zip"
git archive --format=zip --prefix=ims/ -o "$out/$ims" HEAD -- . \
  ':(exclude)database/tests' ':(exclude)database/tools' ':(exclude)docs' ':(exclude)handoff' ':(exclude)database/backups'
cd "$here/../core"
[ -z "$(git status --porcelain)" ] || { echo "core has uncommitted changes; commit first." >&2; exit 1; }
core="bizlq-core-$(git rev-parse --short HEAD).zip"
git archive --format=zip --prefix=core/ -o "$out/$core" HEAD -- . ':(exclude)tests'
echo "Built $out/$ims and $out/$core"

#!/bin/zsh
# Publish the plugins in your LaraPaper playlist "A" to the always-on cloud renderer.
# Edit plugins in LaraPaper on this Mac (~/trmnl/run.sh), then run this. The Mac can be off afterwards.
set -e
cd "$HOME/trmnl/cloud"
php export.php "$HOME/trmnl/larapaper" "${1:-A}" > plugins.json
if git diff --quiet -- plugins.json; then
  echo "No plugin changes to publish."
  exit 0
fi
git add plugins.json
git commit -qm "Update plugins"
git push -q
echo "Published. New screens will appear within a few minutes:"
echo "  https://$(gh api user --jq .login).github.io/tickey-trmnl/"

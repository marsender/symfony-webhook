#!/bin/bash
#
# Production deploy, run by hand on the server as the user who deploys (not root):
#   cmd/deploy.sh
#
# Needs no sudo: the ACLs of README step 2 let this user and www-data share var/.
# Stops at the first failing step.
#
# Everything runs inside main(), called on the last line: bash has then read the whole file
# before `git pull` rewrites it.

set -euo pipefail

started=0

main() {
	local repo
	repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)

	if [ "$(id -u)" -eq 0 ]; then
		echo "STOP: run as the user who deploys, not root, nothing done" >&2
		return 1
	fi
	cd "$repo"
	# Dotenv keeps the last definition
	if [ "$(grep -E '^APP_ENV=' .env.local 2>/dev/null | tail -1 | tr -d "\r\"' ")" != "APP_ENV=prod" ]; then
		echo "STOP: .env.local does not set APP_ENV=prod, nothing done" >&2
		return 1
	fi
	if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
		echo "STOP: local changes in the repo, nothing done" >&2
		return 1
	fi
	started=1

	step "Update code"
	git checkout main
	git pull --ff-only

	step "Install PHP dependencies"
	# The old compiled container breaks composer's post-install cache:clear when a bundle was removed
	rm -rf var/cache/prod
	composer install --no-dev --optimize-autoloader --no-interaction

	step "Rebuild cache and assets"
	composer deploy

	echo "DEPLOY OK"
}

step() {
	echo
	echo "==> $1"
}

# shellcheck disable=SC2329 # invoked by the EXIT trap
on_exit() {
	local rc=$?
	if [ "$rc" -ne 0 ] && [ "$started" -eq 1 ]; then
		echo "DEPLOY FAILED (exit $rc): see the first error above" >&2
	fi
}

trap on_exit EXIT

main "$@"
exit

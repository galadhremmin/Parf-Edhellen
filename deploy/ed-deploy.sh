#!/bin/bash
set -euo pipefail

# Deploys the latest GitHub release when it differs from the last version this agent attempted.
# Runs as root from ed-deploy.timer; see deploy/README.md.

REPO="galadhremmin/Parf-Edhellen"
WWW="${ED_WWW:-/var/www/Parf-Edhellen}"
STATE_DIR="/var/lib/ed-deploy"
RELEASES="https://github.com/${REPO}/releases"

mkdir -p "$STATE_DIR"

# The redirect behind releases/latest/download is not subject to the API's rate limit.
RELEASE=$(curl -fsSL --max-time 30 "${RELEASES}/latest/download/release.txt")
VERSION=$(sed -n 's/^version=//p' <<<"$RELEASE")
COMMIT=$(sed -n 's/^commit=//p' <<<"$RELEASE")

if ! [[ "$VERSION" =~ ^[A-Za-z0-9._-]+$ ]] || ! [[ "$COMMIT" =~ ^[0-9a-f]{40}$ ]]; then
  echo "The latest release has no usable release.txt:" >&2
  echo "$RELEASE" >&2
  exit 1
fi

# On first run, whatever is live counts as attempted, so installing the agent deploys nothing.
if [ -f "${STATE_DIR}/last-attempted" ]; then
  LAST=$(cat "${STATE_DIR}/last-attempted")
else
  LAST=$(sed -n 's/^ED_VERSION=//p' "${WWW}/src/.env" | tail -n 1 | tr -d "\"' \r")
  echo "$LAST" > "${STATE_DIR}/last-attempted"
fi

if [ "$VERSION" = "$LAST" ]; then
  exit 0
fi

echo "Deploying v${VERSION} (commit ${COMMIT}); last attempted was v${LAST}."

# patch-on-nginx.sh pulls the branch, so the branch must already contain the commit the assets
# were built from. If GitHub is not there yet, try again on the next tick.
sudo -u www-data git -C "$WWW" fetch --quiet
if ! sudo -u www-data git -C "$WWW" merge-base --is-ancestor "$COMMIT" '@{u}'; then
  echo "The production branch does not contain ${COMMIT} yet. Retrying later." >&2
  exit 0
fi

WORK=$(mktemp -d "${STATE_DIR}/v${VERSION}.XXXXXX")
trap 'rm -rf "$WORK"' EXIT

ARCHIVE="assets-v${VERSION}.tar.gz"
curl -fsSL --max-time 300 -o "${WORK}/${ARCHIVE}" "${RELEASES}/download/v${VERSION}/${ARCHIVE}"
curl -fsSL --max-time 30 -o "${WORK}/${ARCHIVE}.sha256" "${RELEASES}/download/v${VERSION}/${ARCHIVE}.sha256"
(cd "$WORK" && sha256sum --check --quiet "${ARCHIVE}.sha256")

tar -C "$WORK" -xzf "${WORK}/${ARCHIVE}"
if [ ! -d "${WORK}/v${VERSION}" ]; then
  echo "${ARCHIVE} does not contain v${VERSION}/." >&2
  exit 1
fi

# Recorded before patching: a deploy that fails leaves the site in maintenance mode, and running
# it again every minute would only make that worse. Fix it by hand, then see README.md to retry.
echo "$VERSION" > "${STATE_DIR}/last-attempted"

# patch-on-nginx.sh pulls itself, and bash would go on running the old copy. Running the copy from
# the release means a fix to the script applies to the very deploy that ships it.
sudo -u www-data git -C "$WWW" show "${COMMIT}:patch-on-nginx.sh" > "${WORK}/patch-on-nginx.sh"

cd "$WWW"
bash "${WORK}/patch-on-nginx.sh" --version="$VERSION" "${WORK}/v${VERSION}"

echo "Deployed v${VERSION}."

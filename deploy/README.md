# Deployment

A release goes out in three steps, and only the first one is done by hand.

1. `./merge-prod.sh` runs phpstan and the PHP tests on `master`, then opens a pull request into `parf-edhellen-prod-v2` titled "Release vNNN to production", where NNN is `ED_VERSION` from `src/.env`.
2. Merging that pull request starts `.github/workflows/release.yml`. It lints, runs the Jest tests, builds the assets for vNNN and publishes them as the GitHub release `vNNN`.
3. On the server, `ed-deploy.timer` checks for a new release every minute. When it finds one, it downloads the assets, verifies their checksum and runs `patch-on-nginx.sh --version=NNN` with them.

The server reaches out to GitHub; nothing reaches into the server. GitHub holds no credentials for it.

## Installing the agent on the server

Run this once, from the `www` checkout on the server, after the commit that adds this directory has been deployed:

```bash
cd ~/www
sudo install -m 755 deploy/ed-deploy.sh /usr/local/sbin/ed-deploy
sudo install -m 644 deploy/ed-deploy.service deploy/ed-deploy.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now ed-deploy.timer
```

The agent is copied out of the checkout on purpose: the script that runs as root should not change because a branch did. Repeat the `install` lines if you change it.

If the checkout is not `/var/www/Parf-Edhellen` (which `~/www` links to), add `Environment=ED_WWW=/path/to/www` under `[Service]` in the unit file.

On its first run the agent takes the `ED_VERSION` in `src/.env` as already deployed, so installing it deploys nothing.

## Watching and fixing it

```bash
systemctl list-timers ed-deploy.timer   # when it last ran and runs next
journalctl -u ed-deploy -n 100          # what it did
```

A failed deploy is not retried, because `patch-on-nginx.sh` leaves the site in maintenance mode when it fails. Read the journal, fix the cause, and then either finish by hand with `sudo -u www-data php src/artisan up`, or deploy that version again:

```bash
echo redeploy | sudo tee /var/lib/ed-deploy/last-attempted   # anything but NNN
sudo systemctl start ed-deploy
```

## Rolling back

Every release keeps its assets on GitHub. To go back, revert the change on `master` and release it under a new version; the database migrations only run forward, so reverting the code is the safe path.

## Building by hand

This directory and `.github/workflows/release.yml` exist on `parf-edhellen-prod-v2` only; `master` stays general for anyone deploying the dictionary elsewhere.

A release that failed to build can be retried with "Re-run jobs" on its run in the Actions tab. If GitHub Actions is unavailable, the old way still works: build with `npm run production`, copy `src/public/vNNN` to the server and run `sudo ./patch-on-nginx.sh --version=NNN ~/vNNN/`.

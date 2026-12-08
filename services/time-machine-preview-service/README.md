# Website Time Machine — External Preview Provisioning Service

This standalone service runs independently of the production Drupal site and orchestrates isolated Docker-based historical previews.

## Architecture
- Receives HMAC-SHA256 signed requests (`X-TimeMachine-Timestamp`, `X-TimeMachine-Signature`) from the Drupal `time_machine` module.
- Verifies snapshot `manifest.json` and SHA-256 checksums for `database`, `files`, and `application` archives.
- Provisions an isolated Docker network, MariaDB container (with fresh preview-only credentials), and web container.
- Injects preview security overrides (`test_mail_collector`, `automated_cron` disabled, `X-Robots-Tag: noindex, nofollow`).
- Automatically tears down expired preview environments.

## Running the Service
```bash
export TM_SHARED_SECRET="<copy-from-drupal-time-machine-settings>"
export TM_SERVICE_PORT=8950
python3 services/time-machine-preview-service/server.py
```

## Creating a Full Historical Snapshot
```bash
python3 services/time-machine-preview-service/create_snapshot.py \
  --project-root /path/to/drupal-site \
  --output-dir /var/backups/time-machine/2026-03 \
  --snapshot-date 2026-03-31
```
Then register the resulting `manifest.json` path and SHA-256 checksum in Drupal at:
`Administration → Configuration → Development → Website Time Machine`

# Website-Time-Machine-durpal-module

**Website Time Machine** is a custom Drupal 10 & 11 module with a decoupled Docker preview provisioning service that lets administrators view complete historical snapshots of their Drupal site (database, files, codebase, and configuration) in an isolated temporary environment without modifying the live production website.

## Copyright & Ownership
Copyright (c) 2026 Karuppasamy (`karuppasamy@youngglobes.com`).  
Licensed under the **GNU General Public License v2.0 or later** (`GPL-2.0-or-later`). See [LICENSE](LICENSE).

## Repository Structure
- `time_machine/` — Drupal 10/11 custom module (`web/modules/custom/time_machine`)
- `services/time-machine-preview-service/` — Standalone HMAC-SHA256 authenticated Docker preview provisioning service & snapshot bundler

## Quick Start
1. Copy `time_machine/` into your Drupal project's `web/modules/custom/time_machine/` and enable it:
   ```bash
   drush en time_machine -y
   ```
2. Start the external preview service:
   ```bash
   export TM_SHARED_SECRET="$(drush cget time_machine.settings shared_secret --format=string)"
   python3 services/time-machine-preview-service/server.py
   ```
3. Open **Administration → Configuration → Development → Website Time Machine** (`/admin/config/development/time-machine`), click **+ Register Snapshot**, and click **Preview** to launch an isolated historical environment.

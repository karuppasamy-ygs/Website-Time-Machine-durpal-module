#!/usr/bin/env python3
"""
External Time Machine Preview Provisioning Service.

Runs independently of the production Drupal installation, validates HMAC-SHA256
signed requests, verifies snapshot manifests/checksums, and orchestrates
isolated Docker-based historical Drupal previews.
"""

from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import hashlib
import hmac
import json
import os
import secrets
import shutil
import socket
import subprocess
import tarfile
import threading
import time
import urllib.request
from pathlib import Path

HOST = os.environ.get("TM_SERVICE_HOST", "0.0.0.0")
PORT = int(os.environ.get("TM_SERVICE_PORT", "8950"))
SHARED_SECRET = os.environ.get("TM_SHARED_SECRET", "")
WORK_DIR = Path(os.environ.get("TM_WORK_DIR", "/tmp/time-machine-previews"))
PUBLIC_HOST = os.environ.get("TM_PUBLIC_HOST", "http://127.0.0.1")
DB_IMAGE = os.environ.get("TM_DB_IMAGE", "mariadb:10.11")
WEB_IMAGE = os.environ.get("TM_WEB_IMAGE", "ddev/ddev-webserver:v1.25.3-Demo-drupal-site-built")
PATH_MAP = os.environ.get("TM_PATH_MAP", "")
MAX_SKEW_SECONDS = 300


def map_host_path(raw_path: str) -> str:
    if PATH_MAP and ":" in PATH_MAP:
        src_prefix, dst_prefix = PATH_MAP.split(":", 1)
        if raw_path.startswith(src_prefix):
            return dst_prefix + raw_path[len(src_prefix):]
    return raw_path

PREVIEWS: dict[str, dict] = {}
PREVIEWS_LOCK = threading.Lock()


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def verify_manifest(manifest_uri: str, expected_checksum: str) -> tuple[bool, list[str], dict]:
    errors: list[str] = []
    manifest_path = Path(map_host_path(manifest_uri))
    if not manifest_path.is_file():
        return False, [f"Manifest not found: {manifest_uri}"], {}

    actual = sha256_file(manifest_path)
    if expected_checksum and not hmac.compare_digest(actual.lower(), expected_checksum.lower()):
        errors.append(f"Manifest checksum mismatch: expected {expected_checksum}, got {actual}")

    try:
        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    except Exception as exc:
        return False, [f"Invalid manifest JSON: {exc}"], {}

    base_dir = manifest_path.parent
    for comp in ("database", "files", "application"):
        info = manifest.get(comp)
        if not isinstance(info, dict) or not info.get("path"):
            errors.append(f"Manifest missing required '{comp}' component.")
            continue
        p = Path(info["path"])
        if not p.is_absolute():
            p = base_dir / p
        if not p.is_file():
            errors.append(f"Missing '{comp}' archive: {p}")
            continue
        comp_hash = (info.get("sha256") or "").lower()
        if comp_hash:
            actual_hash = sha256_file(p)
            if not hmac.compare_digest(actual_hash.lower(), comp_hash):
                errors.append(f"Checksum mismatch for '{comp}' archive.")

    if not isinstance(manifest.get("environment"), dict):
        errors.append("Manifest missing required 'environment' metadata.")

    return len(errors) == 0, errors, manifest


def find_free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def run_cmd(cmd: list[str], check: bool = True) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, capture_output=True, text=True, check=check)


def update_preview(env_id: str, **kwargs) -> None:
    with PREVIEWS_LOCK:
        if env_id in PREVIEWS:
            PREVIEWS[env_id].update(kwargs)


def destroy_environment(env_id: str) -> None:
    with PREVIEWS_LOCK:
        info = PREVIEWS.get(env_id)
    if not info:
        return

    for container in (info.get("web_container"), info.get("db_container")):
        if container:
            run_cmd(["docker", "rm", "-f", container], check=False)

    network = info.get("network")
    if network:
        run_cmd(["docker", "network", "rm", network], check=False)

    env_dir = Path(info.get("work_dir", ""))
    if env_dir.exists() and WORK_DIR in env_dir.parents:
        shutil.rmtree(env_dir, ignore_errors=True)

    update_preview(env_id, status="stopped", status_message="Preview container removed.")


def provision_worker(env_id: str, manifest_uri: str, expected_checksum: str) -> None:
    try:
        update_preview(env_id, progress=20, status_message="Verifying snapshot integrity...")
        ok, errors, manifest = verify_manifest(manifest_uri, expected_checksum)
        if not ok:
            update_preview(env_id, progress=100, status="failed", status_message="; ".join(errors))
            return

        env_dir = WORK_DIR / env_id
        app_dir = env_dir / "app"
        files_dir = env_dir / "files"
        db_init_dir = env_dir / "db-init"
        for d in (app_dir, files_dir, db_init_dir):
            d.mkdir(parents=True, exist_ok=True)

        base_dir = Path(map_host_path(manifest_uri)).parent

        def resolve(comp: str) -> Path:
            raw = Path(manifest[comp]["path"])
            return raw if raw.is_absolute() else base_dir / raw

        update_preview(env_id, progress=35, status_message="Extracting historical application code and files...")
        with tarfile.open(resolve("application"), "r:*") as tar:
            tar.extractall(app_dir, filter="data")

        with tarfile.open(resolve("files"), "r:*") as tar:
            tar.extractall(files_dir, filter="data")

        db_dump = resolve("database")
        shutil.copy2(db_dump, db_init_dir / db_dump.name)

        # Generate isolated preview-only database credentials.
        db_name = f"tm_{env_id}"
        db_user = f"tm_{env_id[:8]}"
        db_pass = secrets.token_urlsafe(18)
        root_pass = secrets.token_urlsafe(20)
        network = f"tm-net-{env_id}"
        db_container = f"tm-db-{env_id}"
        web_container = f"tm-web-{env_id}"
        host_port = find_free_port()

        docroot = app_dir / "web"
        mount_root = docroot if docroot.is_dir() else app_dir
        sites_default = mount_root / "sites" / "default"
        sites_default.mkdir(parents=True, exist_ok=True)

        # Write isolated preview security overrides for Drupal.
        security_settings = env_dir / "settings.time_machine.php"
        security_settings.write_text(
            f"""<?php
// Auto-generated isolated Time Machine preview settings.
$databases['default']['default'] = [
  'database' => '{db_name}',
  'username' => '{db_user}',
  'password' => '{db_pass}',
  'host' => '{db_container}',
  'port' => '3306',
  'driver' => 'mysql',
  'prefix' => '',
];
$settings['hash_salt'] = '{secrets.token_hex(32)}';
$settings['trusted_host_patterns'] = ['.*'];
// Disable outgoing email and cron side effects in preview.
$config['system.mail']['interface']['default'] = 'test_mail_collector';
$config['automated_cron.settings']['interval'] = 0;
header('X-Robots-Tag: noindex, nofollow');
header('X-Time-Machine-Preview: {env_id}');
""",
            encoding="utf-8",
        )

        # Ensure extracted preview settings.php includes settings.time_machine.php.
        shutil.copy2(security_settings, sites_default / "settings.time_machine.php")
        (sites_default / "files").mkdir(parents=True, exist_ok=True)
        settings_php = sites_default / "settings.php"
        if settings_php.is_file():
            settings_php.chmod(0o644)
            content = settings_php.read_text(encoding="utf-8", errors="replace")
            if "settings.time_machine.php" not in content:
                settings_php.write_text(
                    content + "\n// Time Machine isolated preview override.\nif (file_exists(__DIR__ . '/settings.time_machine.php')) {\n  include __DIR__ . '/settings.time_machine.php';\n}\n",
                    encoding="utf-8",
                )

        update_preview(
            env_id,
            network=network,
            db_container=db_container,
            web_container=web_container,
            work_dir=str(env_dir),
            progress=50,
            status_message="Starting isolated database container...",
        )

        run_cmd(["docker", "network", "create", network])
        run_cmd([
            "docker", "run", "-d",
            "--name", db_container,
            "--network", network,
            "-e", f"MARIADB_ROOT_PASSWORD={root_pass}",
            "-e", f"MARIADB_DATABASE={db_name}",
            "-e", f"MARIADB_USER={db_user}",
            "-e", f"MARIADB_PASSWORD={db_pass}",
            "-v", f"{db_init_dir}:/docker-entrypoint-initdb.d:ro",
            DB_IMAGE,
        ])

        update_preview(env_id, progress=65, status_message="Importing historical database...")
        for _ in range(30):
            res = run_cmd(
                ["docker", "exec", db_container, "mariadb-admin", "ping", "-h", "127.0.0.1", "-u", "root", f"-p{root_pass}", "--silent"],
                check=False,
            )
            if res.returncode == 0:
                break
            time.sleep(1)

        update_preview(env_id, progress=80, status_message="Starting isolated web container...")
        web_cmd = [
            "docker", "run", "-d",
            "--name", web_container,
            "--network", network,
            "-p", f"127.0.0.1:{host_port}:80",
            "-v", f"{app_dir}:/var/www/app:ro",
            "-v", f"{files_dir}:/var/www/app/web/sites/default/files:rw",
        ]
        if "ddev-webserver" in WEB_IMAGE:
            web_cmd.extend(["--entrypoint", "php", WEB_IMAGE, "-S", "0.0.0.0:80", "-t", "/var/www/app/web"])
        else:
            web_cmd.append(WEB_IMAGE)
        run_cmd(web_cmd)

        preview_url = f"{PUBLIC_HOST}:{host_port}"
        update_preview(env_id, progress=92, status_message="Running preview health checks...")

        healthy = False
        for _ in range(15):
            hc = run_cmd(
                ["docker", "exec", web_container, "curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", "http://127.0.0.1:80/"],
                check=False,
            )
            if hc.returncode == 0 and hc.stdout.strip().isdigit() and int(hc.stdout.strip()) < 500:
                healthy = True
                break
            time.sleep(1)

        if not healthy:
            update_preview(
                env_id,
                status="failed",
                status_message="Preview container started but failed HTTP health check.",
            )
            return

        update_preview(
            env_id,
            status="ready",
            progress=100,
            preview_url=preview_url,
            status_message="Historical preview is ready.",
        )
    except Exception as exc:
        update_preview(env_id, status="failed", status_message=f"Provisioning error: {exc}")


def cleanup_loop() -> None:
    while True:
        time.sleep(30)
        now = time.time()
        with PREVIEWS_LOCK:
            expired = [
                eid for eid, info in PREVIEWS.items()
                if info.get("status") in ("starting", "ready") and info.get("expires_at", 0) < now
            ]
        for eid in expired:
            destroy_environment(eid)


class TimeMachineHandler(BaseHTTPRequestHandler):
    def _send_json(self, code: int, payload: dict) -> None:
        raw = json.dumps(payload).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def _verify_signature(self, body: bytes) -> bool:
        if not SHARED_SECRET:
            return True
        ts = self.headers.get("X-TimeMachine-Timestamp", "")
        sig = self.headers.get("X-TimeMachine-Signature", "")
        if not ts.isdigit() or abs(time.time() - int(ts)) > MAX_SKEW_SECONDS:
            return False
        payload = f"{ts}\n{self.command}\n{self.path}\n{body.decode('utf-8', errors='replace')}"
        expected = hmac.new(SHARED_SECRET.encode("utf-8"), payload.encode("utf-8"), hashlib.sha256).hexdigest()
        return hmac.compare_digest(expected, sig)

    def do_GET(self) -> None:
        if not self._verify_signature(b""):
            self._send_json(401, {"error": "Invalid or expired HMAC signature."})
            return

        if self.path == "/api/v1/health":
            self._send_json(200, {"status": "ok", "service": "time-machine-preview"})
            return

        if self.path.startswith("/api/v1/previews/"):
            env_id = self.path.rsplit("/", 1)[-1]
            with PREVIEWS_LOCK:
                info = PREVIEWS.get(env_id)
            if not info:
                self._send_json(404, {"error": "Preview environment not found."})
                return
            self._send_json(200, {
                "environment_id": env_id,
                "status": info["status"],
                "progress": info.get("progress", 10),
                "status_message": info["status_message"],
                "preview_url": info.get("preview_url", ""),
            })
            return

        self._send_json(404, {"error": "Not found."})

    def do_POST(self) -> None:
        length = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(length) if length > 0 else b""
        if not self._verify_signature(body):
            self._send_json(401, {"error": "Invalid or expired HMAC signature."})
            return

        try:
            data = json.loads(body.decode("utf-8")) if body else {}
        except Exception:
            self._send_json(400, {"error": "Invalid JSON body."})
            return

        if self.path == "/api/v1/snapshots/verify":
            ok, errors, manifest = verify_manifest(
                str(data.get("manifest_uri", "")),
                str(data.get("checksum", "")),
            )
            self._send_json(200, {"valid": ok, "errors": errors, "manifest": manifest})
            return

        if self.path == "/api/v1/previews":
            env_id = secrets.token_hex(6)
            manifest_uri = str(data.get("manifest_uri", ""))
            checksum = str(data.get("checksum", ""))
            expires_at = int(data.get("expires_at", time.time() + 7200))

            with PREVIEWS_LOCK:
                PREVIEWS[env_id] = {
                    "environment_id": env_id,
                    "status": "starting",
                    "progress": 10,
                    "status_message": "Queued for isolated container provisioning...",
                    "preview_url": "",
                    "expires_at": expires_at,
                }

            t = threading.Thread(
                target=provision_worker,
                args=(env_id, manifest_uri, checksum),
                daemon=True,
            )
            t.start()

            self._send_json(202, {
                "environment_id": env_id,
                "status": "starting",
                "status_message": "Provisioning isolated preview container...",
                "preview_url": "",
            })
            return

        self._send_json(404, {"error": "Not found."})

    def do_DELETE(self) -> None:
        if not self._verify_signature(b""):
            self._send_json(401, {"error": "Invalid or expired HMAC signature."})
            return

        if self.path.startswith("/api/v1/previews/"):
            env_id = self.path.rsplit("/", 1)[-1]
            destroy_environment(env_id)
            self._send_json(200, {"status": "stopped", "environment_id": env_id})
            return

        self._send_json(404, {"error": "Not found."})


def main() -> None:
    WORK_DIR.mkdir(parents=True, exist_ok=True)
    threading.Thread(target=cleanup_loop, daemon=True).start()
    server = ThreadingHTTPServer((HOST, PORT), TimeMachineHandler)
    print(f"Time Machine preview service listening on http://{HOST}:{PORT}")
    server.serve_forever()


if __name__ == "__main__":
    main()

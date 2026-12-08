#!/usr/bin/env python3
"""
Creates a complete Time Machine historical snapshot bundle:
- database.sql.gz
- files.tar.gz
- application.tar.gz
- manifest.json (with SHA-256 checksums and environment metadata)
"""

import argparse
import hashlib
import json
import os
import subprocess
import tarfile
from pathlib import Path


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def main() -> None:
    parser = argparse.ArgumentParser(description="Create a full Drupal Time Machine snapshot.")
    parser.add_argument("--project-root", required=True, help="Path to Drupal project root")
    parser.add_argument("--output-dir", required=True, help="Directory to write snapshot files")
    parser.add_argument("--snapshot-date", required=True, help="Historical date (YYYY-MM-DD)")
    parser.add_argument("--db-dump", help="Existing .sql or .sql.gz dump (optional; defaults to drush sql:dump)")
    parser.add_argument("--php-version", default="8.4")
    parser.add_argument("--drupal-version", default="11.4")
    parser.add_argument("--db-version", default="mariadb-11.8")
    args = parser.parse_args()

    project_root = Path(args.project_root).resolve()
    out_dir = Path(args.output_dir).resolve()
    out_dir.mkdir(parents=True, exist_ok=True)

    db_target = out_dir / "database.sql.gz"
    if args.db_dump:
        src = Path(args.db_dump).resolve()
        if src.suffix == ".gz":
            db_target.write_bytes(src.read_bytes())
        else:
            subprocess.run(["gzip", "-c", str(src)], stdout=db_target.open("wb"), check=True)
    else:
        subprocess.run(
            f"ddev drush sql:dump --gzip > '{db_target}'",
            shell=True,
            cwd=project_root,
            check=True,
        )

    files_target = out_dir / "files.tar.gz"
    files_src = project_root / "web" / "sites" / "default" / "files"
    with tarfile.open(files_target, "w:gz") as tar:
        if files_src.exists():
            tar.add(files_src, arcname=".")

    app_target = out_dir / "application.tar.gz"
    with tarfile.open(app_target, "w:gz") as tar:
        for item in ("web", "vendor", "composer.json", "composer.lock"):
            p = project_root / item
            if p.exists():
                tar.add(
                    p,
                    arcname=item,
                    filter=lambda ti: None if "sites/default/files" in ti.name else ti,
                )

    lock_file = project_root / "composer.lock"
    manifest = {
        "schema_version": "1.0",
        "snapshot_date": args.snapshot_date,
        "database": {
            "path": db_target.name,
            "sha256": sha256_file(db_target),
        },
        "files": {
            "path": files_target.name,
            "sha256": sha256_file(files_target),
        },
        "application": {
            "path": app_target.name,
            "sha256": sha256_file(app_target),
        },
        "environment": {
            "php_version": args.php_version,
            "drupal_version": args.drupal_version,
            "db_version": args.db_version,
            "composer_lock_sha256": sha256_file(lock_file) if lock_file.is_file() else "",
        },
    }

    manifest_path = out_dir / "manifest.json"
    manifest_path.write_text(json.dumps(manifest, indent=2), encoding="utf-8")
    manifest_hash = sha256_file(manifest_path)

    print(f"Snapshot created at: {out_dir}")
    print(f"Manifest URI: {manifest_path}")
    print(f"Manifest SHA-256: {manifest_hash}")


if __name__ == "__main__":
    main()

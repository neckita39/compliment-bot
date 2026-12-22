"""Deploy a verified source archive to the existing Docker Desktop installation."""

import argparse
import fcntl
import hashlib
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import uuid

ROOT = Path(__file__).resolve().parents[1]
STATE = Path.home() / "Library/Application Support/compliment-bot"
PROJECT = "compliment-bot-runtime"
DB = "compliment-bot-db-1"
NETWORK = "compliment-bot_compliment-bot"


def docker(*args, timeout=45, stdin=None, stdout=subprocess.PIPE):
    # Docker's CLI spawns compose/buildx. A timed-out plugin must not keep deploying.
    command = ["docker", "--context", "desktop-linux", *map(str, args)]
    with subprocess.Popen(command, stdin=stdin, stdout=stdout, start_new_session=True) as proc:
        try:
            output, _ = proc.communicate(timeout=timeout)
        except BaseException:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            raise
        if proc.returncode:
            if output:
                sys.stderr.buffer.write(output)
            raise subprocess.CalledProcessError(proc.returncode, command)
    return output.decode().strip() if output else ""


def compose(plan, *args, timeout=60):
    return docker("compose", "-p", PROJECT, "-f", plan, *args, timeout=timeout)


def check_database():
    fmt = ('{{.State.Running}} {{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}'
           '{{.Name}}{{end}}{{end}} {{range $k, $_ := .NetworkSettings.Networks}}{{$k}} {{end}}')
    if docker("inspect", "--format", fmt, DB) != f"true compliment-bot_db_data {NETWORK}":
        raise RuntimeError("Unexpected database container, volume or network")
    docker("exec", DB, "pg_isready", "-U", "app", "-d", "app")
    workers = docker("ps", "--filter", f"network={NETWORK}", "--filter",
                     "label=com.docker.compose.service=supervisor", "--format", "{{.Names}}")
    if workers and workers != f"{PROJECT}-supervisor-1":
        raise RuntimeError("Another supervisor is connected to the production network")


def verify_cluster(app_result):
    expected = docker("exec", DB, "psql", "-XAt", "-U", "app", "-d", "app", "-c",
                      "SELECT system_identifier FROM pg_control_system()")
    if not expected.isdecimal() or expected not in app_result.split():
        raise RuntimeError("The candidate is not connected to the running bot database")


def backup():
    folder = STATE / "backups"
    folder.mkdir(exist_ok=True)
    path = folder / time.strftime("before-deploy-%Y%m%d-%H%M%S.dump")
    with path.open("xb") as file:
        docker("exec", DB, "pg_dump", "-U", "app", "-Fc", "app", stdout=file, timeout=120)
    with path.open("rb") as file:
        docker("exec", "-i", DB, "pg_restore", "--file=/dev/null", stdin=file, timeout=120)


def base_image():
    context = ROOT / "docker/php"
    digest = hashlib.sha256((context / "Dockerfile").read_bytes() + (context / "entrypoint.sh").read_bytes())
    image = "compliment-bot-runtime-base:" + digest.hexdigest()
    if not docker("image", "ls", "-q", image):
        print("Building the PHP image before switching services")
        docker("build", "--progress=plain", "--tag", image, context, timeout=360)
    return image


def restore_postcards(sha):
    """Keep the source archive small and only download new, verified JPEGs."""
    manifest = (ROOT / "docker/postcards.sha256").read_text().splitlines()
    with tempfile.TemporaryDirectory() as temp:
        if not (ROOT / "public/postcards").exists():
            try:
                docker("cp", f"{PROJECT}-app-1:/var/www/html/public/postcards/.", temp)
            except subprocess.CalledProcessError:
                print("No previous postcard collection available")
        for line in manifest:
            digest, name = line.split()
            if not re.fullmatch(r"public/postcards/(?:winter/|new-year/)?[a-z0-9_-]+\.jpg", name):
                raise ValueError("Unexpected postcard path")
            target = ROOT / name
            source = Path(temp) / target.relative_to(ROOT / "public/postcards")
            if target.is_file():
                if hashlib.sha256(target.read_bytes()).hexdigest() != digest:
                    raise RuntimeError(f"Unexpected local postcard: {name}")
                continue
            data = source.read_bytes() if source.is_file() else b""
            if hashlib.sha256(data).hexdigest() != digest:
                url = f"https://raw.githubusercontent.com/neckita39/compliment-bot/{sha}/{name}"
                data = subprocess.run(["curl", "-fsS", "--max-time", "40", "--retry", "2", url],
                                      check=True, stdout=subprocess.PIPE, timeout=130).stdout
                if hashlib.sha256(data).hexdigest() != digest:
                    raise RuntimeError(f"Postcard checksum mismatch: {name}")
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)


def prepare(plan, sha, volume):
    image = base_image()
    current = docker("inspect", "--format",
                     '{{range .Mounts}}{{if eq .Destination "/var/www/html"}}{{.Name}}{{end}}{{end}}',
                     f"{PROJECT}-app-1")
    if not current.startswith("compliment-bot-code-") or current == volume:
        raise RuntimeError("Expected an independent code volume")
    template = (ROOT / "docker/compose.runtime.yml").read_text()
    plan.write_text(template.replace("__BASE_IMAGE__", image).replace("__CODE_VOLUME__", volume))
    print("Checking the runtime Compose configuration")
    compose(plan, "config", "--quiet")
    print("Verifying postcard collection")
    restore_postcards(sha)
    print("Staging code on a separate Docker volume")
    docker("volume", "create", volume)
    # Stream an allowlist, never mount the Mac checkout or copy its .env into Docker.
    files = ["bin", "config", "docker/supervisor", "migrations", "public", "src", "tests",
             "composer.json", "composer.lock", "symfony.lock"]
    with subprocess.Popen(["tar", "-cf", "-", *files], cwd=ROOT, stdout=subprocess.PIPE,
                          env=dict(os.environ, COPYFILE_DISABLE="1")) as archive:
        docker("run", "--rm", "-i", "--network", "none", "--entrypoint", "/bin/sh",
               "-v", f"{current}:/previous:ro", "-v", f"{volume}:/var/www/html", image,
               "-ec", """
                  tar -xf -
                  # Workers run as www-data, including when a private SSH umask was used.
                  chmod -R a+rX bin config docker migrations public src tests
                  chmod a+r composer.json composer.lock symfony.lock
                  touch .env
                  echo "$1" > .release
                  mkdir -p var/cache var/log
                  chown -R www-data:www-data var
                  cp -a /previous/vendor .
               """, "stage", sha, stdin=archive.stdout, timeout=90)
        if archive.wait(timeout=10):
            raise RuntimeError("Could not package release files")
    # No Supervisor or application entrypoint in the candidate until all checks pass.
    print("Checking dependencies, prompts, polling, postcards and database identity")
    result = compose(plan, "run", "--rm", "--no-deps", "-T", "--env", "COMPOSER_DISABLE_NETWORK=0",
                     "--entrypoint", "/bin/sh", "app", "-ec", """
        composer install --no-interaction --no-progress --no-scripts --optimize-autoloader
        php tests/TelegramPollingTest.php
        php tests/NewYearPromptTest.php
        php tests/PostcardDeliveryTest.php
        php tests/PostcardPickerTest.php
        php tests/PostcardScheduleTest.php
        php bin/console lint:container
        su -s /bin/sh www-data -c 'test -r public/postcards/frog.jpg && php bin/console --version'
        php bin/console --no-ansi dbal:run-sql "SELECT system_identifier::text FROM pg_control_system()
            WHERE current_database() = 'app' AND to_regclass('subscriptions') IS NOT NULL"
    """, timeout=180)
    verify_cluster(result)


def switch(live, candidate, sha):
    def start(plan):
        compose(plan, "up", "-d", "--no-build", "--pull", "never", "--force-recreate",
                "--wait", "--wait-timeout", "150", timeout=200)

    shutil.copyfile(live, live.with_name("previous.yaml"))
    try:
        compose(live, "stop", "--timeout", "25", "supervisor")
        start(candidate)
        for service in ("app", "supervisor"):
            version = docker("exec", f"{PROJECT}-{service}-1", "cat", "/var/www/html/.release")
            if version != sha:
                raise RuntimeError(f"Unexpected {service} version")
        candidate.replace(live)
    except BaseException:
        print("Release failed, restoring the previous containers")
        start(live)
        raise


def deploy(sha, check_only):
    if not re.fullmatch("[0-9a-f]{40}", sha):
        raise ValueError("Expected a complete commit SHA")
    runtime = STATE / "runtime"
    live = runtime / "compose.yaml"
    if not live.is_file() or not (runtime / "bot.env").is_file():
        raise RuntimeError("Expected the runtime manifest and its private bot.env")
    with (runtime / "deploy.lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        check_database()
        volume = f"compliment-bot-code-{sha[:12]}-{uuid.uuid4().hex[:8]}"
        plan = runtime / "candidate.yaml"
        print(f"Preparing and testing {sha} on Docker Desktop")
        try:
            prepare(plan, sha, volume)
            if check_only:
                print("Preflight passed, live containers unchanged")
                return
            print("Verifying a fresh database backup")
            backup()
            check_database()
            print("Switching the app and four workers")
            switch(live, plan, sha)
            print(f"Healthy release: {sha}")
        finally:
            if plan.exists():
                plan.unlink()
                # Only this attempt's staging volume. Docker refuses to remove in-use volumes.
                if docker("volume", "ls", "-q", "--filter", f"name=^{volume}$") == volume:
                    docker("volume", "rm", volume)


if __name__ == "__main__":
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sha")
    parser.add_argument("--check", action="store_true", help="Run preflight without switching services")
    args = parser.parse_args()
    deploy(args.sha, args.check)

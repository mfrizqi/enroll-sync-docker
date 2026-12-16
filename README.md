# Enrolment Sync

Loads student enrolments exported by a student information system (SIS) as CSV into PostgreSQL.
One import core (`src/Core`) is shared by a web UI, a CLI and a small HTTP API, so all three make identical decisions.

Flow: upload, parse, validate, diff preview, apply. Nothing is written until you apply.

- Backend: PHP 8.4, PostgreSQL 16, no third-party runtime dependencies
- Frontend: React + TypeScript (Vite)
- Design notes and every judgement call: see [DECISIONS.md](DECISIONS.md)

## Prerequisites

Docker with Compose. Nothing else is needed on the host.

## Start

```bash
docker compose up --build
```

This starts PostgreSQL, installs PHP dependencies, creates the schema (idempotent) and serves:

| What | Where |
|---|---|
| Web UI | http://localhost:5173 (first start runs `npm install`, give it a minute) |
| HTTP API | http://localhost:8080/api/health |

## Web UI

1. Upload a CSV. The file is checked, not imported.
2. Review: filter by action, reason or email. Download `rejects.csv` for rows that need fixing.
3. Apply the import, then read the result.

## CLI

Run inside the `api` container:

```bash
docker compose exec api php bin/sync create-schema
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run          # readable text
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv                    # applies
```

| Option | Meaning |
|---|---|
| `--file <csv>` | Required. |
| `--dry-run` | Classify only. Never writes to the database. |
| `--format=json\|text` | Default `text`. |

`--dry-run --format=json` prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}` on stdout and nothing else.
Exit codes: `0` ok, `1` failed (file, database or configuration), `2` invalid arguments.
Applying with `--format=json` prints `{"summary":{...}}`.

## HTTP API

| Method and path | Purpose |
|---|---|
| `POST /api/previews` | Multipart field `file`. Returns the preview summary and an id. |
| `GET /api/previews/{id}` | Summary for a preview. |
| `GET /api/previews/{id}/rows?action=&reason=&q=&page=&per_page=` | Filtered, paged rows. |
| `POST /api/previews/{id}/apply` | Applies the exact file that was previewed. |
| `GET /api/previews/{id}/rejects.csv` | Rows that need fixing. |

Errors are JSON: `{"error":{"code":"...","message":"..."}}`.
Previews are kept for 24 hours.

## Tests

```bash
docker compose exec api vendor/bin/phpunit                  # everything
docker compose exec api vendor/bin/phpunit --testsuite unit # no database needed
cd web && npm run typecheck && npm run build                # frontend
```

Integration tests create and drop their own throw-away databases, so they never touch your data.
They need `DB_*` variables (already set inside the `api` container) and a database user allowed to run `CREATE DATABASE`.

## Configuration

All settings come from environment variables. `docker-compose.yml` supplies development defaults.

| Variable | Default | Used by |
|---|---|---|
| `DB_HOST` | required | api, CLI |
| `DB_PORT` | `5432` | api, CLI |
| `DB_NAME` | required | api, CLI |
| `DB_USER` | required | api, CLI |
| `DB_PASSWORD` | empty | api, CLI |
| `LOG_PATH` | `var/log/sync.log` | JSON-lines log. Set to empty to disable. |
| `STORAGE_PATH` | `var/storage` | Uploaded files and previews. |
| `API_PROXY` | `http://localhost:8080` | Vite dev server proxy target. |
| `PHP_CLI_SERVER_WORKERS` | `4` in compose | Parallel requests on the built-in server. |

## Layout

```
src/Core            parsing, validation, normalisation, classification (no I/O except the CSV file)
src/Infrastructure  PostgreSQL access, applier, preview storage, config, logging
src/Cli, src/Http   thin adapters
db/schema.sql       schema
web/                React UI
tests/              unit and integration tests
```

## How large files are handled

The CSV is streamed. Planning makes two passes over the file and keeps one small hash entry per distinct email and course
(not per row), plus one chunk of 1000 rows. Stored data is looked up once per chunk, and writes are batched upserts.
A 200,000 row file is applied under `memory_limit=128M` with a peak of about 45 MB in about 21 seconds (measured).


## Sample data

- `sample/enrolments_sample.csv`: the sample export.
- `sample/enrol_mock_dirty.csv`: a 200 row mock file with messy data. (Not uploaded to repository)
- `sample/gen.php`: generates a large file of valid, unique rows to test volume and memory, not edge cases.

```bash
docker compose exec api php sample/gen.php 200000 sample/big.csv
docker compose exec api php -d memory_limit=128M bin/sync import --file sample/big.csv
```

The second command writes to the database. Do not commit `sample/big.csv`.
# DreamCover Vector Studio

Open Create → Vector at /vector. Choose Try sample for a local six-layer scene, or describe an illustration. The prompt accepts up to four JPEG, PNG or WebP references (8 MB each, 4096 pixels per side). A reference is flattened on white and saved as a JPEG with its longer side capped at 1536 pixels. Keep the original elsewhere if you need it later.

Each prompt creates a run. The server reserves a single OpenRouter call per prompt. Approving the script only runs Python. Rendering and errors never start another model call. Send a new prompt to change or repair the result. Each successful drawing becomes a version. Choosing an older version before prompting branches from its saved Python source. Up to twelve previous requests and the most recent six references in that branch accompany the active program and preview. A manual edit creates a version without using OpenRouter.

## Host setup

Use the existing Laravel application and database. PHP needs GD with JPEG, WebP and PNG support, ZipArchive and proc_open. Set the upload and post limits to accommodate all four files. Use Python 3.11 or later with pip and venv. Keep the application root private and point Apache at public/.

Linux example from the repository root:

```sh
python3 -m venv storage/vector-venv
storage/vector-venv/bin/python -m pip install -r vector/requirements.txt
php artisan migrate --path=database/migrations/2026_12_14_000000_create_vector_studio_tables.php --force
php artisan migrate --path=database/migrations/2026_12_14_000001_add_call_usage_to_vector_runs.php --force
php artisan migrate --path=database/migrations/2026_12_14_000002_add_script_review_to_vector_runs.php --force
php artisan migrate --path=database/migrations/2026_12_14_000003_move_vector_sources_to_files.php --force
```

Set VECTOR_PYTHON to the full path of storage/vector-venv/bin/python in the production environment. Use the existing OPEN_ROUTER_API_KEY, AWS_BUCKET=dreamcover, region and private S3 credentials. The service needs object read and write access under vectors/. Keep local development and production namespaces separate when sharing the same bucket. Configure an appropriate provider spending limit separately. After changing secrets or code, refresh Laravel configuration and restart the worker.

On Windows the default interpreter is storage/framework/testing-vector-env/Scripts/python.exe. Recreate it from the project root with:

```powershell
python -m venv storage/framework/testing-vector-env
storage/framework/testing-vector-env/Scripts/python.exe -m pip install -r vector/requirements.txt
```

## Python execution

Use the same virtual environment for the host renderer and generated programs. Set VECTOR_RUNNER_USER_IDS to a comma-separated list of trusted numeric user IDs in .env. The default is empty. Only listed accounts can generate and approve scripts for their own projects. Refresh cached configuration and restart the worker after changes.

Each new Python response is checked before execution. The worker auto-renders a limited set of stdout-only scripts using print or sys.stdout.write, common string and container operations, functions, loops, math, random, colorsys and selected XML/HTML helpers. The checker compiles the same inspected syntax tree with a restricted namespace in a separate Python child, without staging reference files. An audit hook blocks file opens, further imports and other external operations. This is a conservative filter, not OS isolation.

File reads (including ref1.jpg), writes, unrecognized imports or calls, dynamic operations and scripts without recognizable stdout output require manual review. Some harmless programs may also need review. Review later keeps it pending. Reject ends the run. Approve and run permits only the displayed source for this call. Existing editor operations validate geometry without executing generated source.

Native execution is not a sandbox. Use a dedicated, least-privileged worker account, restrict file and network access at the OS level and keep secrets outside its reach where possible. The child gets a temporary working directory, a minimal environment, a 20-second timeout and output limits. Linux adds CPU and memory limits. Review the full source before approving. Account access permits execution with the worker's permissions.

## Worker

The worker saves each OpenRouter generation ID and reported USD cost in vector_runs.call_usage. Standard calls use usage.cost. BYOK calls use cost_details.upstream_inference_cost or the sum of both upstream components. The project total includes historical review calls and any reported costs from failed attempts. Missing usage makes the total partial or unavailable.

Run one worker on a two-vCPU host. It polls vector_runs independently from the global queue configuration. The web process also uses Python when saving manual edits. Give the worker and Apache access to the same storage directory. Example Supervisor configuration for a deployment at /var/www/dreamcover-art:

```ini
[program:dreamcover-vector]
directory=/var/www/dreamcover-art
command=/usr/bin/php artisan vector:work
user=vector-worker
autostart=true
autorestart=true
numprocs=1
stopwaitsecs=1800
redirect_stderr=true
stdout_logfile=/var/www/dreamcover-art/storage/logs/vector-worker.log
```

On Windows run php artisan vector:work in a dedicated console. For one queued run use php artisan vector:work --once. An interrupted run with no progress for 20 minutes is marked failed when the worker polls again. Reuse the last successful version to continue. HTTP 403 with a spending limit message means the OpenRouter key needs available budget.

## Storage and editor

MySQL stores project and run history, approvals, and file metadata including keys, checksums and backup status. Each version has a .py script, .scene.json document, .svg, .eps, .eps.svg proof and .png in storage/app/vectors/{user}/{project}/, backed up to the same relative keys on S3. The project name becomes a safe filename stem. Duplicate stems get -1, -2 and so on across all formats. The worker stages scripts under review/ and removes the draft after rejection or successful rendering. Download all includes the script and scene alongside each version's three artwork formats.

Before upgrading existing projects, finish pending reviews and jobs, pause the worker and disable new submissions. Ensure S3 is available. Migration 000003 verifies local and S3 copies before retiring the old filenames and removing the code and scene columns. This data migration is one-way. Use matching backups for a downgrade.

The browser accesses them only through authenticated project routes. Clear local files checks SHA-256 for every cloud copy before deleting any of the tracked local files. It leaves the history and S3 intact. Retry backup handles a failed upload. All exports are RGB. The EPS tab shows a browser proof from the same normalized curves and gradients written to the Level 3 EPS. It does not execute PostScript.

Each drawing response is a complete art.py that prints an SVG. Only manually approved scripts receive reference JPEGs (up to six, ref1.jpg through ref6.jpg) in their temporary working directory. The next call receives the saved source, preview and requested changes. If rendering fails, the next prompt on the same base version includes the previous failed script, error and references. Failed scripts remain local until Clear local files removes them. The PY download contains untrusted generated code. Inspect it before running it. Scripts that read JPEGs require the matching references.

The renderer accepts up to 250,000 path characters and 20,000 drawing operations per shape, with 2,000,000 path characters and 120,000 drawing operations across at most 1,000 shapes. Arc paths retain simple translation and uniform scaling. EPS export still counts the expanded curves. Script SVG output and editor scene requests each have a 3 MiB limit.

The host parses SVG into editable paths, validates geometry, and rebuilds SVG, EPS, proof and PNG from it. Use paths, standard shapes, groups and two-stop user-space linear gradients. Text should be outlined. Raster embedding, scripts, clipping, masks, filters and transparency are unsupported. A manual save serializes the edited artwork as a self-contained Python print statement. Branch from the original version to keep its procedural functions. Nodes edits absolute M, L, C, Q and Z commands on short paths. Other paths can be edited as SVG path data. Select a layer to adjust colors, stroke, scale, position or order. Save a version before prompting.

## OpenRouter debug logs

Each new API attempt writes two private JSON files under storage/app/vectors/{user}/{project}/llm/. For example, kissing1-run-8-call-1.request.json contains the endpoint and the actual JSON payload in body, including the system prompt, source, reference JPEGs and preview data URLs. The corresponding .response.json has status, duration_ms and the provider body before script extraction. For a transport failure it contains an error and a null status. Both files identify the run, call, base version and UTC timestamp. A request without a response file may indicate an interrupted worker or a log write failure.

Treat these logs as sensitive. HTTP headers are omitted and the configured API key is redacted. The logs remain local, outside S3 and downloads. Clear local files permanently removes the project's debug logs after backup checks pass. There is no automatic rotation. Monitor free space because inline images are repeated in each request. The worker logs a warning if writing a trace fails and continues processing the call.

## Verification

Run php artisan test --filter=VectorStudioTest with the configured Python environment. Tests require SQLite in memory and use isolated storage and simulated OpenRouter responses. They exercise the renderer, references, script approval, the single-call limit, provider errors, cross-user isolation, backup checks, S3 fallback and ZIP contents.

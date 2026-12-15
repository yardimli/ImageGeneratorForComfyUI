# Local Studio at dreamcover.art

Local Studio uses the Visual Story Game (VSG) Ubuntu hub for generation. The Windows worker polls a single authenticated queue. There is no inbound Windows service to expose. Dreamcover users own projects independently of VSG accounts. The hub stores relay inputs and its own copy of the finished result. Shared queue position counts waiting jobs including the current one, with the running job excluded.

## 1. Visual Story Game hub

Deploy the VSG changes first. Back up your database, then run:

```sh
php artisan migrate --force
php artisan optimize:clear
php artisan queue:restart
php artisan videos:token relay dreamcover-art
```

Use the exact credential name shown for the worker's Dreamcover label. Issue it once. Reissuing rotates the secret. Put the resulting token only in Dreamcover's server environment. Keep the hub in hub mode and retain its existing AWS_BUCKET_FOLDER and CLOUDFRONT_URL. The authenticated GET /api/video/relay/catalog endpoint serves display settings and versions without workflow node bindings. Allow the relay to submit multipart requests with all frames and references through PHP and the proxy.

## 2. Windows

Update the worker checkout, including worker/ and comfyui/. Restart the existing worker with its current VIDEO_SERVER_URL, worker credential and S3 output settings. Use the same bucket and folder for both sites.

```powershell
worker\.venv\Scripts\python.exe -m pip install -r worker\requirements.txt
worker\.venv\Scripts\python.exe worker\video_worker.py
```

## 3. Dreamcover

Set these values in the Laravel .env, replacing the example URL, folder and secrets as appropriate.

```dotenv
APP_URL=https://dreamcover.art
LOCAL_STUDIO_ENABLED=true
LOCAL_STUDIO_HUB_URL=https://vsg.playground.computer
LOCAL_STUDIO_RELAY_TOKEN=
LOCAL_STUDIO_BUCKET_FOLDER=comfyui
LOCAL_STUDIO_CLOUDFRONT_URL=https://example.cloudfront.net
OPEN_ROUTER_API_KEY=
REPLICATE_API_TOKEN=
```

Use the hub's exact folder and an HTTPS CloudFront hostname without the folder. Dreamcover fetches generated media from CloudFront using the SHA-256 filename and verifies it before storing a local project copy. No additional AWS write credentials are needed. The application leaves shared bucket objects intact on project deletion. Manage retention on the bucket and hub separately. Reference inputs stay on the authenticated application and worker routes. They never go through the output bucket.

Install PHP GD with WebP support and ZIP. Allow 20 MiB per upload plus request overhead. Make storage writable to the web and queue users. The new UI uses public/js and public/css alongside Vector Studio. Include those files and the normal Vite build in deployment.

```sh
php artisan optimize:clear
php artisan migrate --force
php artisan queue:restart
php artisan queue:work local-studio --queue=local-studio --sleep=2 --timeout=300 --tries=0
```

Keep the last command running under your service manager, with the Laravel directory as working directory. Start with one process. The independent database queue uses the local_studio_queue table, a 360-second retry interval and delayed polling. Allow at least 360 seconds on shutdown. Run migrations on the default application database. There is no need to change QUEUE_CONNECTION. Turning the feature flag off hides the menu and blocks the routes. Let active jobs finish before disabling, including any signed upscale source URLs.

### Shared storage on Ubuntu

For a queue running as `ubuntu` and PHP-FPM running as `www-data`, verify `id ubuntu` includes `www-data`. Set `LOCAL_STUDIO_GROUP=www-data` in Dreamcover's .env. Leave it blank on Windows. Keep `umask 0007` at the start of the ubuntu crontab command. Preserve the setgid bit when deploying. Avoid recursive chmod across storage.

From the Dreamcover root, with jobs idle, repair existing files once. The leading 2 on directories makes children inherit the group. Only apply these commands to Local Studio's private storage.

```sh
sudo mkdir -p storage/app/local-studio
sudo find storage/app/local-studio -type d -exec chgrp www-data {} + -exec chmod 2770 {} +
sudo find storage/app/local-studio -type f -exec chgrp www-data {} + -exec chmod 0660 {} +
php artisan config:clear
php artisan queue:restart
```

Test from the same directory as ubuntu. Both users must be able to traverse the parent directories.

```sh
(
    set -eu
    umask 0007
    d=$(mktemp -d "$PWD/storage/app/local-studio/.check-XXXXXXXX")
    chmod 2770 "$d"
    printf worker > "$d/output"
    sudo -u www-data sh -ec 'umask 0007; cat "$1/output" > "$1/preview"' sh "$d"
    cmp "$d/output" "$d/preview"
    stat -c '%A %U:%G %n' "$d" "$d/output" "$d/preview"
    unlink "$d/output"
    unlink "$d/preview"
    rmdir "$d"
    echo 'Shared storage OK'
)
```

If this fails, inspect `namei -l "$PWD/storage/app/local-studio"` and check the actual PHP-FPM pool user and the running worker's groups. If a file is genuinely absent, changing permissions cannot restore its contents.

## 4. Smoke test

1. Sign in and open Create â†’ Local Studio. Create a project, generate four images and confirm four separate runs. Queue a VSG job too and check the Windows log for both origins.
2. Try an edit with ordered references, then make a video with one result as its first frame. Check that a second active video in another project is blocked for the same user.
3. Check the CloudFront copies and local gallery. Try a full preview, a ZIP download and project isolation with a second account. Results in Local Studio do not create main Gallery prompt records.
4. Prompt writing uses the configured OpenRouter account. Sending reference images requires opting in with a vision model. Gallery upscaling uses Replicate and the signed-in user's active settings or Gallery fallback. Replicate needs public HTTPS access to a temporary signed Dreamcover source URL. Both providers may bill the configured accounts. Local ComfyUI renders do not debit Dreamcover credits.
5. For transfer failures, Resume checks the same remote job. Retry starts a new render after failure or cancellation. Check Replicate directly before repeating an unconfirmed upscale. The model catalog is cached for five minutes.

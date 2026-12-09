# asyncassembly

Nextcloud app that stops large desktop-client uploads from failing behind Cloudflare (or any proxy with a short timeout).

This is a workaround until Nextcloud handles it itself. The upstream discussion is in [nextcloud/server#31259](https://github.com/nextcloud/server/issues/31259).

In production behind Cloudflare Free since December 2026. A 26 GB upload took 7 minutes to join and a 45 GB one 13 minutes. In both cases the final `MOVE` was answered within 0.2 s, and the files on the server match the local ones.

## The problem

The desktop client uploads a big file in 100 MB chunks, then sends one final `MOVE` that makes the server join them. For a 26 GB file that takes about 7 minutes. Cloudflare Free cuts any request off after about 100 s (HTTP 524). The server keeps joining in the background, but the client thinks it failed. It uploads everything again, then deletes the chunks while a second join is still running, and the file ends up as 0 bytes. See nextcloud/server#63071.

## What the app does

For desktop-client uploads of 1 GiB or more, the final `MOVE` is answered at once with `202 Accepted` and an `OC-JobStatus-Location` header pointing at `/apps/asyncassembly/status/<upload id>`. The desktop client already supports this (`PollJob` in `src/libsync/propagateupload.cpp`): it polls that URL every 5 s and saves the poll in its sync database, so polling survives a client restart. Each poll is a short request, so Cloudflare never times out.

After the 202 is sent (`fastcgi_finish_request()`), the same PHP-FPM worker runs Nextcloud's normal chunk-join code (`ChunkingV2Plugin` / `ChunkingPlugin`) and records the result. Nothing about how files are joined or stored changes.

Safety rules while a join is running:

- The worker holds an exclusive lock on the upload (a `flock` on a small file in Nextcloud's temp directory) for the whole join. Every final `MOVE` needs that lock, so only one join per upload can ever run. Chunk uploads, chunk deletes and polls take it shared, so they never block each other, only a join.
- A repeated `MOVE` for the same upload, destination and size gets the same poll URL. Any other `MOVE`, chunk `PUT` or `DELETE` on that upload gets `423 Locked`, so no client request can change or remove the chunks mid-join.
- The job is stored in the database, so a Redis restart or an app/server update doesn't lose it.
- If the PHP worker dies (FPM restart, OOM kill, fatal error, reboot), the operating system drops its lock and the next poll reports "interrupted" instead of polling forever. The client then retries from the chunks it already uploaded.
- `finished` is only reported when Nextcloud's MOVE really completed and the file has the size the client announced. Anything else is reported as an error, so the client retries rather than recording a bad file as synced.
- Errors Nextcloud reports instantly (missing chunks, sizes that don't add up, quota, destination is a folder) are still returned synchronously, as the client expects.

Uploads under 1 GiB, web and mobile uploads, servers without PHP-FPM and servers with object storage (S3) as primary storage behave exactly as before.

## Before installing, check

1. **PHP-FPM**: the server must run PHP through PHP-FPM, not mod_php. Apache + PHP-FPM (in production) and nginx + PHP-FPM (test suite) both work. Without PHP-FPM, the app stays inactive.
2. **PHP-FPM `request_terminate_timeout_track_finished`**: leave it at its default (`no`). With the default, PHP-FPM's kill timeout stops applying once the 202 has gone out, so a long join isn't cut off. If it's `yes`, `request_terminate_timeout` must be 0 or 3600+.
3. **PHP-FPM `pm.max_children`**: each running join occupies one PHP-FPM worker for its whole duration (stock Nextcloud does the same). A desktop client uploads up to 3 files in parallel, so keep at least 3 workers per user who uploads big files at the same time, plus room for normal traffic.

## Install

The folder must be named `asyncassembly`, the app id:

```sh
sudo -u www-data git clone https://github.com/struk3lj/nextcloud-asyncassembly.git /var/www/nextcloud/apps/asyncassembly
sudo -u www-data php /var/www/nextcloud/occ app:enable asyncassembly
```

To update, run `git pull` in that folder.

## Test on the real server before trusting it

1. On a Mac with the desktop client, make a 2 GB dummy file in the synced folder: `mkfile 2g ~/Nextcloud/asyncassembly-test.bin`.
2. Let it sync. The client's log (`~/Library/Containers/com.nextcloud.desktopclient/Data/Library/Preferences/Nextcloud/logs/`) should show:
   - the final `MOVE … /.file` finishing with status OK (202) within a second or two
   - `GET …/apps/asyncassembly/status/<id>` every 5 s, answered with `{"status":"started"}`
   - then `{"status":"finished", …}` and `Completed propagation of "asyncassembly-test.bin" … Success`
3. In the Apache access log, that MOVE should take about a second, not minutes. That confirms Apache releases the request.
4. In the web UI, check that the file is exactly 2,147,483,648 bytes.
5. Then try a real large file, keeping the local copy until the server copy's size matches.

If something fails, look in `nextcloud.log` for `asyncassembly`.

## Roll back

```sh
sudo -u www-data php /var/www/nextcloud/occ app:disable asyncassembly
```

Everything goes back to stock behaviour immediately. A client that was polling gets a 404, drops the poll and retries the upload on its next sync.

Only disable it while no join is running. A join that is still running when the app is disabled loses its protection, and the client's retry can race it, which is the original bug. To check, `sudo lsof -n 2>/dev/null | grep asyncassembly-` must print nothing. (Use `lsof` rather than looking in `/tmp`: with systemd's `PrivateTmp`, PHP-FPM's `/tmp` is not the `/tmp` you see in a shell.)

## Upgrades

`info.xml` allows Nextcloud 33–35. On an upgrade to 36, Nextcloud disables the app, which is safe but brings the Cloudflare problem back until the app is re-tested and `max-version` raised. Re-test after desktop client upgrades too: the app relies on the client's 202 polling support (ownCloud heritage, rarely exercised upstream).

## Tested

In production on Nextcloud 35.0.3 (Apache + PHP-FPM) behind Nginx Proxy Manager and Cloudflare Free, with Nextcloud Desktop 35.0.5 on macOS. See the numbers at the top.

The end-to-end suite in `tests/e2e/test-all.sh` runs on stock Nextcloud 35.0.3 (`nextcloud:35.0.3-fpm` Docker image, Redis, nginx), behind an nginx proxy with a 3 s read timeout standing in for Cloudflare. The client was `nextcloudcmd` from Nextcloud Desktop 35.0.5 (same upload code as the desktop app), plus raw WebDAV requests with the desktop user agent for the race cases.

| Test | Result |
|---|---|
| App disabled, 4 GB upload | `MOVE` gets 504 after 3 s while the server keeps joining: the original bug |
| 4 GB new file | 202 at once, polled every 5 s, finished; size and SHA1 identical |
| Sync again with no changes | nothing uploaded; mtime preserved |
| Overwrite the 4 GB file | same file ID kept, old version in Versions, SHA1 identical |
| 300 MB file | normal synchronous path, no polling |
| Client killed while polling, then restarted | resumed polling, no re-upload, SHA1 identical |
| Server can't write the target folder | clean error to the client, no partial file, local file untouched; succeeds on retry once fixed |
| Server log | no "headers already sent" warnings |
| Two MOVEs sent at the same instant | one join; the other gets the same poll URL or 423 |
| Second MOVE while joining | same poll URL at once, still only one join |
| MOVE of the same upload to another name, or from a non-desktop client, while joining | refused with 423 |
| DELETE of the chunk folder, or a chunk PUT, while joining | refused with 423 |
| Parallel chunk DELETEs (client resuming an upload) | all succeed, no 423 |
| Redis wiped while joining | job still found, finishes, file identical |
| Another user polls the job | 404 |
| PHP-FPM workers killed (SIGKILL) mid-join | next poll says "interrupted", nothing published |
| Retry after the killed join | joins again from the kept chunks, file identical |
| Chunk sizes don't add up | synchronous 400 on the MOVE, no job created |

To run the suite, you need macOS with Docker (or OrbStack) and the Nextcloud desktop app installed: `zsh tests/e2e/test-all.sh`. It needs about 20 GB of free disk space and 20 minutes, and prints PASS or FAIL for each case.

Not tested: object storage (S3) as primary storage, where the app stays inactive, and Nextcloud versions other than 35.

## Limits

- The 1 GiB threshold is a constant in `lib/Dav/AsyncMovePlugin.php`.
- Two *different* uploads of the same file at the same time (e.g. two computers) are handled by Nextcloud's normal file locking; the loser gets an error through the poll.
- The lock is a file in the local temp directory, so the app assumes a single app server (no load-balanced web nodes).
- An error reported through the poll (for example the destination is locked) doesn't make the client throw away its uploaded chunks; it retries the same join on later syncs, with its usual back-off. Errors that mean the chunks are bad (missing chunks, wrong sizes) still come back synchronously, so those resets work as before.
- A join that hangs forever inside Nextcloud (e.g. a stalled storage mount) keeps its lock, so the client keeps polling. Stock Nextcloud would hang the same way, only behind a timeout. Restarting PHP-FPM ends it; the next poll says "interrupted" and the client retries. The same applies if a program started during the join (e.g. an antivirus scanner) outlives the worker: it inherits the lock until it exits.
- Nextcloud's daily cleanup of abandoned uploads deletes chunk folders that haven't changed for 24 h, directly on disk. If a client finishes an upload more than a day after its last chunk, that cleanup could in theory remove the chunks mid-join. The join then fails and the client re-uploads. Stock Nextcloud has the same gap.
- The client never sends a chunk `PUT` for an upload after its final `MOVE`, so the app only blocks chunk changes once a join has started. A `PUT` already in flight when the `MOVE` arrives isn't covered.
- After a worker is hard-killed mid-join, Nextcloud's own lock on `<file>.upload.part` stays until it expires (`filelocking.ttl`, default 1 h). Until then the client's retries get "locked" and it keeps retrying. Stock Nextcloud behaves the same after a killed worker. The leftover `.part` file is cleaned up by Nextcloud's background jobs.
- There's no extra checksum check of the joined file beyond the size check. The client compares checksums on its next sync.
- Stock Nextcloud doesn't check the joined length before publishing the file. Nextcloud checks free space before the join starts. If a join came out short anyway (disk error), the file would already be in place when the app's size check reports the error; the client then uploads it again. The app's locking removes the known cause (chunks deleted mid-join).
- The app relies on Nextcloud internals (`ChunkingPlugin`/`ChunkingV2Plugin` handling `beforeMove`, Sabre's public `$sapi`), so re-test after every Nextcloud upgrade.

# Plan: Rebuild staticforge-s3 for StaticForge 3.4

Status: revision 3. Phases 0 to 9 are done; section 7 describes the code as built, and section 9 records what the end-to-end run found. What remains is the release (section 10). The owner decisions in section 2 are final; do not reopen them.

Read `CLAUDE.md` first, then the core files it lists. Do not guess a core signature: open the file.

---

## 1. What this package does

`calevans/staticforge-s3` (feature name `S3MediaOffload`) lets a StaticForge site keep designated media, for example `mp3` and `mp4`, in an S3 bucket instead of in the repository and on the web server.

- The author drops a file under `content/` and references it by its normal site path, for example `/assets/audio/episode-12.mp3`.
- The file is pushed to S3 and verified. It is then recorded in a manifest that is committed to the repo, and the local copy is deleted.
- From then on, every build renders that reference as the S3/CDN URL. Source files are never edited.

## 2. Decisions (from the owner interview)

| # | Decision |
|---|----------|
| D1 | Media lives only in S3, and only designated media. Designation is a list of file extensions in YAML. Anything else is untouched. |
| D2 | Config can live in its own file. Core 3.4.1 deep-merges every `siteconfig.d/*.yaml` over `siteconfig.yaml` (`../staticforge/src/Core/Config/SiteConfigLoader.php`). The package ships an example meant for `siteconfig.d/s3.yaml`. |
| D3 | Content keeps local paths. The build rewrites them to S3 URLs in the rendered output and in frontmatter. No command edits content. |
| D4 | Files reach S3 two ways: the explicit `media:upload` command, and automatically during `site:upload`. |
| D5 | After a verified upload, the local source file is always deleted. `media:upload --keep` is the only opt-out, and it lasts only until the next upload run. |
| D6 | A reference renders as S3 once its file is uploaded. During a `site:upload` run the feature detects the deploy and also renders S3 URLs for files about to be uploaded. Deploy detection reads the command line. |
| D7 | URLs use a configurable `public_url` (a CDN or custom domain), falling back to the bucket URL. No ACL is sent unless `acl` is configured. |
| D8 | Commands: `media:upload`, `media:download`, `media:status`, `media:prune`. There is no `media:remove`. |
| D9 | The scaffolded test site in this repo is deleted. End-to-end verification runs in a throwaway StaticForge 3.4 site outside the repo. |

## 3. Constraints

- StaticForge core (`../staticforge`) and `vendor/` are read-only. Work through existing hooks only.
- PHP 8.5. No Node, Python, frameworks, or database.
- No new Composer packages. The installed set (Phase 1) is final. If anything else seems necessary, stop and ask the owner.
- Credentials come only from `.env`: never from YAML, never logged, never committed.

## 4. Verified facts about core 3.4.1 and the podcast package

The architect confirmed all of these against the source.

### Core

1. **Feature contract.**
   - `register(EventManager)` only.
   - Listeners are public methods marked `#[EventListener('NAME', priority: N)]`. Each takes one typed event and returns void. Lower priority numbers run first (`Core/EventManager.php`).
   - `FeatureFactory` autowires constructor parameters typed `Container`, `Log`, or any class it can construct.
2. **Registration runs on every CLI call, once per process** (`FeatureManager::loadFeatures()` guards against a second load). Nothing heavy belongs in the constructor or `register()`.
3. **Commands.** Added in a `CONSOLE_INIT` listener with `$event->application->addCommand()`. Use Symfony Console 8 with `#[AsCommand]`. `bin/staticforge.php` fires `CONSOLE_INIT` before `$app->run()`, and `Application::find()` works before `run()`.
4. **Container variables:** `app_root`, `SOURCE_DIR`, `OUTPUT_DIR`, `SITE_BASE_URL`, `site_config`, `TMP_DIR` (optional).
   - `site:upload` overwrites `OUTPUT_DIR` and `SITE_BASE_URL` after `CONSOLE_INIT` and never restores them.
   - `$_ENV['SITE_BASE_URL']` keeps the canonical value.
5. **What reaches the build output.**
   - `TemplateAssets` copies theme assets, then `SOURCE_DIR/assets/**`, into `OUTPUT_DIR/assets/**` at `POST_LOOP` priority 100. A copy failure is logged and the build continues, which can leave a partial file behind.
   - Media outside `assets/` reaches the output only if the podcast package publishes it (below).
6. **`UPLOAD_CHECK_FILE`** (`Services/Upload/SiteUploader.php`, `Core/Events/UploadCheckFileEvent.php`):
   - Fires once per file in the build output, including during `--test`.
   - Fields: `path`, which is `substr(localPath, strlen(inputDir) + 1)`, plus `localPath`, `targetPath`, `currentHash`, `remoteHash` and `shouldUpload`. Listeners can set `skipUpload` and `handled`.
   - The event has no dry-run flag and core has no deletion hook.
   - The first event fires after `generate()` has fully finished (including the podcast's `POST_LOOP` publish) and before the first SFTP upload.
   - `EventManager::fire()` does not catch exceptions. `UploadSiteCommand` catches `\Exception` only: it prints the message, returns FAILURE, writes no SFTP manifest, and removes the temp dir. Anything that is not an `\Exception` escapes uncaught.
   - Both `handled` and `skipUpload` record the path in the SFTP manifest. A path that was handled before and is not reported on a later run is treated as stale, and core deletes it remotely.
   - The SFTP connection is already open while this hook runs.
7. **`site:upload` always re-renders** into a temp dir in the same process, then walks the result.
8. **No console event dispatcher.** The only way to learn the command and its flags is `$_SERVER['argv']`.
9. **Render events.**
   - `RenderEvent` is mutable.
   - `MARKDOWN_CONVERTED` carries the body HTML, and its metadata is copied back into the render event.
   - Feed collectors read at `POST_RENDER` priorities 100 to 120.
10. **`PathGuard`** provides `resolveInside()` (throws) and `relativeTo()`.
11. **A second `Application::generate()` in one process throws**: CacheBuster calls `setVariable('build_id')`, which cannot be set twice. Render at most once per process.
12. **Core does not enforce `getRequiredEnv()`.** Only `audit:config` reads it.

### Podcast package (`../staticforge-podcast`)

- **`PRE_RENDER` 50** reads `audio_file` / `video_file`.
  - The value is treated as a **path relative to `SOURCE_DIR`**: leading slashes are stripped, there is no URL decoding, and no base path is applied (`EpisodeMediaService.php:216-219`). This also applies outside `assets/`, for example `/audio/ep001.mp3`.
  - **Local file:** the package stages and ID3-tags it. It sets `audio_url`/`video_url` as `/` plus the relative path (no base path), `media_type`, `media_length`, and `itunes_duration` if absent. At `POST_LOOP` 110 it publishes the **tagged** copy to `OUTPUT_DIR` at the same relative path.
  - **`https://` value:** no inspection. Length comes from `audio_size`/`video_size`, type from `audio_type`/`video_type`, and duration only from `itunes_duration`.
  - **Failures** are logged and swallowed. A file that cannot be inspected or tagged is not published.
- **The feed enclosure** uses an absolute `audio_url` as is and otherwise prefixes `SITE_BASE_URL`.
- **Show notes** are captured at `MARKDOWN_CONVERTED` 900.
- **The tagging cache** is keyed on source mtime, size and a metadata hash. Re-tagging a restored file is not guaranteed to be byte-identical.

## 5. Repo audit

Already done in Phase 1:

- The 1.18 scaffold, `.opencode/`, `AGENTS.md`, the old refactor doc and the old `src/` and `tests/` code are deleted.
- `composer.json` and the tooling are copied from the podcast package. Resolved versions: `eicc/staticforge` 3.4.1, `aws/aws-sdk-php` 3.406.0, `symfony/console` 8.1, `phpunit` 10.5, `phpstan` 2.3, `shipmonk/dead-code-detector` 0.13.5, `phpcs` 4.0.4.
- `composer check` passes on an empty `src/`.

Defects in the old code, recorded so none are carried over:

- **Fatal half-migration.** `register()` used an undefined `$container`, the old listener array, handlers with the v1 signature, and `Application::add()`. It also built the S3 client eagerly, on every CLI call.
- **Missing core features.** It never listened to `UPLOAD_CHECK_FILE` and never rewrote anything.
- **`media:upload`** uploaded everything, including CSS and JS. It forced the `public-read` ACL, sent no content type, did no change detection, and reported success even when uploads failed.
- **`media:download`** downloaded the whole bucket into memory, wrote to object-key paths without validating them (path traversal), and regex-edited the Markdown.
- **Tests** reached into private state with reflection.

Kept from the old package: `LICENSE`, `CODE_OF_CONDUCT.md`, the package and feature names, the namespace, the env var names (`S3_BUCKET`, `S3_REGION`, `S3_ACCESS_KEY`, `S3_SECRET_KEY`, `S3_ENDPOINT`), the `s3_offload` YAML key, and the names `media:upload` and `media:download`.

## 6. Behaviour specification

### 6.1 Configuration

The block goes in `siteconfig.yaml` or in `siteconfig.d/s3.yaml`:

```yaml
s3_offload:
  # File extensions to keep in S3 instead of on the web server. Case-insensitive, no dot.
  extensions: [mp3, mp4]

  # Optional. Base URL visitors use (CDN or custom domain). Defaults to the bucket URL.
  public_url: "https://media.example.com"

  # Optional. Key prefix inside the bucket, for buckets shared between sites.
  prefix: "my-site"

  # Optional. Canned ACL sent with each upload (e.g. public-read). Omit for buckets with ACLs disabled.
  acl: ~
```

Variables in `.env`:

| Variable | Required | Notes |
|---|---|---|
| `S3_BUCKET` | Yes | |
| `S3_REGION` | No | Defaults to `us-east-1`. |
| `S3_ACCESS_KEY`, `S3_SECRET_KEY` | No | When absent, the SDK's default credential chain is used. |
| `S3_ENDPOINT` | No | Implies path-style addressing. |

Rules:

- **Interface methods:**
  - `getRequiredConfig()` returns `['s3_offload.extensions']`.
  - `getRequiredEnv()` returns `['S3_BUCKET']`.
  - `getConfigHelp('s3_offload.extensions')` returns the YAML block above.
- **Validation.** Each of these is an error that names the key:
  - `extensions` is not a list of strings.
  - `public_url` does not use `https`.
  - `prefix` is empty-segmented, has a leading or trailing slash, or contains `..` or a backslash.
  - `key` or `secret` appears in the YAML.
  - `S3_BUCKET` is missing.
- **What happens on an error** depends on context (see section 8): a hard failure in deploys and commands, inert with an ERROR during a normal build.
- **The feature is "unconfigured"** when there is no `s3_offload` block and no `s3-media.json`. It is then completely inert, with no log noise.
- **The default public URL** is `https://{bucket}.s3.{region}.amazonaws.com`, or `{endpoint}/{bucket}` when `S3_ENDPOINT` is set.
- **Object key:** `{prefix}/{path}`, using forward slashes.
- **Public URL:** `{public_url}/{key}`, with each segment passed through `rawurlencode`.

### 6.2 Manifest

The manifest is `s3-media.json` in `app_root`, committed to the site's repo. Builds never call S3, so this file is all they know about the bucket.

```json
{
    "version": 1,
    "location": { "bucket": "my-bucket", "endpoint": null, "prefix": "my-site" },
    "objects": {
        "assets/audio/episode-12.mp3": {
            "size": 48211334,
            "sha256": "…",
            "source_sha256": "…",
            "type": "audio/mpeg",
            "duration": "00:50:12"
        }
    },
    "retired": ["assets/audio/old-trailer.mp3"]
}
```

**Fields**

- `sha256` is the hash of the uploaded object's bytes, which is the build output.
- `source_sha256` is the hash of the source file at upload time. It differs from `sha256` only when the podcast package tagged the file.
- `duration` is present only when the build captured one (see 6.5).
- `retired` lists keys the owner has marked for deletion from the bucket (see `media:prune`). A path cannot be in both `objects` and `retired`.

**Location binding**

- The manifest records where its objects live.
- The first save writes the current location.
- After that, if the configured bucket, endpoint or prefix differs from `location`, the manifest is **location-mismatched**. Mismatch is fatal in deploys and commands, and makes a normal build inert with an ERROR.
- Moving to another bucket is a manual job: copy the objects, then edit `location`. The README says how.

**Writing**

- Saves are atomic: write a temp file in the same directory, then `rename`.
- The JSON is pretty-printed, with unescaped slashes, a trailing newline, and `objects` and `retired` sorted.

**Reading**

- A missing file means an empty manifest.
- An unreadable or malformed file, or a hostile key, is an error. It is never treated as empty.
- Every key is validated: no empty, `.` or `..` segment, no leading slash, no backslash, no control characters.

### 6.3 Which files are offloaded

A file in the build output is **offloadable** when both are true:

1. Its extension is in `extensions`.
2. A file exists at the same relative path under `SOURCE_DIR`.

Rule 2 excludes generated derivatives and theme files. Those go to the web server as usual.

A designated source file that never reaches the build output is not offloadable on that run. An example is a file outside `assets/` that no episode references. `media:upload` and `media:status` list such files so they don't sit unexplained.

### 6.4 How a reference is resolved

`MediaResolver` answers one question: "what does site-relative path P render as?" Rows are evaluated in order:

| # | Condition | Result |
|---|-----------|--------|
| 1 | Manifest unusable (unreadable, or location-mismatched) | Unchanged. The build logs one ERROR and rewrites nothing. A deploy fails at the first upload event (6.6). |
| 2 | P is in `objects`, and either the source is missing or this is a deploy | S3 URL |
| 3 | P is in `objects`, the source exists, and this is a normal build | Unchanged (local preview) |
| 4 | P has a designated extension, is not in `objects`, the source exists, and this is a deploy | S3 URL. P is added to the **promised** set. |
| 5 | P has a designated extension, is not in `objects`, the source exists, and this is a normal build | Unchanged |
| 6 | P has a designated extension, is not in `objects`, and the source is missing | Unchanged. P is added to the **unresolved** set, and a normal build logs one WARNING. |
| 7 | Anything else | Unchanged, without even a filesystem check |

Rows 2 and 3 depend on the manifest, not on `extensions`. Dropping an extension from the config therefore never orphans files that were already evicted. `extensions` only controls new offloads.

Results are memoised per build, and the memo is reset at `PRE_LOOP`.

**How P is found in a reference.** There are two modes.

- **URL mode**, used for HTML and for generic metadata strings:
  - A root-relative URL: `/assets/x.mp3`.
  - An absolute URL under the container's `SITE_BASE_URL` or under `$_ENV['SITE_BASE_URL']`. Both are matched, because a deploy swaps the first for `UPLOAD_URL`.
  - When the base URL has a path (for example `/sub/`), the root-relative form must include that path.
  - Percent-encoded segments are decoded. A query string or fragment, such as `?sfcb=…`, is kept after the rewritten URL.
  - Not matched: `//host/...`, other hosts, document-relative paths. The README documents these as unsupported.
- **Path mode**, used only for the frontmatter keys `audio_file`, `video_file`, `audio_url` and `video_url`. It mirrors the podcast package:
  - Strip leading slashes.
  - No percent-decoding.
  - No base path.
  - Values that are already absolute `http(s)` URLs are left alone.

### 6.5 Build-time listeners

| Event | Priority | Job |
|-------|----------|-----|
| `CONSOLE_INIT` | 100 | Register the four commands. Hand the `Application` to `InvocationContext`. Command resolution is lazy. |
| `PRE_LOOP` | 100 | Build the per-build state. `BuildState` is cleared (captured durations, the promised, unresolved and tagged sets, and rewrite failures), and a fresh `MediaResolver` (with its memo) and `ReferenceRewriter` (with its compiled pattern) are built. The base URL and `OUTPUT_DIR` are read here, never earlier. |
| `PRE_RENDER` | 40 | Path mode on `audio_file`/`video_file`, rows 1–2 only, for evicted files. Replace the value with the S3 URL. Fill in `audio_size`/`video_size`, `audio_type`/`video_type` and `itunes_duration` from the manifest where the frontmatter doesn't already set them. Runs before the podcast package (50), so the package takes its remote-URL path. |
| `PRE_RENDER` | 60 | After the podcast package (50). Three jobs: (a) path mode on `audio_url`/`video_url`, all rows; (b) URL mode on every other whole-string metadata value, walking nested arrays; (c) when `audio_file`/`video_file` names a local offloadable file, add the path to the **tagged** set, and record `itunes_duration` if it is set. |
| `MARKDOWN_CONVERTED` | 100 | URL mode on the body HTML. Runs before podcast show-note capture (900). |
| `POST_RENDER` | 90 | URL mode on the full page. Runs before feed and search collectors (100–120) and `ResponsiveImages` (150). |
| `POST_RENDER` | 999 | URL mode again, for markup that features inject after the first pass (for example a popup at 100). Idempotent; skipped for a page whose rewrite already failed. Quiet: it runs after ResponsiveImages (150), whose variants exist only in `public/`, so a path that is neither manifested nor in the source tree is left alone and never marked unresolved. A broken link that only injected markup carries therefore goes unreported. |
| `GALLERY_COLLECT_IMAGES` | 100 | Optional gallery integration (see `plan_gallery_integration.md`). `GalleryImages` appends every manifest object under the gallery path, as a path relative to it, to the event's `files`. Matches the event with `instanceof` and a literal event name, so the gallery package is never autoloaded when absent. |
| `UPLOAD_CHECK_FILE` | 100 | Deploy offload (6.6). This listener is **exempt** from catch-and-log. |

**How rewriting works**

- HTML rewriting is a single `preg_replace_callback` pass, using a pattern compiled once per build.
- It is text-based, so untouched bytes stay untouched. JSON-LD, `og:` tags and `srcset` are all covered.
- Rewriting is idempotent.

**Errors.** Every listener except `UPLOAD_CHECK_FILE` catches `Throwable`, logs one ERROR, and leaves the event unchanged.

**Sharing captured data.** `FeatureFactory` autowires one `BuildState` instance into `Feature`, which hands the same instance to `UploadCommand`. This is how captured durations and the tagged set reach `media:upload`'s offloader. `MediaOffloader` receives them as explicit inputs, never from a global.

**Rewrite failures.** A listener that fails to rewrite a page records the failure in `BuildState` as well as logging it. A normal build carries on; a deploy refuses to upload anything when the list is not empty (`DeployGate`).

### 6.6 Deploy flow (`site:upload`)

**`InvocationContext`** is the only class that reads `argv`.

- Command: `(new ArgvInput($_SERVER['argv']))->getFirstArgument()`, resolved through `Application::find()` so abbreviations work. If resolution fails, the run is not a deploy.
- Flags: when the command is `site:upload`, bind a fresh `ArgvInput` to that command's definition merged with the application definition, and read the `test` and `dry-run` options. Verify the merge API against the installed Symfony source.
- If binding or parsing fails, the run is a **dry run**.
- Results are computed on first use and cached.

**On the first `UPLOAD_CHECK_FILE` event of a run:**

1. **Derive the build root.**
   - Normalise `path` to forward slashes.
   - Require `localPath` to end with `DIRECTORY_SEPARATOR . path`.
   - The root is the `substr` of `localPath` before that suffix.
   - Assert that the root equals the container's `OUTPUT_DIR`.
2. **Config and manifest gate.**
   - If the feature is unconfigured: return, and do nothing for the rest of the run.
   - If config is invalid, the manifest is unusable, or the manifest is location-mismatched: throw.
   - If the run was not detected as a deploy and offloadable un-uploaded files exist: throw with "run media:upload first", because the pages were rendered with local URLs.
3. **Dry run.**
   - Make no S3 calls, no manifest writes and no deletes.
   - Print one "would offload" line per file that would be uploaded.
   - Report the promised/unresolved invariant violations from step 5 instead of throwing.
   - Set `skipUpload` on every path that a real run would mark `handled`.
4. **Real run.** Run `MediaOffloader` over the build root (6.7).
5. **Invariants.** Throw if either holds:
   - A **promised** path is not in `objects`.
   - An **unresolved** path is in neither `objects` nor the build root. That is a reference to designated media that exists nowhere.

**On every event, including the first:** if `path` is offloadable or is in `objects`, set `handled = true`.

**Errors.** Any `Throwable` from steps 1–5 is converted to `OffloadException`, which extends `RuntimeException` so core's `catch (\Exception)` reports it.

### 6.7 The offloader (shared by deploy and `media:upload`)

Input:

- the build root;
- the manifest;
- the tagged set and captured durations;
- options: `keep`, and a `replace` path set (`media:upload` only).

For each offloadable file, in sorted order:

1. **Snapshot the source** (size, mtime) and compute `source_sha256`.
2. **Integrity.**
   - Unless the path is in the tagged set, the output file must match the source byte for byte (size, then sha256). Otherwise throw: this is a partial or stale build copy.
   - If the path is in the tagged set, the output file must be non-empty.
3. **Change detection when the path is already in `objects`:**
   - If `source_sha256` equals the entry's `source_sha256` or its `sha256`: the file is **unchanged**. Skip to step 5. The `sha256` match covers a file restored by `media:download`.
   - Otherwise, if the path is in `replace`: upload it (step 4).
   - Otherwise: throw "differs from the copy in S3; run `media:upload --replace <path>`". This stops a stale copy from overwriting a newer object.
4. **Upload.**
   - Upload the **output** file, streamed. Use multipart for large files.
   - Set `ContentType` from `mime_content_type`. Set `ACL` only when configured.
   - Request a SHA-256 checksum if the SDK supports one for the chosen upload path. Check the installed SDK source before relying on it.
   - Record the entry (size, sha256, source_sha256, type, captured duration) and save the manifest at once.
5. **Delete the source** (skipped with `keep`). Every condition must hold, or no delete happens:
   - a HEAD on the object returns the entry's size;
   - the source's size and mtime still equal the snapshot;
   - the path resolves inside `SOURCE_DIR` through `PathGuard`.

   If a condition fails: WARNING, keep the file, continue. If the HEAD fails or returns a different size: throw.

The manifest is always saved before any delete. Hashing is skipped when sizes already differ.

The offloader returns an `OffloadReport` listing:

- uploaded, unchanged, deleted and kept files;
- designated source files not present in the build.

### 6.8 Commands

Every command:

- uses `#[AsCommand]`;
- has constructor-injected collaborators;
- exits FAILURE on any error;
- prints plain lines and ends with a summary.

Class names follow one pattern: `UploadCommand`, `DownloadCommand`, `StatusCommand`, `PruneCommand`.

**`media:upload [--keep] [--replace=PATH ...]`**

1. Render once into a temp dir, using `TempSiteRender`:
   - Take the base from `TMP_DIR`, falling back to `sys_get_temp_dir()`.
   - Override `OUTPUT_DIR` and restore it in `finally`.
   - Remove the temp dir in `finally`.
   - Treat `generate() === false`, or a non-empty `files_failed` in the ErrorHandler, as FAILURE. This mirrors `RenderSiteCommand.php:175-191`.
   - Never retry in-process.
2. Run the offloader.
3. Print the report, including designated source files that were not in the build.

**`media:download [--force] [PATH ...]`**

- With no arguments, restore every entry in `objects`. With arguments, restore only the matching exact paths or directory prefixes.
- Each object is streamed to a temp file next to its destination, then renamed into place.
- An existing local file is **never** overwritten without `--force`. It is skipped and reported.
- The manifest is not modified.

**`media:status`**

Read-only. It makes one `ListObjectsV2` pass under the prefix, then reports:

- designated source files not in `objects`;
- entries in `objects` (count and total size), and which of them still have a local source;
- entries in `objects` missing from the bucket, which are broken links on the live site;
- bucket objects with a designated extension that are in neither `objects` nor `retired` (for information only);
- entries in `retired` that are still in the bucket.

It exits FAILURE if an entry in `objects` is missing from the bucket, or if the manifest is unusable.

**`media:prune [--force]`**

- Deletes only the keys listed in `retired`. It never deletes "anything not in the manifest".
- Without `--force`, it only lists them.
- With `--force`, it deletes in batches, then removes each successfully deleted key from `retired` and saves the manifest.
- It refuses to run when the manifest is unusable.
- To retire a file, move its path from `objects` to `retired`, commit, and run `media:prune --force`. The README spells this out.

### 6.9 Known limitations (document in the README; do not work around them)

- **Deploy and dry-run detection read `argv`.**
  - If StaticForge is not run through its own CLI entry point, the run is treated as a normal build.
  - The deploy hook then refuses to offload new files, telling the user to run `media:upload` first.
  - If flag parsing fails, the run is treated as a dry run.
- **Delete guard.**
  - A file offloaded during a deploy has been on the server before. On the next deploy, core sees it as stale and deletes it remotely.
  - More than `max(10, 25%)` such files in one deploy trips core's guard. `--force-delete` is safe in that case.
- **The SFTP connection sits idle during S3 uploads.**
  - Large uploads can outlast the server's idle timeout. The page upload then fails after the media was offloaded. The next deploy recovers.
  - The recommended workflow is therefore: run `media:upload`, commit `s3-media.json`, then run `site:upload`.
- **Canonical host.** Absolute links are matched only against the configured `SITE_BASE_URL` and `UPLOAD_URL`. Links that use a different host (for example `www.` versus the bare domain) are not rewritten.
- **Incremental builds.** Pages cached by `site:render --incremental` (the dev server) are not re-rendered when a file is offloaded. Before writing the README, read `../staticforge/documents/plan_incremental_build.md` and the incremental code path, so it can state the exact behaviour and the command to recommend.
- **Evicted podcast episodes are not re-tagged** when their frontmatter changes. To re-tag one, run `media:download <path>`, then `media:upload --replace <path>`.
- **Gallery integration needs gallery 3.1 or later.** Gallery 3.0.x never fires `GALLERY_COLLECT_IMAGES`, so offloaded images are missing. A gallery using the legacy short path (`path="trip"`) cannot be resolved once its folder is gone.
- **Offloaded image types** can no longer get `ResponsiveImages` variants.
- **CSS `url()`** references are not rewritten.
- **`--keep`** lasts only until the next upload run.
- **The manifest is the source of truth, so commit it.** A deploy fails when the working tree's manifest lacks entries that pages reference (invariant 6.6 step 5), and `media:prune` deletes only what `retired` names.

## 7. Architecture

The layout uses small final classes, constructor injection and typed value objects. This is the code as built.

```
src/
  Feature.php                 listeners only; guard, delegate, catch (except UPLOAD_CHECK_FILE)
  Config/
    OffloadConfig.php         readonly: extensions, publicUrl, prefix, acl; isDesignated(), keyFor(), urlFor()
    BucketConfig.php          readonly: bucket, region, endpoint, accessKey, secretKey (#[SensitiveParameter])
    ConfigFactory.php         site_config + $_ENV -> configs, or an error naming the key
  Console/
    InvocationContext.php     isDeploy(), isDryRun(); the only class that reads argv
    Text.php                  strips control characters and console markup from untrusted text before printing
  Manifest/
    MediaManifest.php         load, location check, objects, retired, put, retire, save (atomic); key validation
    ManifestEntry.php         readonly: size, sha256, sourceSha256, type, ?duration
    ManifestLocation.php      readonly: bucket, ?endpoint, prefix
    ManifestLock.php          exclusive flock on s3-media.json.lock around every load-change-save
  Filesystem/
    AtomicFile.php            stage beside the destination, fsync, rename or link into place; leftover detection
  Storage/
    ObjectStore.php           interface: put(), headSize(), download(), list(), delete()
    S3ObjectStore.php         the only class that touches the AWS SDK; ctor(S3Client), static fromConfig(BucketConfig)
  Build/
    BuildState.php            what one build observed: promised/unresolved/tagged sets, durations, rewrite failures
    MediaResolver.php         section 6.4, memoised per build
    ReferenceRewriter.php     rewriteHtml(), rewriteMetadata(); path mode and URL mode
    PodcastFrontmatter.php    PRE_RENDER 40 fill-in, and the 60 capture
    GalleryImages.php         GALLERY_COLLECT_IMAGES: adds offloaded manifest keys under a gallery path
  Offload/
    SiteSetup.php             lazily resolves config, manifest and object store from the container; locked()
    ReadySetup.php            readonly: a valid config plus a usable, location-matched manifest
    SourceTree.php            which source files are offloadable (section 6.3); symlink containment
    DeployGate.php            section 6.6: the UPLOAD_CHECK_FILE logic, invariants and dry run
    MediaOffloader.php        section 6.7
    OffloadOptions.php        readonly: keep, replace
    OffloadReport.php         readonly result
    SiteRenderer.php          interface for the one-shot render, so UploadCommand can be tested without core
    TempSiteRender.php        one-shot temp-dir render for media:upload
  Commands/
    UploadCommand.php  DownloadCommand.php  StatusCommand.php  PruneCommand.php
  Exceptions/
    OffloadException.php      extends RuntimeException
```

Notes:

- **`ObjectStore`** exists so that everything except `S3ObjectStore` can be tested against an in-memory fake (`tests/Support/InMemoryObjectStore.php`). Test `S3ObjectStore` with `Aws\MockHandler`.
- **Verify SDK specifics against the installed 3.406 source**: the multipart helper, streaming downloads (`SaveAs`), the `ListObjectsV2` paginator, the `deleteObjects` batch limit, checksum support, and exception types. Do not write these from memory.
- **`S3ObjectStore`** throws `OffloadException`, wrapping the SDK message, and never returns `false`. No secret may appear in an exception or log line.
- **`Feature`** follows the shape of `../staticforge-podcast/src/Feature.php`: lazy accessors, and comments that explain each priority.
- **Pure where possible.** `MediaResolver` and `ReferenceRewriter` take all their inputs explicitly.

## 8. Failure semantics

| Situation | Normal build | Deploy (`site:upload`) | `media:*` command |
|---|---|---|---|
| Unconfigured (no block, no manifest) | inert, silent | inert | explain, FAILURE |
| Invalid config, or `S3_BUCKET` missing | one ERROR, inert | throw | FAILURE |
| Manifest unreadable or location-mismatched | one ERROR, no rewriting | throw | FAILURE |
| A listener throws | caught, ERROR, event unchanged | throw (`UPLOAD_CHECK_FILE` only) | n/a |
| Not detected as a deploy, but un-uploaded offloadable files exist | n/a | throw "run media:upload first" | n/a |
| A promised or unresolved invariant is violated | n/a | throw (dry run: report) | n/a |
| Output differs from source and the path is untagged | n/a | throw | FAILURE |
| Source differs from the S3 copy without `--replace` | n/a | throw | FAILURE |
| Upload or HEAD fails | n/a | throw; earlier entries stay saved | FAILURE |
| Source changed since the snapshot, or the local delete fails | n/a | WARNING, file kept | WARNING, file kept |

## 9. Work plan

Pipeline: code, test, QA loop, security, docs, verify. No dba, restafarian or frontend. Every phase ends with `composer check` green.

**Phase 0: Design review.** Done; folded into this revision.

**Phase 1: Clean slate and tooling.** Done.

### Phase 2: Domain (backend, then unit-test-writer)

Classes: `OffloadConfig`, `BucketConfig`, `ConfigFactory`, `ManifestEntry`, `ManifestLocation`, `MediaManifest`, `OffloadException`, `MediaResolver`, `ReferenceRewriter`, `BuildState`.

Accepted when tests cover:

- every row of 6.4, and every matched and unmatched form in both modes, including the sub-path base, two base URLs, query and fragment, and percent-encoding;
- manifest round-trip, atomic save, location mismatch, malformed JSON, hostile keys, and an overlap between `objects` and `retired`;
- every config rule.

### Phase 3: Storage (backend, then unit-test-writer)

Classes: `ObjectStore`, `S3ObjectStore`, and `InMemoryObjectStore` under `tests/Support/`.

Accepted when every method is tested with `Aws\MockHandler` for both success and failure, and the suite makes no network calls.

### Phase 4: Offload and build integration (backend, then unit-test-writer)

Classes: `MediaOffloader`, `OffloadOptions`, `OffloadReport`, `PodcastFrontmatter`, `InvocationContext`, `TempSiteRender`, `SiteSetup`, `SourceTree`, `DeployGate`, `Feature`.

Accepted when:

- **Offloader tests** (temp dirs and the in-memory store) prove that:
  - the manifest is saved before any delete;
  - an untagged output/source mismatch throws;
  - a stale copy without `--replace` throws, and with it uploads;
  - a restored file whose hash matches `sha256` counts as unchanged;
  - a source changed after the snapshot is kept;
  - a HEAD size mismatch throws;
  - a run resumes correctly after a partial failure;
  - `--keep` works;
  - a derivative with no source is ignored.
- **Feature tests** fire real typed events through a real `EventManager` and cover:
  - each row of the 6.5 table;
  - the state reset at `PRE_LOOP`;
  - the inert paths;
  - the dry run;
  - the first-event offload running exactly once;
  - both invariants;
  - the "not detected as deploy" throw;
  - the conversion of a `TypeError` to `OffloadException`.
- **`InvocationContext` tests** cover:
  - the full command name and an abbreviation;
  - `--test` and `--dry-run`, both after **and before** the command name;
  - an unknown command;
  - no arguments;
  - a parse failure, which must give dry run = true.

### Phase 5: Commands (backend, then unit-test-writer)

Test the four commands with `CommandTester` and the in-memory store. Accepted when each command's success path, failure exit code and safety default are covered:

- prune deletes nothing without `--force`, and only touches `retired`;
- download never overwrites without `--force` and never writes outside `SOURCE_DIR`;
- upload with an unusable manifest deletes nothing.

### Phase 6: QA loop

- Run `composer check`.
- Send logic failures back to backend and bad tests to unit-test-writer.
- The phpstan agent owns `phpstan.neon` and triage. The dead-code ignore covers `Feature` listeners and constructors only, following the podcast pattern.
- If the same failure survives three round trips, stop and report.

### Phase 7: Security review (security agent)

Scope:

- credential leakage;
- manifest keys and bucket keys reaching the filesystem;
- the local delete path and its preconditions;
- the blast radius of `media:prune`;
- the argv reader;
- temp dirs in `TempSiteRender` and in downloads.

Every finding is fixed or explicitly accepted by the owner.

### Phase 8: Documentation (doc-writer)

- **`README.md`**, in the style of the podcast package:
  - what it does, requirements, install, `feature:setup`, configuration;
  - the recommended workflow: add media, preview, `media:upload`, commit the manifest, `site:upload`;
  - each command, and how to retire a file and move buckets;
  - the limitations in 6.9, and troubleshooting.
- **`siteconfig.yaml.example`**, for `siteconfig.d/s3.yaml`, and **`.env.example`**.
- **`CLAUDE.md`:** drop the "Current state" section.
- **Core catalog text.** Write replacement text for the core catalog entry (`../staticforge/content/features/external-features.md`) and give it to the owner. Do not edit core.

### Phase 9: End-to-end (orchestrator)

Work in the session scratch directory:

1. Create a StaticForge 3.4 site. Add this package through a Composer path repository, plus `calevans/staticforge-podcast`.
2. Copy the S3 values from this repo's `.env`. Use the prefix `sf-s3-e2e-{date}`. **Confirm the bucket and prefix with the owner before the first real upload.**
3. Add a small mp3 episode (`audio_file`) and a page that links an mp4. Then check each step:
   - `staticforge list` shows the commands and makes no S3 call.
   - `site:render` produces local links.
   - `media:status` lists both files as not uploaded.
   - `media:upload` creates the objects, writes the manifest, and deletes the sources. The mp3 in S3 is tagged.
   - `site:render --clean` puts S3 URLs in the pages, in the feed enclosure (with length, type and duration), and in the show notes. Neither file is in `public/`.
   - `media:download` followed by `media:upload` counts the file as unchanged and removes the local copy again.
   - Moving an entry to `retired` makes `media:prune` list it, and `media:prune --force` deletes it.
   - The deploy hook works, both for real and as a dry run. If no SFTP target is available, drive `SiteUploader` with a stub `SftpClientInterface` from a scratch script.
4. Delete the test objects and the scratch site.

**Done** means: `composer check` is green, security findings are closed, and every step above was observed.

#### Result (2026-12-08)

Run against core 3.4.1, the podcast package at `1e72254` and AWS SDK 3.413, with the bucket `heartsntales` and the prefix `sf-s3-e2e-2026-12-08`. Every step above was observed. The deploy steps used core's real `UploadSiteCommand` with a stub `SftpClientInterface` that writes to a local folder. The test objects were deleted afterwards.

What the run found:

- **Every deploy of a configured site failed.** `InvocationContext` merged the application definition into `site:upload`'s definition, but by the time the deploy asks, `Application::run()` has already merged it, and Symfony throws on the duplicate. Detection then reported "cannot parse site:upload options". Fixed by adding only what is missing. The unit tests never ran the application; a regression test now asks from inside a running `site:upload`.
- **The README named the wrong binary.** Core installs `vendor/bin/staticforge.php`, not `vendor/bin/staticforge`. Fixed.
- A second run on a site without the podcast package (core and this package only): `site:render`, `media:upload`, `site:render --clean` and `media:status` all behave, and the upload is byte-identical to the source. The podcast integration is optional.
- Also checked beyond the list: anonymous reads of an object succeed and an anonymous bucket listing is refused; `media:upload` refuses a changed file without `--replace` and replaces it with it; a second and third deploy after an in-deploy offload succeed, with core removing the stale entry once.

Outside this package, reported to the owner, not changed: core's `site:init` writes a sample `content/index.md` with `template: staticforce` while the site template is `sample`, so a fresh site's first render fails; the podcast README uses the same wrong binary name.

## 10. Owner items

1. Done: the bucket and prefix were confirmed before the first real upload.
2. After release, update the core catalog entry with the provided text, and choose the version tag. `3.4.0` is suggested.

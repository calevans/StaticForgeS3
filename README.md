# StaticForge S3 Media Offload

Keep your audio and video out of your repository and off your web server. Store them in an S3 bucket, and let [StaticForge](https://calevans.com/staticforge) point your pages, feeds and frontmatter at them.

This package is a StaticForge feature. You still write content the normal way: you drop `episode-12.mp3` under `content/` and link to it as `/assets/audio/episode-12.mp3`. When you run `media:upload`, the file goes to your bucket, the package checks that it arrived, records it in a manifest file (`s3-media.json`) that you commit, and deletes the local copy. From then on, every build renders that path as the S3 or CDN URL. Your content files are never edited.

Why: a podcast with a few hundred megabytes of MP3s per episode makes a repository slow to clone, and makes every deploy upload files that never change. Offloading keeps the repository small and sends only pages to your web server.

## Requirements

* StaticForge core `eicc/staticforge` ^3.4.
* PHP 8.5.
* Optional: the [StaticForge Podcast](https://github.com/calevans/staticforge-podcast) feature, if you publish podcast episodes. See [Podcast episodes](#podcast-episodes).
* Optional: the [StaticForge Gallery](https://github.com/calevans/staticforge-gallery) feature, version 3.1 or later, if you offload gallery images. See [Photo galleries](#photo-galleries).
* An S3 bucket, or a bucket on an S3-compatible service (DigitalOcean Spaces, MinIO, and similar), that visitors can read. The package sends the files; it does not make the bucket public. Either allow public reads in the bucket policy, or serve the bucket through a CDN and set `public_url` (see [Configuration](#configuration)).
* Credentials that can write to the bucket. Typical needs: `s3:PutObject` and `s3:GetObject` for `media:upload` and `media:download`, `s3:ListBucket` for `media:status` and for clear error messages, and `s3:DeleteObject` for `media:prune`.

If several sites share one bucket, scope the write permissions to your site's prefix so a mistake can't touch another site's files. For `prefix: "my-site"` in the bucket `my-bucket`, grant `s3:PutObject` and `s3:DeleteObject` on `arn:aws:s3:::my-bucket/my-site/*`. Grant `s3:GetObject` on the same resource, and `s3:ListBucket` on `arn:aws:s3:::my-bucket` (you can limit it to your prefix with an `s3:prefix` condition).

## Install

```bash
composer require calevans/staticforge-s3
```

`composer.json`'s `extra.staticforge.feature` key tells StaticForge to load the feature automatically. You don't run a separate "register" command.

Next, ask core to copy the example config files into your project. Run this from your project root:

```bash
php vendor/bin/staticforge.php feature:setup calevans/staticforge-s3
```

This copies two files into your project root:

* `siteconfig.yaml.example.staticforge-s3`: the `s3_offload:` block.
* `.env.example.staticforge-s3`: the `S3_*` variables.

It doesn't change `siteconfig.yaml` or `.env`. You finish the setup yourself:

1. Copy `siteconfig.yaml.example.staticforge-s3` to `siteconfig.d/s3.yaml`. StaticForge merges every file in `siteconfig.d/` over `siteconfig.yaml`, so the block works from there. You can also paste it into `siteconfig.yaml`.
2. Edit `extensions` and any other keys you need (see [Configuration](#configuration)).
3. Copy the variables from `.env.example.staticforge-s3` into your `.env` and fill in your values.
4. Delete the two `.example.staticforge-s3` files.

Run `php vendor/bin/staticforge.php media:status` to confirm that the settings load and the bucket is reachable. It prints `Status: OK.` when they do.

## Configuration

Settings live in two places: choices about your media in YAML, and anything secret or specific to your bucket in `.env`.

### `siteconfig.d/s3.yaml`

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

| Key | Required | What it does |
|---|---|---|
| `extensions` | Yes | The file types to offload. A list of names made of letters and digits, with no dot. Case does not matter: `MP3` and `mp3` are the same. |
| `public_url` | No | The base URL in the links your pages render. Must start with `https://`, followed by a host name of letters, digits, dots and hyphens, an optional port, and an optional path. The path may use letters, digits and these symbols: `. _ ~ ! $ & * + , ; = : @ % / -`. Anything else is refused, including spaces, quotes, backslashes, a username or password, a query string (`?`) and a fragment (`#`). A trailing slash is removed. |
| `prefix` | No | A folder inside the bucket. Use names separated by `/`, with no slash at the start or end, no `..`, and no backslash. Default: no folder. |
| `acl` | No | A canned ACL name such as `public-read`, sent with each upload. Default: none is sent. Leave it out for buckets with ACLs turned off, which is the default for new AWS buckets. |

The block accepts only the four keys above. Any other key, such as a misspelled `extension:` or `prefx:`, is an error, so a typo can't silently turn a setting off. That includes `key:` and `secret:`: credentials belong in `.env`.

### `.env`

| Variable | Required | What it does |
|---|---|---|
| `S3_BUCKET` | Yes | The bucket name. Must be a valid S3 bucket name: 3 to 63 characters, lowercase letters, digits, dots and hyphens, starting and ending with a letter or digit. |
| `S3_REGION` | No | The bucket's region, such as `us-east-1`. Lowercase letters, digits and hyphens only. Default: `us-east-1`. |
| `S3_ACCESS_KEY`, `S3_SECRET_KEY` | No | Your credentials. Set both or neither. When neither is set, the AWS SDK looks in its usual places (environment variables, the shared credentials file, an instance role). |
| `S3_ENDPOINT` | No | The address of an S3-compatible service, such as `https://nyc3.digitaloceanspaces.com`. Must start with `https://`, with no username, password, query string or fragment. The one exception is a service on your own computer, such as a local MinIO: `http://` is accepted for `localhost`, `127.x.x.x` addresses and `::1`. Setting it switches the package to path-style addressing (`{endpoint}/{bucket}/{key}`). A trailing slash is removed. |

### What URLs look like

Each media file has an object key in the bucket and a public URL that visitors use:

* **Key:** `{prefix}/{path}`, or just `{path}` when you set no prefix. The path is the file's location under `content/`, such as `assets/audio/episode-12.mp3`.
* **Public URL:** `{public_url}/{key}`, with special characters in each segment percent-encoded.
* **Default `public_url`:** `https://{bucket}.s3.{region}.amazonaws.com`, or `{endpoint}/{bucket}` when `S3_ENDPOINT` is set. The endpoint must then use the same plain host and path characters that `public_url` allows (so an `::1` address does not qualify); otherwise the command stops with `S3_ENDPOINT contains characters that cannot appear in a public URL: set s3_offload.public_url`.

For example, with `public_url: "https://media.example.com"` and `prefix: "my-site"`, `/assets/audio/episode-12.mp3` renders as `https://media.example.com/my-site/assets/audio/episode-12.mp3`.

If `s3_offload` is not in your config and there is no `s3-media.json`, the package does nothing and logs nothing. If the settings are invalid, a normal build logs an ERROR and leaves your links alone; a deploy or a `media:*` command stops with the message (see [Troubleshooting](#troubleshooting)).

## How it works

### Your content keeps local paths

You write `/assets/audio/episode-12.mp3` in a page or in frontmatter, and you keep writing it. The package changes what each build produces, not what you wrote. Because no command edits your content, you can move to another bucket or CDN without touching a page.

### The manifest is the memory

`s3-media.json` sits in your project root, next to `siteconfig.yaml`. It records the bucket location, every offloaded file (size, hashes, content type, and duration when known), and a `retired` list of files you want deleted from the bucket.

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

The content type is detected from the file's bytes. Types a browser would render as a page (`text/*`, and anything containing `html`, `xml` or `svg`) and anything unusual are stored and served as `application/octet-stream` instead.

Builds never contact S3. The manifest is all a build knows about your bucket, so it must be in version control (see [Git](#git)).

Commands that change the manifest create a lock file, `s3-media.json.lock`, next to it. See [Only one media operation at a time](#only-one-media-operation-at-a-time).

### What gets offloaded

A file is offloaded when both of these are true:

1. Its extension is in `extensions`.
2. A file exists at the same path under `content/`.

The second rule keeps generated files and theme files, which only exist in the build output, on your web server as usual. A designated file under `content/` that no page or episode ends up publishing is not offloaded. `media:upload` and `media:status` list those files so they don't sit unexplained.

Symbolic links are never offloaded. Neither is a file that you reach through a symlinked folder when the link leads outside `content/`, and such a file is never deleted. The package only uploads and deletes files that really live inside `content/`.

### How links are rewritten

For each path in a page, the build decides what to render:

| The file is... | A normal build renders | A `site:upload` deploy renders |
|---|---|---|
| In the manifest, local copy still exists | The local path (so you can preview) | The S3 URL |
| In the manifest, local copy gone | The S3 URL | The S3 URL |
| Not in the manifest, has a designated extension, local copy exists | The local path | The S3 URL (the deploy uploads it first) |
| Not in the manifest, has a designated extension, no local copy | The local path, and a WARNING in the log | The deploy stops |
| Any other extension | The local path | The local path |

Dropping an extension from `extensions` never breaks files you already offloaded, because the manifest decides what is rewritten. `extensions` only controls what is offloaded next.

The build rewrites these places:

* The page HTML, including `src`, `href` and `srcset` values, JSON-LD and other JSON (escaped `\/` slashes or not; a non-ASCII file name in JSON escaped as `é` is not matched), and `og:` tags. This includes markup that other Features add to the page, such as a popup. Files that another Feature generates straight into `public/`, such as responsive image variants, stay local.
* The Markdown body, before feeds and search read it.
* Frontmatter values that are a whole URL or a root-relative path, including values nested in lists. For `audio_file`, `video_file`, `audio_url` and `video_url`, the value is read as a path under `content/`, the way the Podcast Feature reads it.

A link is matched when it is a root-relative path (`/assets/x.mp3`) or an absolute URL that starts with your `SITE_BASE_URL`. When `SITE_BASE_URL` has a path, such as `https://example.com/blog`, the root-relative form must include it (`/blog/assets/x.mp3`). Percent-encoded names are decoded, and a query string or fragment stays on the end of the new URL.

## The recommended workflow

Offload new media in five steps. This keeps uploads out of the deploy, where a long upload can cost you the server connection.

1. **Add the media.** Put the file under `content/`, for example `content/assets/audio/episode-12.mp3`, and link to it with its site path, `/assets/audio/episode-12.mp3`.
2. **Preview.** Run `php vendor/bin/staticforge.php site:render`. Links still point to the local file, so you can check the page.
3. **Upload.** Run `php vendor/bin/staticforge.php media:upload`. The package renders your site, uploads each new file, checks the file's size in the bucket, saves `s3-media.json`, and deletes the local copy.
4. **Commit `s3-media.json`.** Commit it along with your content changes.
5. **Deploy.** Run `php vendor/bin/staticforge.php site:upload`. The pages go to your server with S3 URLs. The media does not.

After step 3, run `php vendor/bin/staticforge.php site:render --clean` to preview with S3 URLs and to clear the old copies of the media out of `public/`.

### Offloading during a deploy

If you skip steps 3 and 4, `site:upload` offloads for you. After it builds the site and opens the server connection, it uploads any new designated files, writes the manifest, deletes the local copies, and then sends the pages.

It works, but the manifest changes during the deploy and you must commit it afterward. If you don't, the next checkout has no record of the files, and the deploy stops (see [Limitations](#limitations)).

A deploy stops, and sends nothing, in these cases:

* The package could not rewrite the media links in one or more pages while building. Publishing would leave links to local files that aren't on your server. The message lists the pages. Look in the log for the `S3MediaOffload: failed to rewrite ...` lines, fix the cause, and deploy again.
* `s3-media.json` changed while the site was rendering, for example because you ran `media:upload` in another terminal. Run `site:upload` again.
* `site:upload` can't read its own options. The package refuses to guess whether you asked for a dry run, because a wrong guess either uploads files you meant to only preview, or skips files you meant to upload.

To see what a deploy would offload without changing anything, run a dry run:

```bash
php vendor/bin/staticforge.php site:upload --test
```

It prints one line per file and makes no S3 calls, no manifest changes and no deletions:

```
  [DRY RUN] S3MediaOffload would offload: assets/audio/episode-12.mp3
```

`--dry-run` works the same as `--test`.

## Commands

Every command exits with an error status when something fails, so you can use them in scripts. Paths are always relative to `content/`, such as `assets/audio/episode-12.mp3`. A leading slash is accepted.

### Only one media operation at a time

`media:upload`, `media:prune --force` and a `site:upload` that offloads files each load the manifest, change it and save it. To keep two of them from overwriting each other's entries, each takes a lock first. So does `media:download --force`, so it can't replace a file while `media:upload` is deleting it. The lock is a file named `s3-media.json.lock`, next to `s3-media.json`. If another operation holds it, the command stops with `Another media operation is running; wait for it to finish`. Wait for the other command to end, then run yours again.

The lock file stays in your project after the command finishes. That is expected. It is safe to leave in place, and you should not commit it (see [Git](#git)). `media:status`, `media:download` without `--force` and `media:prune` without `--force` don't change the manifest and don't take the lock.

The lock is advisory, and it only works where the filesystem supports file locks. It does not protect you from two machines that share the project folder over a network mount, and some mounts, such as `/mnt` drives under WSL, may not support locks at all. If the filesystem can't lock, the command stops with `This filesystem does not support file locks, so media operations cannot be serialised here`. Run the command from a normal local folder instead. The package also refuses a lock file that is a symbolic link or not a regular file.

### `media:upload`

Renders the site, uploads each designated file that is not yet in the bucket, and deletes the local copy after it checks the upload.

```bash
php vendor/bin/staticforge.php media:upload
php vendor/bin/staticforge.php media:upload --keep
php vendor/bin/staticforge.php media:upload --replace=assets/audio/episode-12.mp3
```

| Option | What it does |
|---|---|
| `--keep` | Keeps the local files after upload. Applies to this run only: the next upload run deletes the local copy again. |
| `--replace=PATH` | Uploads the local file at `PATH` again and overwrites the S3 copy, even when the file hasn't changed. Repeat the option for more than one path. The file must be under `content/` and be part of the build. |

Without `--replace`, a file that is already in the manifest is never uploaded again. If its local copy differs from what the manifest recorded, the command stops instead of overwriting S3.

Before it deletes a local file, the command checks that S3 reports the size the manifest expects, that the local file hasn't changed during the run, and that the path is inside `content/` (a file that resolves outside it is kept). If a check fails because the file changed or can't be deleted, it keeps the file and says why. If S3 reports a different size, or no object, the command stops with an error.

Only one media operation can run at a time (see [Only one media operation at a time](#only-one-media-operation-at-a-time)).

The manifest is saved after every upload, before any local file is deleted. If a run stops part-way, run it again: files that are already uploaded are reported as unchanged.

Example output:

```
Rendering the site...
  uploaded   assets/audio/episode-12.mp3
  removed local copy of assets/audio/episode-12.mp3
Done: 1 uploaded, 0 unchanged, 1 local copies removed, 0 kept, 0 designated files not in the build.
```

A designated file that the build never publishes is listed as `not in the build, not offloaded: PATH`. To offload it, link to it from a page, or put it under `assets/`.

### `media:download`

Restores offloaded files into `content/` from the bucket.

```bash
php vendor/bin/staticforge.php media:download
php vendor/bin/staticforge.php media:download assets/audio/episode-12.mp3
php vendor/bin/staticforge.php media:download assets/audio --force
```

| Argument or option | What it does |
|---|---|
| `PATH` (optional, repeatable) | A file, or a folder prefix such as `assets/audio`. With no path, the command restores every file in the manifest, which can be a lot of data. |
| `--force` | Overwrites a local file that already exists. Without it, the command never overwrites anything: it skips existing files and says so. With it, the command takes the [lock](#only-one-media-operation-at-a-time). |

Without `--force`, a file is also skipped when it appears at that path while the download is running, and the download's copy is thrown away. A symbolic link at the destination counts as an existing file. On a filesystem that can't make hard links, the file is moved into place instead, and a file that appears in the last instant before that is replaced.

Each file is checked against the size and SHA-256 recorded in the manifest before it is moved into place. The command doesn't change the manifest. Files restored this way are counted as unchanged by the next `media:upload`, which then deletes the local copy again.

Example output:

```
  downloaded assets/audio/episode-12.mp3
Done: 1 downloaded, 0 skipped, 0 failed.
```

### `media:status`

Compares your local files, the manifest and the bucket. It changes nothing.

```bash
php vendor/bin/staticforge.php media:status
```

It reports:

* Designated local files that are not in S3 yet.
* How many files the manifest lists, and their total size.
* Which of those still have a local copy.
* Files the manifest lists that are missing from the bucket. These are broken links on your live site.
* Files in the bucket under your prefix with a designated extension that are not in the manifest (for information only).
* Retired files that are still in the bucket (run `media:prune`).
* Leftover temporary files (safe to delete): files named `.s3-download-*` under `content/` or `.s3-media-*` in the project root, left behind when a `media:download` or a manifest save was killed. The command lists them and never deletes them.

It ends with `Status: OK.`, or with an error status and `Status: N object(s) missing from the bucket.` when a file the manifest lists is not in the bucket.

### `media:prune`

Deletes from the bucket only the files listed under `retired` in the manifest. It never deletes anything else.

```bash
php vendor/bin/staticforge.php media:prune
php vendor/bin/staticforge.php media:prune --force
```

Without `--force`, it prints where it would delete and what, and deletes nothing:

```
Location: bucket "my-bucket", endpoint "", prefix "my-site"
  would delete my-site/assets/audio/old-trailer.mp3
1 object(s) would be deleted. Run again with --force to delete.
```

Read the `Location` line before you use `--force`. It shows the bucket, endpoint (empty for AWS) and prefix that the deletes will touch.

The command refuses to run, and deletes nothing, if any retired path doesn't end in one of your `extensions`. A manifest edited by mistake can't point a delete at a file that isn't media.

With `--force`, it deletes the files, removes each deleted file from `retired`, and saves the manifest. If a delete fails, that path stays in `retired` and the command exits with an error; run it again. Commit the changed manifest afterward.

For a bucket shared with other sites, also limit what your credentials can delete (see [Requirements](#requirements)).

## Retire a file

Retiring removes a file from your site and from the bucket.

1. Remove every link to the file from your pages and frontmatter.
2. Open `s3-media.json`. Move the file's path from `objects` to `retired`:

   ```json
   "objects": {},
   "retired": ["assets/audio/old-trailer.mp3"]
   ```

3. Commit the manifest.
4. Run `php vendor/bin/staticforge.php media:prune` to check the list, then `php vendor/bin/staticforge.php media:prune --force` to delete.
5. Commit the manifest again. The deleted paths are gone from `retired`.

A path can't be in both `objects` and `retired`. If a file is in `retired` and you put a local file with that path and a designated extension back under `content/`, `media:upload` stops. Remove the path from `retired` first.

## Replace a file

To publish a new version of a file that is already in S3:

1. Put the new file at the same path under `content/`.
2. Run `php vendor/bin/staticforge.php media:upload --replace=assets/audio/episode-12.mp3`.
3. Commit `s3-media.json`.

Without `--replace`, the command stops with `differs from the copy in S3`, so a stale local file can never overwrite a newer one. `--replace` always uploads the file at that path again and updates its manifest entry, whether or not the file changed. If you use a CDN, it may keep serving the old file until its cache expires.

Name each path you want to overwrite. Other files in the same run are handled as usual.

## Upload a file that is missing from the bucket

If `media:status` lists a file under `Missing from the bucket`, or `media:upload` stops with `S3 reports no object for PATH`, the manifest says the file is in S3 but it isn't. Upload it again. You don't need to edit the manifest.

1. Put the file back at its path under `content/`. If you no longer have it, restore it from a backup. `media:download` can't help, because the object is gone.
2. Run `php vendor/bin/staticforge.php media:upload --replace=assets/audio/episode-12.mp3`.
3. Run `php vendor/bin/staticforge.php media:status` and check for `Status: OK.`
4. Commit `s3-media.json`, which has a fresh entry for the file.

## Re-tag an offloaded podcast episode

The S3 copy of an episode keeps the ID3 tags it was uploaded with. When you change the episode's title, cover art or other tagged frontmatter, upload a new tagged copy:

1. Run `php vendor/bin/staticforge.php media:download assets/audio/episode-12.mp3`. This restores the file to `content/` from S3. If a file is already there, the command skips it; add `--force` only if you want to replace it.
2. Change the episode's frontmatter.
3. Run `php vendor/bin/staticforge.php media:upload --replace=assets/audio/episode-12.mp3`. The Podcast Feature tags the file again during the render, and the package uploads the new copy.
4. Commit `s3-media.json`.

Without step 1, there is no local file for the Podcast Feature to tag. Without `--replace` in step 3, the package keeps the old S3 copy.

## Move to another bucket

The manifest records the bucket, endpoint and prefix its files live in. If your settings stop matching, builds ignore the manifest and deploys and commands stop. This protects you from pointing at an empty bucket. Moving is a manual job:

1. Copy every object to the new location with your provider's tools, such as `aws s3 sync`. Keep the same keys, or add or remove your `prefix` to match.
2. Change `S3_BUCKET`, `S3_ENDPOINT`, `S3_REGION` and `prefix` in your settings to the new values.
3. Edit the `location` block in `s3-media.json` to match: `bucket`, `endpoint` (`null` when you don't use one) and `prefix` (`""` when you don't use one).
4. Change `public_url` if the address visitors use changed.
5. Run `php vendor/bin/staticforge.php media:status`. It should print `Status: OK.`, which confirms every file is in the new bucket.
6. Commit the manifest and the config.

## Podcast episodes

This section applies only if your site uses the [StaticForge Podcast](https://github.com/calevans/staticforge-podcast) feature. That feature is optional: this package does not require it, and on a site without it everything else in this README works the same. Each file is uploaded exactly as it is in `content/`.

With the Podcast Feature, you don't change how you write episodes: `audio_file` and `video_file` keep their local paths.

```markdown
---
title: "Episode 12: Cold Brew"
category: episodes
audio_file: "/assets/audio/episode-12.mp3"
---
```

What happens:

* **Before upload,** the Podcast Feature builds a tagged copy of the MP3 (ID3 tags such as title and cover art) during the render. `media:upload` sends that tagged copy to S3, not the file in `content/`. The manifest records the hash of both.
* **After upload,** the feed enclosure and `{{ audio_url }}` point to the S3 URL. The package fills in the enclosure's length and type, and `itunes_duration`, from the manifest, so the Podcast Feature doesn't need the local file. Values you set in the episode's frontmatter win over the manifest. The manifest has a duration only if the build had one when you uploaded.
* **Show notes** use S3 URLs for any media they link to.

An episode that is already offloaded is not re-tagged when you change its frontmatter. The S3 copy keeps the tags it was uploaded with. To publish new tags, follow [Re-tag an offloaded podcast episode](#re-tag-an-offloaded-podcast-episode). To publish a new audio file, use [Replace a file](#replace-a-file).

**Length check.** For an episode the Podcast Feature tagged, the file that is uploaded must be exactly as long, in bytes, as the length the Podcast Feature reported for the episode. If it isn't, the run stops before uploading that file, with `is not the N bytes the podcast package recorded`. This protects you from publishing a partial file while the feed advertises a different length.

## Photo galleries

This section applies only if your site uses the [StaticForge Gallery](https://github.com/calevans/staticforge-gallery) feature, version 3.1 or later. That feature is optional: this package does not require it.

If you list `jpg`, `jpeg` or `png` in `extensions`, the gallery's images are offloaded like any other file, and the local copies are deleted. You don't change how you write galleries:

```
[[gallery path="assets/images/trip" id="trip"]]
```

What happens:

* The gallery asks, through its `GALLERY_COLLECT_IMAGES` event, for images that are not on disk. This package answers with every manifest object under the gallery's path, including those in subfolders.
* The gallery lists those images together with any still on disk, in the same order and with the same titles. Its `/assets/...` URLs are then rewritten to S3 URLs like any other link, including the "Load more" images.
* The gallery shows offloaded images whether or not the folder still exists in `content/`, so a fresh checkout that no longer has the images still renders the full gallery.

Gallery 3.0.x does not fire the event, so it shows no offloaded images. Upgrade it to 3.1 or later.

## Git

Commit `s3-media.json`. Do not ignore it. It is the only record of what is in your bucket. If it isn't committed, a deploy from a fresh checkout stops, and `media:prune` has no way to know what you retired.

Add the lock file to your site's `.gitignore`. It is created next to the manifest the first time you run a command that changes it, and it should not be committed:

```
s3-media.json.lock
```

Do ignore `.env`, as you already do. It holds your credentials.

## Limitations

These are known and are not worked around.

* **The package reads the command line to detect a deploy.** StaticForge has no way to tell a feature which command is running, so the package reads `argv`. It recognizes `site:upload`, abbreviations of it, and its `--test` and `--dry-run` options. If you run StaticForge any other way than its own CLI, the run counts as a normal build, and the deploy refuses to offload new files and tells you to run `media:upload` first. If the run is `site:upload` but its options can't be parsed, the deploy stops rather than guess whether it is a dry run.
* **An option that takes a value, placed before the command name, hides the deploy.** In `php vendor/bin/staticforge.php --url https://example.com site:upload`, the command line parser reads `https://example.com` as the command name. The package doesn't see a deploy, and the deploy stops with `run media:upload first`. Put options after the command name, or write the value with an equals sign: `--url=https://example.com site:upload`.
* **Core deletes offloaded files from your web server on the next deploy.** A file that `site:upload` offloaded has been recorded as uploaded. On the next deploy it is no longer in the build, so core treats it as stale and deletes it from the server. If more than 10 files, or 25% of the files core tracks, are stale in one deploy, core's delete guard stops the cleanup. Rerun with `--force-delete`: these deletions are expected.
* **The server connection sits idle while media uploads.** During a deploy, the connection to your web server is already open while files go to S3. A large upload can outlast the server's idle timeout, and then sending the pages fails after the media was offloaded. Run the deploy again; it recovers. To avoid it, use the [recommended workflow](#the-recommended-workflow).
* **Only the host in your site URL is matched.** Absolute links are rewritten only when they start with `SITE_BASE_URL` (and, during a deploy, `UPLOAD_URL`). A link that uses a different host, such as `www.example.com` when your site URL is `example.com`, is not rewritten. Protocol-relative links (`//example.com/...`), links to other hosts, and document-relative paths (`../x.mp3`) are not rewritten either.
* **Pages cached by `site:render --incremental` keep their old links.** See the next section.
* **Evicted podcast episodes are not re-tagged** when their frontmatter changes. Follow [Re-tag an offloaded podcast episode](#re-tag-an-offloaded-podcast-episode).
* **Offloaded image types can't get Responsive Images variants.** If you list `jpg` or `png` in `extensions`, the variants the Responsive Images feature builds from those files are no longer made.
* **A gallery that uses the legacy short path cannot be resolved once its folder is gone.** `path="trip"` is resolved under `assets/images/` by checking the folder on disk. Use the full path, `path="assets/images/trip"`.
* **Gallery 3.0.x shows no offloaded images.** Use gallery 3.1 or later.
* **CSS `url()` references are not rewritten.** Media linked from a stylesheet keeps its local path.
* **`--keep` lasts one run.** The next upload run deletes the local copy.
* **Commit the manifest.** A deploy stops when the manifest in your working tree lacks files that pages reference.

### Incremental builds

`site:render --incremental` is a faster build that reuses a page from the last build when it thinks the page hasn't changed. The dev server runs it for you. StaticForge marks it experimental.

Offloading a file changes none of the things StaticForge checks, so incremental builds don't notice it. A page is reused when its output file is newer than its source file, and nothing else the site depends on has changed since the last build: the site config (including `siteconfig.d/`), the template, `SITE_BASE_URL`, `composer.lock`, `.env`, the templates and features directories, and every page's frontmatter. `s3-media.json` is not on that list, and your frontmatter still says `/assets/audio/episode-12.mp3`.

A reused page is not written to disk again. So after `media:upload`, the pages in `public/` keep their local links until you edit the page or change something on that list. The deploy isn't affected: `site:upload` always renders every page fresh.

To get S3 links in `public/` right after an upload, run:

```bash
php vendor/bin/staticforge.php site:render --clean
```

`--clean` empties `public/` first, so every page is rendered again. Use a full `site:render`, not `--incremental`, for anything you publish.

## Troubleshooting

Messages are listed as you see them. In a deploy they appear after `S3MediaOffload:`. In `media:*` commands they appear on their own line.

### Settings problems

**`S3_BUCKET is required in .env`**
`S3_BUCKET` is missing or empty. Add it to `.env`.

**`S3_ACCESS_KEY and S3_SECRET_KEY must be set together`**
You set one of the two. Set both, or remove both to use the AWS SDK's default credentials.

**`S3_BUCKET must be 3-63 lowercase letters, digits, dots or hyphens, starting and ending with a letter or digit`**
The bucket name isn't a valid S3 bucket name. Use the exact name from your provider's console. Uppercase letters, underscores and spaces are not allowed.

**`S3_REGION must contain only lowercase letters, digits and hyphens`**
Use a region name such as `us-east-1`. Remove spaces, quotes and uppercase letters.

**`S3_ENDPOINT must be an https URL without credentials, query or fragment (http is accepted only for localhost)`**
Use a full address that starts with `https://`, such as `https://nyc3.digitaloceanspaces.com`. Remove any username, password, `?` or `#` part. For a MinIO server on your own computer, `http://localhost:9000` is accepted; `http://` for any other host is not.

**`s3_offload.extensions must be a list of file extensions without a dot, e.g. [mp3, mp4]`**
`extensions` is missing, isn't a list, or has an entry with a dot or other symbol. Use `extensions: [mp3, mp4]`.

**`s3_offload.public_url must be an https URL of plain host and path characters, without credentials, query or fragment`**
Use an address that starts with `https://`, such as `https://media.example.com`. Remove spaces, quotes, backslashes and any `?` or `#` part. For a host name with non-English letters, use its ASCII (punycode) form. See [Configuration](#configuration) for the allowed characters.

**`s3_offload.prefix must be slash-separated segments with no leading or trailing slash, ".." or backslash`**
Change `my-site/` to `my-site`. Don't use empty names, `..` or backslashes.

**`s3_offload.acl must be a canned ACL name such as public-read`**
Use a lowercase ACL name such as `public-read`, or `~` to send none.

**`s3_offload.key is not allowed: credentials belong in .env only`** (or `s3_offload.secret`)
Remove the entry from the YAML and put the value in `.env` as `S3_ACCESS_KEY` or `S3_SECRET_KEY`.

**`s3_offload.NAME is not a known setting; allowed: extensions, public_url, prefix, acl`**
The block has a key the package doesn't know, often a typo. Rename or remove it. Key names are case-sensitive.

**`s3_offload must be a mapping`**
The `s3_offload:` key has no settings under it, or it is a single value. Indent the settings under it.

**`S3 media offload is not configured: add an s3_offload block to the site configuration`**
You ran a `media:*` command with no `s3_offload` block and no `s3-media.json`. Add the block (see [Install](#install)).

**`s3-media.json exists but siteconfig has no s3_offload block`**
The manifest is in your project but the config isn't loading. Check that the file is `siteconfig.d/s3.yaml` (not `.yml`), and that it starts with `s3_offload:`.

During a normal build, these problems appear in the log as `S3MediaOffload: ...; media references will not be rewritten`, and your links keep their local paths. Fix the setting and build again.

### Manifest problems

**`s3-media.json is for bucket "..." but the configuration is bucket "..."`**
The bucket, endpoint or prefix in your settings doesn't match the manifest's `location`. If you changed buckets on purpose, follow [Move to another bucket](#move-to-another-bucket). If not, restore the old setting.

**`Manifest s3-media.json is not valid JSON: ...`**
The file was damaged, often by a merge conflict. Open it, remove the conflict markers, and keep every entry. `git log -p s3-media.json` shows earlier versions.

**`Manifest s3-media.json is not readable`** or **`... has an unsupported or missing version`**
Check the file's permissions. Check that it starts with `"version": 1`.

**`Manifest location is missing or malformed`**, **`Manifest location holds a bucket, endpoint or prefix that is not valid`**, **`Manifest contains an invalid key: ...`**, **`Manifest entry "PATH" has an invalid "FIELD"`**, **`Manifest "objects" must be an object`** or **`Manifest "retired" must be a list`**
Part of the manifest was edited by hand and no longer has the expected shape. Compare it with the example in [The manifest is the memory](#the-manifest-is-the-memory), or restore an earlier version with `git checkout -- s3-media.json`. The message names the entry and field to fix.

**`Cannot replace s3-media.json`**, **`Cannot open the temporary file next to ...`** or **`Cannot create a temporary file in ...`**
The package can't write in your project folder. Check that the folder and `s3-media.json` are writable by the user running the command.

**`Manifest path "..." is in both objects and retired`**
Remove the path from one of the two lists.

**`"..." is listed in retired; remove it from retired to offload it again`**
A local file has the path of a retired file. Remove the path from `retired`, or delete the local file.

### Upload problems

**`differs from the copy in S3; run media:upload --replace PATH`**
The local file at that path is not the file in S3. If you meant to publish a new version, run the command shown. If you didn't, restore the old file with `media:download PATH --force`.

**`Build output for PATH differs from ...; the build copy is partial or stale`**
The copy of the file in the build doesn't match your source. Run the command again. If it keeps happening, make sure no other process is changing the file.

**`Build output for PATH is not the N bytes the podcast package recorded; the build copy is partial or stale`**
The tagged copy of an episode isn't the length the Podcast Feature reported. Run the command again. If it keeps happening, make sure no other process is changing the file or the `public/` folder, then run `php vendor/bin/staticforge.php site:render` and check it for errors.

**`Another media operation is running; wait for it to finish`**
Another `media:upload`, `media:prune --force`, `media:download --force` or `site:upload` holds the lock on `s3-media.json`. Wait for it to end, then run your command again. If you are sure nothing else is running, a terminal or script may be stuck; close it. You never need to delete `s3-media.json.lock`.

**`This filesystem does not support file locks, so media operations cannot be serialised here`**
The folder holding `s3-media.json` is on a filesystem without file locking, such as some network shares and `/mnt` drives under WSL. Move the project to a local folder.

**`Cannot open the lock file s3-media.json.lock`**
The package can't create the lock file in your project folder. Check that the folder is writable by the user running the command.

**`S3 reports no object for PATH but the manifest expects N bytes; local copy kept`** (or `S3 reports N bytes for ...`)
The upload didn't arrive intact, or something changed or removed the object. Your local file is kept. Upload it again with `php vendor/bin/staticforge.php media:upload --replace=PATH`. You don't need to edit the manifest.

**`Upload of "KEY" failed: ...`** or **`HEAD of "KEY" failed: ...`**
S3 refused or didn't answer. The text after the colon is S3's reason. Common causes are a wrong region, wrong credentials, a name that doesn't match a bucket, or credentials without permission. Fix it and run again. Files that were already uploaded stay recorded.

A 403 on a missing object means your credentials lack `s3:ListBucket`. Without it, S3 answers 403 rather than "not found".

**`kept local copy of PATH (REASON)`**
The upload worked, but the package didn't delete the local file. Nothing is lost. The reason says why:

* `source changed during the run` or `source changed while it was being hashed`: you changed or replaced the file while the command ran. Run the command again.
* `path resolves outside the source directory`: the file is reached through a symbolic link that leads outside `content/`. The package never deletes it. Remove it yourself if you want it gone.
* `could not delete the local file`: check the file's permissions.
* `kept by --keep`: you asked for this.

**`Site generation failed; check the logs`** or **`N file(s) failed to render: ...`**
The render that `media:upload` runs failed, so nothing was uploaded. Run `php vendor/bin/staticforge.php site:render` to see the error for that page, fix it, and try again.

**`--replace is not a valid media path: ...`**
Give a path under `content/`, such as `assets/audio/episode-12.mp3`.

**`--replace needs a local source file that reaches the build; not found: PATH`**
The file at `PATH` isn't under `content/`, doesn't have an extension in `extensions`, or isn't part of the build, so there is nothing to upload. Nothing was sent. If the file is offloaded, restore it first with `media:download PATH`. Otherwise check the path, and that the file is under `content/assets/` or that an episode links to it.

### Deploy problems

**`this run was not detected as a site:upload deploy, so pages were rendered with local media URLs. Run media:upload first.`**
`site:upload` found media that isn't offloaded yet, but couldn't tell it was running a deploy. Run `media:upload`, commit `s3-media.json`, and deploy again. If you used an option with a value before the command name, move the option after it (see [Limitations](#limitations)).

**`pages link to media that was not offloaded: PATH`**
A page links to a file that is not in the manifest and didn't get uploaded. Check that the file is in `content/` and its extension is in `extensions`. Then run `media:upload`.

**`pages link to designated media that exists nowhere: PATH`**
A page links to a file with a designated extension that isn't in the manifest or in `content/`. Either the link has a typo, or you didn't commit the manifest that lists the file. Fix the link, or commit and pull the manifest.

**`media references could not be rewritten, so pages may link to local media: ...`**
While building for the deploy, the package failed to rewrite the media links in the pages listed. Nothing was sent. The log has an `S3MediaOffload: failed to rewrite ...` line for each page with the reason. Fix the page, then run `site:upload` again.

**`cannot parse site:upload options; refusing to guess whether this is a dry run.`**
The command line has an option that `site:upload` can't read, so the package can't tell whether you asked for `--test` or `--dry-run`. Check the options for typos and put them after the command name. Then run it again.

**`s3-media.json changed while the site was rendering. Run site:upload again.`**
Another media command changed the manifest after this deploy began building. Nothing was offloaded. Wait for the other command to finish, then run `site:upload` again.

**`the build did not initialise; refusing to upload`**
The package's build step did not run before the upload began. Run `site:upload` again. If it keeps happening, open an issue that describes how you run the deploy.

**`the upload directory is not this build's OUTPUT_DIR`** or **`cannot derive the build root from the upload event`**
The folder the deploy is uploading from isn't the folder the build wrote to. This isn't expected. Nothing was uploaded to S3 by the deploy. Run `media:upload`, commit `s3-media.json`, and open an issue that describes how you run the deploy.

**The deploy stops with "Delete guard: N stale files exceed the limit" after offloading.**
See [Limitations](#limitations). Rerun with `--force-delete`.

### Download and status problems

**`skipped PATH (exists locally; use --force to overwrite)`** or **`skipped PATH (appeared locally during the download)`**
A local file, or a link, is already at that path, or one appeared while the download ran. The command never overwrites it. Add `--force` to replace it.

**`Nothing in the manifest matches PATH`** or **`Not a valid media path: ...`**
The path isn't in `objects`. Check it against `s3-media.json`. Paths are relative to `content/`.

**`failed PATH: the downloaded file does not match the manifest size and sha256`**
The object in the bucket is not the file the manifest recorded. Someone changed or replaced it. Nothing is written to `content/`.

**`failed PATH: the destination resolves outside the source directory`**
A folder in the path is a symbolic link that leads outside `content/`. The package won't write through it. Replace the link with a real folder.

**`failed PATH: Download of "KEY" failed: ...`**
S3 refused or didn't answer. The text after the colon is S3's reason. Often the object is missing (`NoSuchKey`) or your credentials can't read it (`s3:GetObject`). If the object is missing, see the next entry.

**`Listing "PREFIX" failed: ...`**
`media:status` couldn't list the bucket. Check your settings and that your credentials have `s3:ListBucket`.

**`Missing from the bucket (broken links on the live site)`**
The manifest lists a file that isn't in the bucket under your prefix. Check `prefix`, `S3_BUCKET` and `S3_ENDPOINT`. If those are right, the object is gone. Follow [Upload a file that is missing from the bucket](#upload-a-file-that-is-missing-from-the-bucket). Don't edit the manifest.

### Prune problems

**`Refusing to prune: these retired paths are not designated media extensions: ...`**
A path under `retired` doesn't end in one of your `extensions`. Nothing was deleted. Check the manifest for a mistake and fix it. If you removed an extension from `extensions` on purpose, add it back before you prune.

**`failed KEY: ...`**, or **`Delete request failed: ...`**
S3 refused to delete that object. The text after the colon is S3's reason. Often your credentials lack `s3:DeleteObject`. The path stays in `retired`. Fix the cause and run `media:prune --force` again.

**`Nothing to prune: no paths are listed under "retired".`**
The `retired` list is empty. See [Retire a file](#retire-a-file).

**`S3MediaOffload: PATH is not in s3-media.json and not in the source tree`** (WARNING in the log)
A page links to a file with a designated extension that exists nowhere. Fix the link. The build keeps the link as written.

---

Part of the [StaticForge](https://calevans.com/staticforge) ecosystem.

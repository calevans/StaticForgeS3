# Plan: Photo galleries with offloaded images

Packages: `calevans/staticforge-gallery` 3.1.0, `calevans/staticforge-s3` 3.5.0. Core (StaticForge 3.4.2) is not changed.

## 1. Overview

`GalleryService::getImages()` lists a gallery by scanning `content/{path}`. Once `media:upload` offloads `jpg`, `jpeg` and `png` files and deletes the local copies, the scan finds nothing and the page renders "No images found".

The fix uses the direction that was proposed, with the changes below:

* The gallery fires its own event, `GALLERY_COLLECT_IMAGES`. The event carries the gallery path and the file paths found on disk. Listeners may add paths for files that are not on disk. The gallery knows nothing about S3 or any other listener.
* S3 listens for the event and adds every manifest object under the gallery path. S3 may know the gallery's public contract, in the same way that it already reads the Podcast feature's frontmatter.
* The gallery turns the combined list into image entries with its existing code: the `isImage` filter, title formatting, `src` encoding and sort. Titles and order are therefore the same whatever the source of each path.
* S3's existing `ReferenceRewriter` (MARKDOWN_CONVERTED 100, POST_RENDER 90) turns the gallery's `/assets/...` URLs into S3 URLs. The S3 listener does not create URLs.

### Results of checking the details

| Check | Result |
|---|---|
| Encoded `src` | Works. The gallery encodes the file name with `rawurlencode`, so the output never contains a space, `&`, `?`, `#`, `,` or a bracket. `PATH_CHARS` matches the whole path and `rewriteHtml()` decodes it with `rawurldecode()` before looking it up in the manifest. The gallery **path** is not encoded, however, so a path that contains a space breaks the match. See change G4. |
| "Load more" images (beyond `limit`, 20 by default) | **Bug, even without this feature.** These images are written as `json_encode($remainingImages)`, and the default flags escape slashes (`\/assets\/images\/...`). The rewriter's lookbehind then matches only `/assets` ("assets" is not designated), so these URLs are never rewritten. kathy-selfies has 220 images, so 200 of them would be broken links after offload. See change G5. |
| Sort order and titles | Unchanged for flat galleries. Entries are still built from the file name and sorted by `strcmp` on `src`. |
| Manifest holds only offloaded paths | Correct. S3 adds keys from `objects()` only, so `retired` paths are never added. |
| `isImage` applies to added paths | Yes. The gallery filters the combined list after the event, so a `.mp3` that a listener adds is dropped. |
| Event ordering | PRE_LOOP 100 (S3 loads the manifest) → PRE_RENDER 50 (ShortcodeProcessor; the gallery fires the event inside it) → MARKDOWN_CONVERTED 100 and POST_RENDER 90 (S3 rewrites). The manifest is loaded before the event fires, and the rewrite runs after the shortcode output exists. `.html` pages skip MARKDOWN_CONVERTED, and the POST_RENDER pass covers them. |
| Missing directory | **Gap.** The 220 images are tracked in git on calevans.com. After offload you `git rm` them, so a fresh checkout has no `content/assets/images/kathy-selfies/`, and `getImages()` returns `[]` before it does anything. See change G3. |
| Site without S3 | The event has no listeners, so the gallery works as it does now. |
| Site without the gallery | The event never fires. The S3 listener must not autoload or evaluate any gallery class at registration time. |

## 2. Event contract

* **Name:** `GALLERY_COLLECT_IMAGES`, also available as the constant `Calevans\Gallery\Events\CollectImagesEvent::NAME`.
* **Fired by:** `GalleryService::getImages()`, once for each gallery shortcode, during PRE_RENDER (ShortcodeProcessor, priority 50).
* **Class:**

```php
namespace Calevans\Gallery\Events;

class CollectImagesEvent extends \EICC\StaticForge\Core\Events\Event
{
    public const NAME = 'GALLERY_COLLECT_IMAGES';

    /**
     * @param string $galleryPath source-relative, no leading or trailing slash (after legacy resolution)
     * @param list<string> $files '/'-separated paths relative to the gallery directory
     */
    public function __construct(public readonly string $galleryPath, public array $files)
    {
        parent::__construct(self::NAME);
    }
}
```

* **Listener rules:** Listeners append paths relative to the gallery directory and never remove entries. The listener's priority does not matter. S3 uses 100.
* **What the gallery does after the event:** it drops each entry that is not a string or is not a safe relative path (see §6), drops entries that fail `isImage`, removes duplicates, builds the entries, and sorts them.

## 3. staticforge-gallery 3.1.0

| File | Change |
|---|---|
| `src/Events/CollectImagesEvent.php` | **New.** The class shown in §2. |
| `src/Services/GalleryService.php` | Add `EventManager $events` to the constructor. `FeatureFactory` autowires it, because core registers `EventManager::class` in the container. Restructure `getImages()`: |

* **G1.** Scan the directory as it does now, but collect paths **relative to the gallery directory** (`substr` of the pathname, with `DIRECTORY_SEPARATOR` converted to `/`). Do not build entries yet.
* **G2.** Fire `CollectImagesEvent($cleanPath, $files)`. Then filter with `isSafeRelative()` and `isImage()`, and remove duplicates with `array_unique`.
* **G3.** If the directory is missing, skip the scan but still fire the event. Log the "Gallery path not found" WARNING only when the final list is empty.
* **G4.** Build `src` as `'/' . implode('/', array_map(rawurlencode(...), explode('/', "$cleanPath/$relative")))`. For a flat gallery whose path has no special characters, the output is byte-identical to 3.0.1. Two outputs change: (a) a path segment that contains a space or other special characters is now encoded, which the rewriter needs; (b) a file in a subfolder now gets its real subfolder in `src` (3.0.1 dropped the subfolder, so those links were broken). Titles still come from the basename without its extension.
* Change `isImage(SplFileInfo)` to `isImage(string $path)`, using `strtolower(pathinfo($path, PATHINFO_EXTENSION))` with the same extension list.
* Add `isSafeRelative(string $path): bool`. It rejects an empty path, a leading `/`, a `\`, control characters, invalid UTF-8, and empty, `.` or `..` segments.
* **Gallery path rejection.** `getImages()` applies `isSafeRelative()` to the gallery path itself and returns `[]` (logging "Gallery path rejected") when it fails, before any scan or event. The public `isValidGalleryPath()` exposes the same check, so the shortcode shows an "Invalid gallery path" error instead of "No images found".

| File | Change |
|---|---|
| `src/Shortcodes/GalleryShortcode.php` | **G5.** Change `json_encode($remainingImages)` to `json_encode($remainingImages, JSON_UNESCAPED_SLASHES \| JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT)`. The output then has plain URL paths, and `HEX_TAG` keeps `</script>` from breaking out once slashes are no longer escaped. The shortcode also whitelists `id` (`^[A-Za-z][A-Za-z0-9_-]*$`) and `lastRow` (justifiedGallery's values), and escapes the lightbox `titleSrc` caption. Legacy `assets/images/` resolution is unchanged (see Limitations). |
| `src/Feature.php` | No change. `GalleryShortcode` still receives the service, and the service now carries the EventManager. |

Versioning: 3.1.0, a minor release, because the change adds an event, adds a constructor parameter to a service that is internal in practice, and fixes bugs. `require` stays `eicc/staticforge ^3.0`. Tag the release with `release.php`.

## 4. staticforge-s3 3.5.0

| File | Change |
|---|---|
| `src/Build/GalleryImages.php` | **New**, `final readonly`. It takes the `MediaManifest` in its constructor. `addOffloaded(CollectImagesEvent $event): void` returns without adding anything when `$event->galleryPath` is empty (the gallery refuses an empty path, so the whole manifest is never handed to it). Otherwise it computes `$prefix = $event->galleryPath . '/'`, and for each key in `manifest->objects()` that starts with `$prefix`, appends `substr($key, strlen($prefix))` to `$event->files`. It adds nested keys too, because the gallery scan is recursive. It does not filter by `extensions`, because the manifest decides what is offloaded, the same rule the rewriter follows. |
| `src/Feature.php` | Add `private ?GalleryImages $gallery = null`. Set it to null in `prepare()`, and set it in `install()` to `new GalleryImages($ready->manifest)`. This is the same pattern `PodcastFrontmatter` uses. Add the handler shown below. |
| `phpstan.neon` | Add `handleGalleryCollectImages` to the shipmonk dead-method ignore list. |
| `composer.json` | `suggest`: the gallery. **Not** `require`, **not** `require-dev`, **not** `conflict`. phpstan gets the event class from a stub (`phpstan/stubs/CollectImagesEvent.stub`, listed under `stubFiles`), and the tests load a fixture class with the same name from `tests/`. The class is not on the autoloader at runtime, so `instanceof` against it is false without an autoload error when the gallery is absent. |

```php
/**
 * Not typed as CollectImagesEvent: the gallery package is optional, and instanceof on an absent class is false.
 * The event name is a literal, not the gallery constant, because attribute arguments are evaluated at registration.
 */
#[EventListener('GALLERY_COLLECT_IMAGES', priority: 100)]
public function handleGalleryCollectImages(Event $event): void
{
    if (!$event instanceof CollectImagesEvent) {
        return;
    }
    try {
        $this->gallery?->addOffloaded($event);
    } catch (Throwable $e) {
        $this->rewriteFailed("failed to list offloaded gallery images for {$event->galleryPath}: {$e->getMessage()}");
    }
}
```

If the handler fails, `rewriteFailed()` records the failure in `BuildState`, so a deploy stops instead of publishing a gallery with missing images. This is the same rule the other listeners follow.

No change is needed in `ReferenceRewriter`, `MediaResolver` or `DeployGate`. A gallery `src` resolves through rows 2 and 3 of the resolution table: in a normal build, the S3 URL when the local copy is gone and the local path when it exists; in a deploy, always the S3 URL. A file that is still local in a deploy is promised and uploaded as it is now.

### Compatibility

| Installed | Behaviour |
|---|---|
| s3 3.5 + gallery 3.1 | Offloaded images appear in the gallery with S3 URLs. |
| s3 3.5 + gallery ≤ 3.0.x | The event never fires, so behaviour is the same as s3 3.4.0 (offloaded images are missing). The README tells you to upgrade. |
| s3 3.5, no gallery | The listener is registered but never called. The `use` statement and `instanceof` do not autoload the class. |
| s3 3.4 + gallery 3.1 | The event has no listener, so the gallery shows local files only. |

`require` stays `eicc/staticforge ^3.4` and `php ^8.5`.

## 5. Tests

Use core's real `EventManager` in all tests, not a mock.

**Gallery** (`tests/Unit/Services/GalleryServiceTest.php`, `tests/Unit/Shortcodes/GalleryShortcodeTest.php`, new `tests/Unit/Events/CollectImagesEventTest.php`):

* With no listeners, a flat fixture produces output identical to 3.0.1: the `src`, `thumb`, `alt` and `title` values and their order.
* The event fires once, with the clean gallery path and the disk files relative to the gallery directory.
* Listener-added files are merged and sorted with the disk files, and their titles are formatted the same way.
* A path that is both on disk and added by a listener appears once.
* An added `.mp3`, `../x.jpg`, `/x.jpg`, `a\b.jpg`, `a//b.jpg`, or a name with a control character, is dropped.
* With the directory missing, the event still fires, the images the listener added are returned, and no WARNING is logged. With the directory missing and no listener, the result is `[]` and the WARNING is logged.
* A nested file's `src` includes the subfolder. A gallery path that contains a space is encoded in each segment.
* Shortcode with `limit=1`: the JSON for the remaining images contains `"/assets/...`, not `\/`. A title containing `</script>` appears as `</script>`.
* Update the existing tests for the new constructor parameter.

**S3** (new `tests/Unit/Build/GalleryImagesTest.php`, plus `FeatureTest.php`). The rewriter cases are tested in `FeatureTest.php`, not in `ReferenceRewriterTest.php`:

* `GalleryImages` adds keys under the prefix as relative paths. It includes nested keys and excludes a sibling prefix (gallery `trip`, key `trip2/a.jpg`). Retired paths are not added. An empty manifest adds nothing.
* Feature:
  * The handler is registered under `GALLERY_COLLECT_IMAGES`.
  * It does nothing with a plain `Event`.
  * It does nothing when unconfigured or before PRE_LOOP.
  * When configured, it adds offloaded entries.
  * If it throws, a failure is recorded in `BuildState`.
* Rewriter (in `FeatureTest.php`):
  * `/assets/images/a%20b.jpg` resolves to `assets/images/a b.jpg` and is re-encoded in the URL.
  * A JSON string `"/assets/images/a.jpg"` inside `<script>` is rewritten.
  * `"\/assets\/images\/a.jpg"` is not rewritten. This test documents why G5 is needed.
* End to end: not automated. `SiteFixture` cannot load a second feature, so the check is the manual step in §8 (steps 4 and 7). The goal: a gallery page with `limit=1`, two manifest objects and no local files renders S3 URLs in both the `<img>` and the JSON.

QA loop for each package: `lando phpunit`, `lando phpstan` (`composer check` in S3), and phpcs.

## 6. Security

* **Paths from listeners are untrusted input to the gallery.** `isSafeRelative()` rejects traversal, absolute paths, backslashes and control characters. Each segment is encoded with `rawurlencode`, and `htmlspecialchars` (already in place) escapes the attributes. Manifest keys have already passed `MediaManifest::isValidKey()`.
* **Script context.** Unescaped slashes remove the accidental protection that `<\/script>` gave. `JSON_HEX_TAG|AMP|APOS|QUOT` restores it.
* **Load-more injection: fixed in 3.1.0 (decision 2).** The "Load more" JavaScript used to join `image.title` and `image.src` into HTML without escaping them, so a file name containing `"` or `<` could inject markup. It now builds the elements with jQuery `attr()`.
* **Lightbox caption.** Magnific Popup inserts the caption with `.html()`, so `titleSrc` escapes it and the caption is shown as text.
* **`id` and `lastRow`.** `id` ends up in HTML attributes, a jQuery selector and JavaScript variable names, so it must match `^[A-Za-z][A-Za-z0-9_-]*$`. `lastRow` is limited to justifiedGallery's values and falls back to `nojustify`.
* **Gallery-path rejection.** A gallery path with `.`, `..`, empty segments, backslashes, control characters or invalid UTF-8 (or an empty path) is refused, so it can neither leave the source directory nor produce a protocol-relative `src`.
* S3 adds no network calls, file writes or secrets. The listener only adds names. Uploads and deletes remain under `DeployGate` and `MediaOffloader`.
* The handler failing stops a deploy (`rewriteFailed`), so it cannot publish a gallery that points at files that do not exist.

## 7. Documentation

* **Gallery README:**
  * Add an "Events" section covering the name, the payload, the listener rules, and the filters the gallery applies afterwards (§2). Note that the event fires even when the directory is missing.
  * Add release notes for 3.1.0: nested `src` fixed, path segments encoded, JSON slashes unescaped.
* **S3 README:**
  * Requirements: add the gallery as optional, version 3.1 or later.
  * Add a "Photo galleries" section after "Podcast episodes": what happens, that the feature needs gallery 3.1, and that the gallery shows offloaded images whether or not the folder still exists.
  * Limitations:
    * A gallery that uses the legacy short path (`path="trip"`, resolved under `assets/images/`) cannot be resolved once its folder is gone, so use the full path.
    * Gallery 3.0.x shows no offloaded images.
    * Offloading `jpg`/`png` removes Responsive Images variants. This limitation is already listed; repeat it here.
* `documents/catalog_entry.md`: mention gallery support.

## 8. Rollout on calevans.com (`jeevs:/srv/sites/calevans.com`)

Current state: gallery 3.0.1 and s3 3.4.0 are installed. There is no `s3_offload` block yet, and no `siteconfig.d/`. `.env` already has the `S3_*` keys. One gallery, `[[gallery path="assets/images/kathy-selfies" id="kathy-selfies"]]`, has 220 flat `.jpg` files, all tracked in git. The working tree has uncommitted changes (`composer.json`, `composer.lock`, two templates, new PNGs), which need to be committed or set aside before you start.

1. Release gallery 3.1.0, then s3 3.5.0 (`release.php` in each repo).
2. On jeevs, run `composer update calevans/staticforge-gallery calevans/staticforge-s3`.
3. Add `s3_offload: { extensions: [jpg, jpeg, png], public_url: …, prefix: … }` to `siteconfig.yaml`.
4. Run `site:render`. Check that the kathy-selfies page lists 20 `<img>` elements plus 200 JSON entries, all still using local paths.
5. Run `media:status` and review the list of files that would be offloaded. This includes every published jpg and png on the site, not only the gallery's.
6. **Destructive step: confirm with the user first.** Run `media:upload`, which uploads the files and deletes the local copies. They can be recovered from git and with `media:download`.
7. Run `site:render --clean`. Then `grep -c '/assets/images/kathy-selfies' public/kathy-selfies*/index.html` should return 0 (all URLs point to S3). Check the page in a browser, including "Load more".
8. Commit `s3-media.json`, `.gitignore` (`s3-media.json.lock`), the config, and `git rm` of the offloaded images.
9. Run `site:upload --test`, then `site:upload`. Expect core's stale-file delete guard to require `--force-delete`, as described in the README.
10. Verification of the fresh-checkout case: in a scratch clone, without the kathy-selfies folder, `site:render` still shows 220 images.

## 9. Decisions (Cal, 2026-12-09)

1. Gallery `src` changes for special-character and subfolder paths: approved.
2. Escape titles and URLs in the Load-more JavaScript in gallery 3.1.0: approved.
3. Gallery as `require-dev` of staticforge-s3: **not approved**. Use a phpstan stub and a test fixture instead (section 4).
4. No `conflict` with gallery below 3.1: approved.

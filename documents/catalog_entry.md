Replacement for the "S3 Media Offload" entry in `staticforge/content/features/external-features.md`. Paste it over the existing three lines, keeping the same position in the list.

```markdown
### **[S3 Media Offload](https://github.com/calevans/StaticForgeS3)**
(`calevans/staticforge-s3`)<br />
Keeps the media you choose, such as `mp3` and `mp4` files, in an AWS S3 bucket (or an S3-compatible service) instead of in your repository and on your web server. Pages, feeds and frontmatter keep their normal local paths in your content, and every build renders them as S3 or CDN URLs. Adds `media:upload`, `media:download`, `media:status` and `media:prune` commands, records what it uploaded in a `s3-media.json` file you commit, and offloads automatically during `site:upload`. Works with the Podcast Feature and the Gallery Feature (3.1 or later) when a site uses them, and does not need either.<br /><br />
```

Notes for the owner:

- The link points to the repository as it is named on GitHub, `calevans/StaticForgeS3`.
- The existing text says "images". The package offloads only the file extensions you list, and image types cannot get Responsive Images variants once they are offloaded, so the new text names audio and video as the examples.

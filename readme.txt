=== Media Continuity ===
Contributors: silas2209
Tags: media, replace, upload, bulk, attachments
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Replace existing media files during upload while preserving their attachment IDs.

== Description ==

**Replace multiple files in a single upload.** Unlike media replacement plugins that require opening and replacing each item individually, Media Continuity matches a batch of uploaded filenames to existing media automatically.

The plugin works immediately when activated and has no settings page. A unique matching filename replaces the existing file. The attachment ID, title, alt text and existing associations are retained.

Supported upload paths include WordPress Media Library and editor AJAX uploads, the Media Library and legacy editor browser uploaders, and multipart or raw requests to the `/wp/v2/media` REST endpoint. CSV imports, plugin and theme installations, URL sideloads and third-party upload implementations are not intercepted.

Matching uses the sanitized filename including its extension, including the original filename of scaled images, and is case-sensitive. New filenames follow the standard WordPress upload path. Ambiguous matches, insufficient permissions and errors are rejected.

**Warning:** Activation immediately enables overwriting. A matching upload affects all pages using the existing attachment. Back up the site before replacing large numbers of files.

Replacement requires `upload_files` and permission to edit the existing attachment. WordPress validates the upload; its MIME type must match. Only existing local files inside the uploads directory are replaced; symbolic links are rejected. A file lock prevents concurrent replacement of the same original.

Before overwriting, originals, known image sizes, image-edit backups and relevant metadata are temporarily backed up. Metadata and image sizes are regenerated after replacement. Caught failures trigger a restoration attempt. If restoration fails, backups are retained and their location is written to the PHP error log. A hard process termination is not transactionally protected. Image-edit backups are removed after successful replacement.

Browser, page or CDN caches may serve old content for unchanged URLs. Stored URLs may change if WordPress scales an image differently.

The plugin has English source strings. Translations are loaded from installed WordPress language packs. The directory icon combines the `image` and `replace` icons from `@wordpress/icons`.

== Installation ==

1. Install and activate the plugin.
2. Upload files with matching names through a supported media uploader. Multiple files can be uploaded together.
3. Deactivate the plugin to disable automatic replacement.

== Development ==

See [DEVELOPMENT.md](DEVELOPMENT.md) for the development and testing guide.

== Changelog ==

= 1.1.0 =
* Rename the plugin and technical identifiers to Media Continuity.
* Preserve existing media replacement behavior and attachment identities.
* Use WordPress language packs instead of explicitly loading the bundled translation files.

= 1.0.0 =
* Standalone automatic media replacement including WordPress media and REST media uploads.
* Unit, WordPress integration and HTTP upload tests.

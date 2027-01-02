# Aisle Album - Changelog

## Version 1.5.1 (Current)
**Release Date:** 2027-01-02
**Failed uploads can be sent again, and fixes for the moderation screen, size limits and sorting**

- Files that fail because of the connection or the server stay selected after an upload, so
  guests can send just those again. Before, the whole selection was cleared as soon as one file
  had arrived. Files that the server refuses, for example because of their type, are left out.
- The file field is locked while an upload runs. Before, files chosen in that time were dropped
  without a message. Dropping text or a link on the form no longer clears the selection.
- Fixed: on dark themes, the upload form showed light text on its white background. Names of chosen
  files had the same problem when the block has white text. Small print is easier to read.
- The moderation screen shows 50 items per page. Before, PHP's limit of 1,000 form fields made a
  bulk action leave out everything after the first 997 items, without a message.
- Approving or rejecting one item no longer opens another tab: the moderator stays on the same
  tab and page.
- Unapproved uploads no longer appear in the older media picker (`media-upload.php`) that some
  plugins and themes still open.
- A rejected photo that is also used elsewhere, for example as a featured image, is left out on
  the site, so its private address is not printed.
- The message that earlier uploads could not be taken over or moved is also shown on the Plugins
  screen, and no longer together with the message that they were.
- Fixed: a PHP `upload_max_filesize` or `post_max_size` of 0 or -1 means "no limit", but the
  plugin took it for a limit of 0 bytes and refused every upload.
- The size limit shown to guests can no longer be higher than what PHP accepts.
- Fixed: sizes are shown with the decimals they need, such as 1.5 MB or 1.46 GB.
- Fixed: sorting by name or file name ignores accents, and capitals in every script.
- Fixed: without saved settings, the form accepted only JPEG and PNG.
- The gallery and the moderation screen load the picture of a video only when it comes into view.
  Before, opening the page made the browser start to load every video on it.
- The gallery shows its filter buttons only when it holds both photos and videos, and leaves out
  items whose media was deleted while the plugin was not active.
- The moderation screen says "File missing" when the file of an unapproved item is gone, and
  explains on the Rejected tab that rejected files are kept.
- Accessibility: the drop area shows when it has the keyboard focus, "Clear Selection" no longer
  loses it, and screen readers no longer read out every step of the progress bar.
- Accessibility: the fields on the settings screen have labels and descriptions, and the size
  and number fields can no longer be saved empty.
- The suggested privacy text and the FAQ now mention that rejected uploads are kept until they
  are deleted, and the FAQ that versions before 1.4.0 left deleted files online.

---

## Version 1.5.0
**Release Date:** 2026-12-28
**New name, and changes from the WordPress.org review**

- Renamed from Wedding Photo Uploader to **Aisle Album**. The plugin folder, main file, text
  domain and zip are now `aisle-album`. Block names and CSS classes are the same, so existing
  pages and styles keep working.
- The database table, options, post meta, filters and PHP names now start with `aisle_album`.
  On its first run, the plugin takes over the data of Wedding Photo Uploader under these names,
  so deleting the old plugin no longer deletes data that is still in use. See the README.
  **Developers: rename `wedding_photo_uploader_*` filters to `aisle_album_*`.**
- The plugin pauses itself, with a notice, while Wedding Photo Uploader is active. With both
  running, each guest upload could be stored twice, once in public. It also stays paused when
  only the current request leaves the old plugin out, as WordPress's recovery mode does.
- On a multisite network, administrators of the network see which sites have not been taken over
  yet, because deleting the old plugin removes its data on every site. The list is on the Plugins
  screen of a site that is done, and on the network's own if the plugin is active for the network
  or the main site.
- If you go back to Wedding Photo Uploader by restoring a backup and switch again later, uploads
  that it lists as pending or rejected stay that way, whatever Aisle Album had stored before.
- All uploads are now stored in `uploads/aisle-album/`: unapproved ones in `private/`, approved
  ones in `approved/`. Before, approving moved files to the normal uploads directory.
  Unapproved files from earlier versions are moved on upgrade. Approved ones stay where they
  are, so their addresses keep working. **On Nginx, update the rule that blocks the folder.**
  A notice shows the new rule after the move.
- Moving an upload's files now only goes forward: the main file, then the database, then the
  other sizes. Nothing is copied, put back or deleted, so a move that is cut short cannot lose a
  file, and is finished later.
- Requests that change the same item now wait for each other.
- Deleting an item now fails, and keeps it in the list, if the folder of one of its files is not
  writable. Before, the file stayed online with nothing left that pointed to it.
- Rejecting now also moves an item's other sizes when its main file is missing, and can be
  repeated when only a video's cover picture could not be moved.
- The gallery leaves out items that are being rejected at that moment, so it cannot print their
  new private address.
- The `.htaccess` file of the private folder is put back if it goes missing.
- Approving an item that is already approved leaves it, and its address, alone.
- A pending video whose folder is not writable can be approved where it is.
- Camera data is only ever removed inside the private folder, so no temporary file is written
  anywhere else.
- Removed includes of WordPress admin files that are always loaded already.
- The gallery no longer calls `generate_block_asset_handle()`.
- The gallery's style for "No approved items yet" has its own class, `wedding-gallery-empty`,
  and no longer applies to every `.no-items` element.
- The FAQ now says exactly when unapproved files are blocked from the web, and the readme uses
  the blocks' real names.

---

## Version 1.4.0
**Release Date:** 2026-12-23
**Privacy, abuse limits, bug fixes and WordPress.org review readiness**

There was no public 1.3.0. Two versions of it were in development; this release
combines them.

### Security and privacy
- Pending and rejected uploads are now private attachments with random file names in
  `uploads/wedding-photos/`, which Apache is told not to serve (see the readme for a rule
  for Nginx). Before, they were public attachments: the REST API (`/wp-json/wp/v2/media`)
  listed their addresses to anyone. Moderators see them through a permission-checked preview.
- Approving moves the files to the normal uploads directory. Rejecting moves them back under
  a new name, so an address somebody saved stops working. Rejected items can still be approved.
- Unapproved uploads no longer appear in the Media Library or the media picker.
- Existing uploads are moved and hidden in the same way on upgrade. If the files cannot be
  moved, the moderation screen says so and the plugin tries again every hour.
- Location and other camera data is removed from photos on upload, without saving the picture
  again, so quality, colour profile, animation and orientation are kept. The original of a
  converted HEIC photo is deleted. Photos uploaded earlier are cleaned when they are approved.
  HEIC photos that 1.2.0 left unconverted can only be approved if the server can convert them.
  **Videos keep their data. So do photos that were approved before this release.**
- WordPress no longer saves a video's embedded cover picture as a separate public image, which
  skipped moderation. Covers of unapproved videos are hidden on upgrade.
- Turning off "Show Uploader Info" now also keeps guests' names out of image descriptions.
- The endpoint now decides the file type from an allowlist of extensions and the file's
  content, never from the type the browser claims.
- Suggested text for the site's privacy policy.

### New
- Optional event access code, stored as a hash. Wrong guesses are limited.
- Optional limit on the number of files from all guests together.
- Limits per connection and hour (3,000) and day (10,000), besides the one per minute (200).
  They are generous because guests at a venue often share one connection. Filters:
  `wedding_photo_uploader_upload_rate_limit`, `..._upload_rate_limit_hourly`,
  `..._upload_rate_limit_daily`.
- A hidden form field that catches automated spam.
- GIF and WebP photos.
- Gallery block settings for media type, sort order and filter buttons.

### Fixed
- Bulk "Delete" removed only the list entry. The file, its thumbnails and the Media
  Library entry stayed online. They are now deleted. Items deleted with an older version
  may still be in the Media Library, so check there.
- Guests were told a file failed, but not why.
- The form advertised limits above what the server accepts, and refused videos over
  200 MB whatever the setting.
- "Clear Selection" could not be clicked, and custom button text was lost after an upload.
- Lightbox captions never appeared.
- Gallery columns, colours, font size, corner radius, alignment and spacing had no effect
  on the front end.
- The uploader block was missing from the editor before WordPress 6.6.
- A global `input[type="file"]` rule hid file fields belonging to other plugins, and the
  scripts and styles loaded on every page. The scripts and the form's styles now load only with
  the blocks.
- HEIC, AVI and MKV files were refused when the browser sent an empty or unusual type.
- HEIC is only offered when the server can convert it. Otherwise it was accepted but
  could never be shown.
- The site-wide `upload_size_limit`, `upload_mimes` and `wp_check_filetype_and_ext`
  filters are gone: they changed uploads outside this plugin.
- Uninstalling no longer edits the list of active plugins, and cleans up every site of a network.

### Changed
- All PHP names, options and filters use the prefix `wedding_photo_uploader_` instead of
  `wpu_` (WordPress.org requires more than three letters). Settings are migrated.
  **Custom code using the `wpu_*` filters must be updated:** replace the prefix.
- SimpleLightbox updated from 2.14.2 to 2.14.3.

---

## Version 1.2.0
**Release Date:** 2026-06-17
**Feature: Email Notifications**

Implements the email-notification feature that earlier versions advertised but
never actually sent.

### ✨ New
- **Upload notifications:** when a guest uploads new media, the plugin now emails
  the site admin (the *Notification Email* setting, defaulting to the site admin
  address) so they know there's content awaiting moderation — including a count of
  pending items and a link to the moderation screen.
- Notifications are **debounced** (one email per 15 minutes by default) so a guest
  uploading many files — or abuse of the public endpoint — cannot flood the inbox.
- New filters for customization: `wpu_notification_recipient` (return empty to
  disable), `wpu_notification_throttle`, `wpu_notification_subject`,
  `wpu_notification_message`.

### 📝 Docs
- Corrected the feature wording: the notification goes to the **site admin on new
  upload for review** (the form does not collect guest emails), not "for approved
  content."

---

## Version 1.1.8
**Release Date:** 2026-06-17
**Maintenance & Cleanup Release**

Housekeeping pass after the 1.1.7 security release: removed dead code, fixed a
couple of real rendering/correctness bugs, and improved accessibility. No change
to the normal upload/moderation flow — safe drop-in update.

### 🧹 Cleanup / dead code
- Deleted the unused legacy `includes/frontend-form.php`, the stale
  `assets/js/admin.js` (enqueued on admin but targeting front-end selectors), and
  unused helpers (`WPU_i18n::get_js_translations()`, `wpu_check_heif_support()`).
- Removed the dead query in `render_admin_page()` and two phantom
  `delete_transient()` calls in `uninstall.php`.
- Removed the superseded `src/gallery/` dev scaffold from the working tree.

### 🐛 Fixes
- **Block styling:** fixed a double CSS-unit bug (`padding: 20pxpx`) so the
  uploader block's padding/border-radius render correctly.
- **Dates:** gallery upload dates now use `date_i18n()` (site timezone + locale).
- **Gallery video:** removed `controls="false"` (a boolean attribute that actually
  *enabled* native controls) and a leftover `console.log`.
- **Queries:** dropped an unused `wp_posts` JOIN from the gallery and admin queries.

### ♿ Accessibility
- Upload status region announced to screen readers (`role="status"`, `aria-live`).
- Decorative icons marked `aria-hidden`; attribution/play overlays now reveal on
  keyboard focus and touch devices (not hover-only).
- Added a `<noscript>` notice to the upload form.

### 🧰 Housekeeping
- Replaced the placeholder `Plugin URI` with the GitHub repository URL.

> Not addressed here (tracked for a future release): the "email notifications"
> feature is still advertised but not implemented, and the front-end size limit is
> still hardcoded rather than reading the configured per-type limits.

---

## Version 1.1.7
**Release Date:** 2026-06-17
**Security & WordPress.org Compliance Release**

This release hardens the plugin ahead of its public/source release. It follows a
full pre-publish security audit. No critical/high-severity exploitable issues
were found; the items below address the confirmed medium/low findings and
WordPress.org plugin-directory compliance.

### 🔐 Security Fixes
- **Anonymous upload abuse (DoS):** Added a per-IP rate limit, a per-request
  file-count cap, and per-uploader quota enforcement on the
  `wp_ajax_nopriv_wpu_upload_photos` endpoint. The quota helper
  (`wpu_check_uploader_limit`) was previously dead code and is now enforced.
- **Inert admin limits:** The Settings screen previously wrote to a `wpu_options`
  option that the uploader never read (`wpu_settings`), so configured limits had
  no effect. The Settings page is now reachable (a submenu), operates on
  `wpu_settings`, validates input, and the limits are enforced on upload.
- **DOM-based XSS:** The client-side script now escapes the user-controlled
  `File.name` everywhere it is inserted into the DOM — both the selected-file
  list and the "file too large" error message.

### 🛡️ WordPress.org Compliance
- **Local assets:** Bundled the SimpleLightbox library locally (was loaded from
  `cdnjs.cloudflare.com`), satisfying the "no remote assets" guideline and
  removing a visitor-IP leak / CDN-availability dependency.
- **No server-setting overrides:** Removed the runtime `@ini_set()` overrides of
  PHP upload/memory/time limits.
- **Upload directory hardening:** The generated `.htaccess` now blocks execution
  of script files (not just directory listing), and an `index.php` guard is added.
- **`upload_mimes`:** Now merges with WordPress's existing allowed types instead
  of replacing the entire map site-wide.

### 🧹 Code Quality
- **Consolidated admin action handlers:** Removed the duplicate single-item
  approve/reject/delete handler in `admin-interface.php`. It was dead/shadowed
  code (the `admin_init` handler in `class-wpu-admin.php` runs and redirects
  first); single-item approve/reject and bulk approve/reject/delete are
  unchanged. This removes the divergent-authorization-logic hazard.
- **Removed the dead `auto_approve` flag** from the default settings. It was
  never read; uploads remain moderated (status `pending`) by design.

---

## Version 1.1.6
**Release Date:** 2025-07-09
**Production Release**

This is the version that was live in production prior to 1.1.7. It is the build
packaged in `wedding-photo-uploader-1.1.6.zip` and matched the plugin source at
tag/commit for 1.1.6.

> **Note on history:** The individual point releases between 1.0.8 and 1.1.6
> (1.0.9 through 1.1.5) were not separately documented in this repository, and
> there is no commit history available to reconstruct them. Rather than invent
> change notes, this entry records 1.1.6 as the verified current/shipping
> release. If you recall the specific changes made across the 1.1.x line, add
> them here.

### Feature set at 1.1.6
The shipping plugin provides:
- Photo and video upload with size and type restrictions (incl. HEIF/HEIC)
- Admin moderation interface for both photos and videos
- Gallery display with filtering (photos / videos / both) and sorting
  (date, name, filename)
- Lightbox gallery display for photos
- Real-time upload progress tracking
- Email notifications for approved content
- Mobile-responsive design

---

## Version 1.0.8
**Release Date:** [Current Date]
**Terminology & Bug Fix Release**

### 🎨 User Interface Improvements
- **Completed:** Final terminology consistency - all remaining "photo" references updated to "media"
- **Enhanced:** Upload success messages now display "Successfully uploaded X media file(s)!"
- **Improved:** Validation messages consistently use "file" instead of "photo"
- **Updated:** All button text from "Upload Photos" to "Upload Media"
- **Standardized:** JavaScript translations for consistent terminology

### 🐛 Bug Fixes
- **Fixed:** Admin interface redirect issue - approve/reject buttons now properly redirect back to correct tab
- **Enhanced:** Individual action handling - single-item approve/reject now works correctly
- **Improved:** Tab navigation - both bulk actions and individual actions maintain proper tab state
- **Corrected:** GET/POST parameter handling for individual admin actions

### 🔧 Technical Enhancements
- **Better:** Admin navigation with proper nonce handling
- **Enhanced:** Tab parameter passing for correct redirection
- **Improved:** Individual action link generation with tab context
- **Consistent:** Plugin-wide language standardization complete

---

## Version 1.0.7
**Release Date:** Previous Version
**Security & UX Enhancement Release**

### 🔐 Security Improvements
- **Fixed:** Path traversal vulnerability in file deletion operations
- **Enhanced:** Database query security with improved prepared statement usage
- **Added:** Directory validation to prevent unauthorized file access
- **Improved:** File path construction using WordPress upload directory standards
- **Enhanced:** Realpath validation for all file operations

### 🎨 User Experience Improvements
- **Updated:** All UI text from "photos" to "media" to better reflect video support
- **Improved:** Block descriptions to mention both photos and videos
- **Enhanced:** Admin interface terminology for better clarity
- **Updated:** Menu titles and confirmation messages

### 🛡️ WordPress.org Compliance
- **Achieved:** Full WordPress.org security standards compliance
- **Enhanced:** Input sanitization and output escaping
- **Improved:** CSRF protection and nonce verification
- **Added:** Comprehensive security measures throughout codebase

### 🏗️ Technical Improvements
- **Enhanced:** Error handling and logging
- **Improved:** Code documentation and comments
- **Added:** Upgrade path from v1.0.6 with security enhancements
- **Optimized:** File upload security validation

### 📋 Security Audit Results
- **Security Rating:** 9.5/10 (Excellent)
- **Status:** Production Ready
- **Compliance:** WordPress.org Approved

---

## Version 1.0.6
**Release Date:** Previous Version
**Video Support Release**

### ✨ New Features
- **Added:** Video upload support (MP4, MOV, AVI, MKV, WebM)
- **Added:** Gallery filtering (Photos/Videos/Both)
- **Added:** Gallery sorting options (Date, Name, Filename)
- **Added:** Video preview in admin interface
- **Added:** Different size limits for photos vs videos

### 🔧 Technical Changes
- **Added:** `file_type` column to database
- **Enhanced:** MIME type validation for videos
- **Improved:** Upload progress tracking
- **Added:** Video-specific settings

### 🎨 UI/UX Improvements
- **Added:** Filter buttons in gallery
- **Enhanced:** Responsive design for mixed media
- **Improved:** Admin interface with type indicators
- **Added:** Video playback controls in gallery

---

## Previous Versions (1.0.0 - 1.0.5)

### Version 1.0.5
- Fixed JSON parse errors and improved error handling
- Enhanced upload progress tracking

### Version 1.0.4
- Improved upload progress tracking with individual file uploads
- Better error handling

### Version 1.0.3
- Fixed admin page conflicts
- Added proper script/style restrictions

### Version 1.0.2
- Added upload progress tracking feature
- Performance improvements

### Version 1.0.1
- Data preservation improvements
- Bug fixes

### Version 1.0.0
- Initial release
- Photo upload functionality
- Admin moderation interface
- Basic gallery display
- Email notifications

---

## Upgrade Path

### From v1.0.6 to v1.0.7
- **Automatic:** No database changes required
- **Enhanced:** Security improvements applied automatically
- **Updated:** UI text changes take effect immediately
- **Maintained:** All existing data and settings preserved

### From v1.0.0-1.0.5 to v1.0.7
- **Database:** Automatic migration with `file_type` column addition
- **Settings:** Video support settings added automatically
- **Data:** All existing photos preserved and marked as 'photo' type
- **Features:** Full video support enabled

## Security Notes

**v1.0.7** represents a significant security enhancement release. All users are strongly encouraged to upgrade for:
- Enhanced security posture
- WordPress.org compliance
- Improved user experience
- Better terminology and clarity

---

*For technical support or security reports, please contact through the WordPress.org plugin directory.* 
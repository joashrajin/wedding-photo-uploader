=== Wedding Photo Uploader ===
Contributors: joashrajin
Tags: wedding, photo, upload, gallery, video
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let wedding guests upload photos and videos, moderate them, and display approved media in a filterable, responsive gallery.

== Description ==

Wedding Photo Uploader lets your guests contribute their own photos and videos
from your special day. Uploads go into a moderation queue so you approve content
before it appears, then approved media is shown in a responsive gallery that can
be filtered and sorted.

Features:

* Photo **and** video uploads, with separate size limits per type
* HEIC/HEIF photos are accepted and converted to JPEG (needs WordPress 6.7+ and a server with HEIC support)
* Real-time upload progress tracking
* Admin moderation queue for photos and videos (approve / reject)
* Location and other camera data is removed from photos
* Optional event access code, and limits on the number of uploads
* Gallery with filtering (photos / videos / both) and sorting (date / name / filename)
* Lightbox display for photos
* Email notification to the site admin when new media is uploaded for review
* Mobile-responsive design

The plugin provides two blocks (no shortcodes are required):

* **Uploader** (`wedding-photo-uploader/photo-form`) — the guest-facing upload form
* **Gallery** (`wedding-photo-uploader/gallery`) — displays approved media with filtering and sorting

= Privacy =

Guests are asked for a name, which is stored with each upload and shown in the
gallery unless you turn off "Show Uploader Info". The original file name is stored
as the title of the item in your Media Library.

Location and other camera data is removed from photos when they are uploaded.
**Videos keep theirs**, which can include where they were filmed.

To limit abuse, uploads are counted per internet connection. The IP address is stored
only as a one-way hash, which is deleted within about two days. The plugin does not
contact any outside service. It suggests text for your privacy policy under **Settings → Privacy**.

= Source code =

The readable source of the blocks is included in `blocks/*/src`, and the full
project with its build tools is at https://github.com/joashrajin/wedding-photo-uploader

Bundled library: SimpleLightbox 2.14.3 by Andre Rinas (MIT licence),
https://github.com/andreknieriem/simplelightbox

== Installation ==

1. Upload the plugin zip via **Plugins → Add New → Upload Plugin**, or copy the
   `wedding-photo-uploader` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Add the **Uploader** block to a page where guests will upload.
4. Add the **Gallery** block to the page where approved media should appear.
5. Review and approve uploads under the plugin's admin moderation screen.

== Frequently Asked Questions ==

= What file types can guests upload? =

Photos (JPEG, PNG, GIF and WebP, plus HEIC/HEIF where your server can convert them) and videos
(MP4, MOV, AVI, MKV and WebM). MP4 is the safest choice for video: AVI and MKV files
are accepted, but most browsers cannot play them.

= Why can guests not upload large videos? =

You can set separate size limits for photos and videos in the plugin settings, but
your server has its own limit too, and the lower one applies. The settings screen
shows what your server accepts. Your host can raise it.

= Do uploads appear immediately? =

No. Uploads enter a moderation queue and only appear in the gallery after you
approve them. Until then the files are private, are stored under names that cannot be
guessed, and are not listed anywhere public or in your Media Library.

= My site runs on Nginx. Do I need to do anything? =

On Apache, the plugin also blocks direct web access to uploads that are not approved.
Nginx does not read those rules. The files still have names that cannot be guessed, but
you can block them completely by adding this to your server configuration:

`location ^~ /wp-content/uploads/wedding-photos/ { deny all; return 404; }`

Change the path if your site uses a custom uploads directory. On a multisite network, add
one rule for each site that uses the plugin, for example with
`/wp-content/uploads/sites/2/wedding-photos/`.

= How do I stop strangers from uploading? =

Turn on **Event Access Code** in the plugin settings and share the code with your guests,
for example on the invitation. The form then asks for it. You can also set a maximum
number of files for the whole site.

= Is location data removed from every file? =

It is removed from every new photo. It is not removed from videos, or from photos that were
approved before version 1.4.0.

= Guests see "This page has expired" =

The form contains a security token that lasts up to a day. If you use a page caching
plugin, exclude the page with the upload form from the cache.

= What happens to the photos if I delete the plugin? =

They are kept. Deleting the plugin removes its settings and its list of uploads, but
the photos and videos stay in your Media Library. Approve what you want to use first:
items that were never approved stay private and blocked from the web.

= Does it use shortcodes? =

No — it provides two editor blocks (Uploader and Gallery).

= Will I be notified when guests upload? =

Yes. The site admin (the *Notification Email* address in the plugin settings)
receives an email when new media is uploaded for review. Notifications are batched
so a guest uploading many files only triggers one email.

== Screenshots ==

1. The upload form guests see.
2. The gallery of approved photos and videos.
3. The moderation screen, where you approve or reject uploads.
4. The settings screen.

== Changelog ==

= 1.4.0 =
* Privacy fix: uploads waiting for review, or rejected, are now private and stored
  under random names in a protected directory. Before, their addresses were listed by
  the WordPress REST API. Existing uploads are moved when you update.
* HEIC photos that are still waiting from an earlier version can only be approved if your
  server can convert them.
* Privacy: location and other camera data is removed from photos, without losing quality.
* New: optional event access code, a limit on the total number of files, and limits per
  hour and day.
* New: GIF and WebP photos.
* New: choose which media the gallery shows, its order, and whether to show the
  filter buttons, in the block settings.
* Fixed: deleting an item now also deletes its file and thumbnails.
* Fixed: guests now see why a file could not be uploaded, and the size limits shown
  include the server's own limit.
* Fixed: the Clear Selection button, lightbox captions, and the custom button text
  after an upload.
* Fixed: the gallery's columns, colours, font size, corner and alignment settings now
  apply on the site, not only in the editor.
* Fixed: HEIC, AVI and MKV files that some browsers send without a recognised type.
* Fixed: both blocks now work in the editor on WordPress 5.8 to 6.5.
* Fixed: the plugin's styles and scripts no longer load on, or affect, other pages.
* Updated SimpleLightbox to 2.14.3.
* Developers: all filters now start with `wedding_photo_uploader_` instead of `wpu_`.
* There was no public version 1.3.0.

= 1.2.0 =
* New: email notification to the site admin when guests upload new media for
  review (uses the Notification Email setting), debounced to avoid inbox flooding,
  with filters to customize or disable it.
* Docs: corrected the email-notification description.

= 1.1.8 =
* Maintenance & housekeeping release.
* Removed dead/unused code (legacy upload form, stale admin script, unused helpers).
* Fixed block padding/border-radius rendering (a double CSS-unit bug).
* Dropped an unused database JOIN from the gallery and admin queries.
* Upload dates now respect the site's timezone and locale.
* Accessibility: upload status is announced to screen readers, gallery video
  controls/play cue behave correctly, attribution shows on touch devices, and a
  no-JavaScript notice was added to the upload form.

= 1.1.7 =
* Security & WordPress.org compliance release.
* Added per-IP rate limiting, a per-request file cap, and per-uploader quota
  enforcement on the anonymous upload endpoint to prevent resource-exhaustion abuse.
* Fixed the admin upload-limit settings, which previously had no effect; the
  Settings screen now controls the limits the uploader actually enforces.
* Fixed a DOM-based XSS in the uploader's client-side file list (filenames are
  now escaped).
* Bundled the SimpleLightbox library locally instead of loading it from a CDN.
* Removed runtime ini_set() overrides of server PHP limits.
* Hardened the upload directory (.htaccess now blocks script execution; added index.php).
* upload_mimes now merges with, rather than replaces, WordPress's allowed types.

= 1.1.6 =
* Previous production release. Matches the live, shipping build of the plugin.
* Note: the individual point releases between 1.0.8 and 1.1.6 (1.0.9–1.1.5) were
  not separately documented; see CHANGELOG.md for the full history and details.

= 1.0.8 =
* Terminology consistency ("photo" → "media") and admin moderation bug fixes
  (approve/reject redirects, individual action handling).

= 1.0.7 =
* Security hardening: path-traversal fix in file deletion, improved prepared
  statements, enhanced input sanitization and output escaping.

= 1.0.6 =
* Added video upload support (MP4, MOV, AVI, MKV, WebM), gallery filtering and
  sorting, video previews in admin, and a `file_type` database column.

= 1.0.0 – 1.0.5 =
* Initial release and incremental improvements: photo uploads, admin moderation,
  gallery display, email notifications, and upload progress tracking.

== Upgrade Notice ==

= 1.4.0 =
Important privacy fix: uploads awaiting review are no longer publicly listed, and photos lose their location data. If you use the plugin's wpu_ filters, rename them to wedding_photo_uploader_.

= 1.2.0 =
Adds email notifications to the site admin when new media is uploaded. Safe drop-in update.

= 1.1.8 =
Maintenance release: cleanup, a rendering fix, and accessibility improvements. Safe drop-in update.

= 1.1.7 =
Security and compliance update. Recommended for all users. After updating,
deactivate and reactivate the plugin once so the hardened upload-directory
protection is applied.

= 1.1.6 =
Previous stable release. See CHANGELOG.md for full details.

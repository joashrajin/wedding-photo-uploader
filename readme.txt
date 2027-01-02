=== Aisle Album – Wedding Guest Photo Uploads ===
Contributors: joashrajin
Tags: wedding, photo, upload, gallery, video
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let wedding guests upload photos and videos, moderate them, and display approved media in a filterable, responsive gallery.

== Description ==

Aisle Album lets your guests contribute their own photos and videos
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

* **Wedding Media Uploader** (`wedding-photo-uploader/photo-form`) — the guest-facing upload form
* **Wedding Media Gallery** (`wedding-photo-uploader/gallery`) — displays approved media with filtering and sorting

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
   `aisle-album` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Add the **Wedding Media Uploader** block to a page where guests will upload.
4. Add the **Wedding Media Gallery** block to the page where approved media should appear.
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
approve them. Until then they are not listed anywhere public or in your Media Library, and
their files have names that cannot be guessed. On Apache, the files are also blocked from
the web. On Nginx, that needs one extra step: see the question about Nginx below.

= What happens to uploads that I reject? =

They are kept privately, so that you can still approve them, and they count towards the upload
limits. To remove one for good, select it on the **Rejected** tab and choose **Delete**.

= Where are the files stored? =

In the plugin's own folder, `wp-content/uploads/aisle-album/`. Uploads that are not approved
are in its `private` folder, and approved ones are in its `approved` folder. Files that you
approved before version 1.5.0 stay where they were.

= I used Wedding Photo Uploader. How do I move to Aisle Album? =

Aisle Album is the new name of that plugin, and takes over its uploads and settings:

1. Make a backup of your site, because this cannot be undone.
2. If your site runs on Nginx, first add the rule from the next question, because uploads that
   are not approved move to a new folder.
3. Install and activate Aisle Album. It stays paused while the old plugin is active.
4. Deactivate Wedding Photo Uploader, but **do not delete it yet**.
5. Open **Wedding Media** in your dashboard and check that your uploads are there. After that,
   you can delete Wedding Photo Uploader.

On a multisite network, do this on every site that used the old plugin before you delete it:
open the site's dashboard, make sure that Aisle Album is active there and Wedding Photo Uploader
is not, and check that the uploads are listed. If Aisle Album is active for the whole network or
on its main site, the network's Plugins screen lists the sites that are still missing.

Your pages keep working, because the blocks are the same. If you used Aisle Album before and it
has its own settings already, it keeps those.

Before version 1.4.0, the old plugin left the files of deleted items online, and sometimes those
of uploads that ended with an error. If you used such a version, look in your Media Library for
guest photos that you deleted, and delete them there too.

= My site runs on Nginx. Do I need to do anything? =

Yes, one step is recommended. The plugin blocks direct web access to uploads that are not
approved with an `.htaccess` file, which works on Apache and LiteSpeed. Nginx does not read
that file, so there, somebody who has the exact address of an unapproved file can open it.
The addresses are random and are not shown to visitors, but logged-in users who can write posts
can find them. To block the files completely, add this to your server configuration, or ask
your host to:

`location ^~ /wp-content/uploads/aisle-album/private/ { deny all; return 404; }`

Change the path if your site uses a custom uploads directory. On a multisite network, add
one rule for each site that uses the plugin, for example with
`/wp-content/uploads/sites/2/aisle-album/private/`.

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
the photos and videos stay in your Media Library, so approve what you want to use first.

Items that were never approved become visible to administrators in the Media Library, as
private items. Their files stay in the `private` folder, under the same protection as
before: blocked from the web on Apache, but on Nginx only if you added the rule above. If you
do not want to keep them, delete them on the moderation screen before you delete the plugin.

= Does it use shortcodes? =

No — it provides two editor blocks (Wedding Media Uploader and Wedding Media Gallery).

= Will I be notified when guests upload? =

Yes. The site admin (the *Notification Email* address in the plugin settings)
receives an email when the first new file arrives, and then no more for 15 minutes, so
that a guest who uploads many files does not fill your inbox. Check the moderation screen for
files that came in after the email.

== Screenshots ==

1. The upload form guests see.
2. The gallery of approved photos and videos.
3. The moderation screen, where you approve or reject uploads.
4. The settings screen.

== Changelog ==

= 1.5.1 =
* Photos and videos that fail on a weak connection now stay selected, so guests can send just
  those again. Before, guests had to find out which ones were missing.
* Files can no longer be added while an upload runs. Before, they were left out without a message.
* Fixed: on dark themes, the title and labels of the upload form could not be read.
* The moderation screen now shows 50 items per page. Before, a bulk action on more than about
  1,000 items left out the rest without saying so.
* After you approve or reject one item, you stay on the same tab and page.
* Unapproved uploads no longer appear in the older media picker that some plugins open.
* A rejected photo that is also the featured image of a post is no longer shown there.
* If files of the old plugin could not be moved, the Plugins screen now says so as well.
* Fixed: on servers without an upload size limit, guests could not upload anything.
* Fixed: size limits such as 1.5 MB were shown rounded.
* Fixed: sorting by name now also works for accented and non-Latin letters.
* The gallery no longer starts to load all its videos at once, which saves guests' mobile data.
* The gallery shows its filter buttons only when there are both photos and videos.
* Accessibility: labels on the settings screen, visible keyboard focus on the upload form, and
  fewer interruptions for screen readers during an upload.

= 1.5.0 =
* New name: Aisle Album. The plugin was called Wedding Photo Uploader before. It takes over
  the uploads and settings of that plugin: see the FAQ before you delete the old one.
* All uploads are now stored in the plugin's own folder, `uploads/aisle-album/`. Unapproved
  files from earlier versions are moved there. Approved ones keep their address.
* On Nginx, the folder to block has changed. See the FAQ.
* Approving an item that is already approved no longer changes anything.
* Two moderators, or two clicks, can no longer change the same item at the same time.
* If an item cannot be deleted because its folder is not writable, the plugin now says so and
  keeps the item in the list.
* The rule that blocks the private folder on Apache is put back if it goes missing, for example
  when a site is moved without its hidden files.
* Developers: all filters now start with `aisle_album_` instead of `wedding_photo_uploader_`.
* The FAQ now says exactly when unapproved files are blocked from the web.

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
* Fixed: the plugin's scripts and the styles of its upload form no longer load on other pages.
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

= 1.5.1 =
Guests can send failed files again, and fixes for the moderation screen, size limits and sorting. Safe drop-in update.

= 1.5.0 =
Uploads are now stored in uploads/aisle-album/. On Nginx, update the rule that blocks unapproved files: see the FAQ.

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

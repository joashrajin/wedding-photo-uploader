# Aisle Album – Wedding Guest Photo Uploads

A WordPress plugin that lets wedding guests upload their own photos and videos,
which the host moderates before they appear in a filterable, responsive gallery.

- **Version:** 1.5.0
- **Requires WordPress:** 5.8 or higher
- **Requires PHP:** 7.4 or higher
- **License:** [GPL-2.0-or-later](LICENSE)
- **Author:** Joash Rajin

## Features

- Photo **and** video uploads (with separate size limits per type)
- HEIC/HEIF photos, converted to JPEG (WordPress 6.7+ on a server with HEIC support)
- Real-time upload progress tracking
- Admin moderation queue for both photos and videos (approve / reject)
- Location and other camera data removed from photos (not from videos)
- Optional event access code, and limits on the number of uploads
- Gallery display with filtering (photos / videos / both) and sorting (date / name / filename)
- Lightbox display for photos
- Email notification to the site admin when new media is uploaded for review
- Mobile-responsive design

## Blocks

The plugin registers two Gutenberg blocks (no shortcodes):

| Block | Name | Purpose |
|-------|------|---------|
| Wedding Media Uploader | `wedding-photo-uploader/photo-form` | The guest-facing upload form |
| Wedding Media Gallery | `wedding-photo-uploader/gallery` | Displays approved photos/videos with filtering & sorting |

## Server configuration

Uploads that are not approved are stored in `wp-content/uploads/aisle-album/private/` under
random names, and are moved to `wp-content/uploads/aisle-album/approved/` when approved. On
Apache the plugin blocks web access to the private folder with a `.htaccess` file. **Nginx**
does not read those, so add this. Adjust the path if your site uses a custom uploads directory. On a
multisite network, add one rule per site, such as `/wp-content/uploads/sites/2/aisle-album/private/`:

```nginx
location ^~ /wp-content/uploads/aisle-album/private/ {
    deny all;
    return 404;
}
```

## Installation

### From a release zip

1. Build or download `aisle-album-<version>.zip`.
2. In WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, and **Activate**.
3. Add the **Wedding Media Uploader** block to a page for guests, and the **Wedding Media Gallery** block where approved media should appear.

### Moving from Wedding Photo Uploader

This plugin was called Wedding Photo Uploader before version 1.5.0. WordPress sees Aisle Album
as a different plugin, so it does not update the old one. Instead, it takes over its data:

1. Make a backup. The move cannot be undone.
2. On Nginx, first add the rule above, because unapproved uploads move to a new folder.
3. Install and activate Aisle Album. It stays paused while the old plugin is active.
4. **Deactivate** Wedding Photo Uploader, but **do not delete it yet**.
5. Check that your uploads are listed under **Wedding Media**. After that, you can delete the
   old plugin. On a multisite network, first do this on every site that used it: open its
   dashboard, make sure that Aisle Album is active there and Wedding Photo Uploader is not, and
   check the uploads. If Aisle Album is active for the whole network or on its main site, the
   network's Plugins screen lists the sites that are still missing.

The list of uploads and the settings get new names (`{prefix}aisle_album_uploads`,
`aisle_album_settings`), so deleting the old plugin does not touch them. The blocks and CSS
classes keep their names, so existing pages and styles keep working. If your own code uses the
`wedding_photo_uploader_*` filters, rename them to `aisle_album_*`.

### From source

```bash
npm install              # install Node dependencies and Git pre-commit hooks
composer install         # install PHPCS and WordPress Coding Standards
npm run build            # build the block bundles into blocks/*/build
./create-zip.sh          # produce aisle-album-<version>.zip
```

Run local code quality checks before committing:

```bash
composer run lint:php    # check PHP files against WordPress-Extra
composer run format:php  # auto-fix PHPCS formatting issues
npm run lint:css         # lint CSS and SCSS files
npm run lint:md:docs     # lint Markdown documentation
npm run lint:pkg-json    # lint package.json metadata
npm run format:check     # verify JS/JSON formatting with WordPress Prettier
npm run format           # format JS/JSON files with WordPress Prettier
```

`create-zip.sh` reads the version straight from the plugin header, so it always
matches `aisle-album.php`.

## Project layout

```text
aisle-album.php              Plugin bootstrap (header, constants, hooks)
uninstall.php                Cleanup on uninstall
includes/                    PHP classes (upload form, gallery, admin, activator)
assets/                      Front-end & admin CSS/JS
blocks/                      Gutenberg blocks (uploader + gallery): src/ and built build/
create-zip.sh                Builds the distributable plugin zip
CHANGELOG.md                 Release history
```

## License

This plugin is free software, released under the **GNU General Public License
v2.0 or later**. See the [LICENSE](LICENSE) file for the full text.

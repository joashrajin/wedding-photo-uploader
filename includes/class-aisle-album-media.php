<?php
/**
 * Keeps the files of guest uploads in step with their moderation status.
 *
 * All files are kept in the plugin's own folder, uploads/aisle-album/. Unapproved
 * media is a private attachment under a random name in its "private" folder, which
 * Apache is told not to serve. Approving moves it to the "approved" folder next to
 * it; rejecting moves it back under a new name.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Media {
    /**
     * The plugin's folder in the uploads directory.
     */
    const FOLDER = 'aisle-album';

    /**
     * Marks unapproved attachments, so the Media Library can leave them out.
     */
    const UNAPPROVED = '_aisle_album_unapproved';

    /**
     * Marks photos whose camera data has been removed.
     */
    const CLEANED = '_aisle_album_cleaned';

    /**
     * Holds the plan for moving an attachment's files until the last one has moved, so
     * that a move that was cut short can be finished later.
     */
    const MOVE = '_aisle_album_move';

    /**
     * Parts of an attachment's metadata that list its other sizes. Plugins that save
     * extra formats list them under 'sources', here and for each size.
     */
    const SIZE_LISTS = array('sizes', 'sources');

    /**
     * Post meta that lists the files from before a picture was edited.
     */
    const BACKUPS = array('_wp_attachment_backup_sizes', '_wp_attachment_backup_sources');

    /**
     * Nesting depth of active bulk moderation batches.
     *
     * @var int
     */
    private static $batch_depth = 0;

    /**
     * Cached wp_upload_dir() results keyed by blog ID for the active batch.
     *
     * @var array<int, array>
     */
    private static $batch_upload_dirs = array();

    /**
     * Directories already verified/created during the active batch.
     *
     * @var array<string, bool>
     */
    private static $batch_verified_dirs = array();

    /**
     * Begin a bulk moderation batch to reuse wp_upload_dir() and directory checks.
     */
    public static function begin_batch() {
        self::$batch_depth++;
    }

    /**
     * End a bulk moderation batch and clear per-batch caches when the outermost batch finishes.
     */
    public static function end_batch() {
        if (self::$batch_depth > 0) {
            self::$batch_depth--;
        }
        if (self::$batch_depth === 0) {
            self::$batch_upload_dirs   = array();
            self::$batch_verified_dirs = array();
        }
    }

    /**
     * Return wp_upload_dir(null, false), reused across items while inside a batch.
     */
    private static function get_upload_dir() {
        if (self::$batch_depth > 0) {
            $blog_id = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
            if (!isset(self::$batch_upload_dirs[$blog_id])) {
                self::$batch_upload_dirs[$blog_id] = wp_upload_dir(null, false);
            }
            return self::$batch_upload_dirs[$blog_id];
        }
        return wp_upload_dir(null, false);
    }

    /**
     * Absolute path of the plugin's folder in the uploads directory.
     */
    private static function get_dir() {
        $uploads = self::get_upload_dir();
        return $uploads['basedir'] . '/' . self::FOLDER;
    }

    /**
     * Absolute path of the directory for unapproved uploads.
     */
    public static function get_private_dir() {
        return self::get_dir() . '/private';
    }

    /**
     * The rule that makes Nginx refuse web access to the directory for unapproved uploads.
     */
    public static function get_nginx_rule() {
        $uploads = self::get_upload_dir();
        $path    = (string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH);
        // In a network with subdirectories, Nginx drops the site's own part of the address.
        if (is_multisite() && !is_subdomain_install() && strpos($path, get_site()->path) === 0) {
            $path = get_network()->path . substr($path, strlen(get_site()->path));
        }
        return 'location ^~ ' . $path . '/' . self::FOLDER . '/private/ { deny all; return 404; }';
    }

    /**
     * Create the directory for unapproved uploads and refuse web access to it.
     *
     * Nginx ignores .htaccess files. There, the random file names and private
     * attachments protect the uploads; the readme has a rule to add.
     */
    public static function protect_private_dir() {
        $dir = self::get_private_dir();
        if (!wp_mkdir_p($dir) || !wp_is_writable($dir)) {
            return;
        }

        $htaccess = "# Media awaiting approval. Added by Aisle Album.\n"
            . "Options -Indexes\n"
            . "<IfModule mod_authz_core.c>\n"
            . "    Require all denied\n"
            . "</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n"
            . "    Order deny,allow\n"
            . "    Deny from all\n"
            . "</IfModule>\n";
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static files in the uploads directory.
        file_put_contents($dir . '/.htaccess', $htaccess);
        file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        // phpcs:enable
    }

    /**
     * Refuse web access again if the rule is gone, for example because the site was moved
     * to another server without its hidden files.
     */
    public static function check_private_dir() {
        $dir = self::get_private_dir();
        if (self::$batch_depth > 0 && !empty(self::$batch_verified_dirs['private:' . $dir])) {
            return;
        }
        if (!file_exists($dir . '/.htaccess')) {
            self::protect_private_dir();
        }
        if (self::$batch_depth > 0 && file_exists($dir . '/.htaccess')) {
            self::$batch_verified_dirs['private:' . $dir] = true;
        }
    }

    private static function ensure_dir($dir) {
        if (self::$batch_depth > 0 && !empty(self::$batch_verified_dirs['dir:' . $dir])) {
            return true;
        }
        $ok = wp_mkdir_p($dir);
        if ($ok && self::$batch_depth > 0) {
            self::$batch_verified_dirs['dir:' . $dir] = true;
        }
        return $ok;
    }

    /**
     * Filter for 'upload_dir' while a guest upload is stored.
     */
    public static function filter_upload_dir($uploads) {
        $uploads['subdir'] = '/' . self::FOLDER . '/private';
        $uploads['path']   = $uploads['basedir'] . $uploads['subdir'];
        $uploads['url']    = $uploads['baseurl'] . $uploads['subdir'];
        return $uploads;
    }

    /**
     * A file name that cannot be guessed.
     */
    public static function get_random_name() {
        return strtolower(wp_generate_password(24, false));
    }

    /**
     * Keep other requests from changing an upload, for example when a moderator clicks
     * twice. The database lifts this by itself if the request is cut short.
     *
     * @param int $item The upload's ID in the plugin's table.
     * @return bool False if another request is still working on it after ten seconds.
     */
    public static function lock($item) {
        // Some databases do not support this and return NULL. Carry on without it there.
        return self::query_lock('SELECT GET_LOCK(%s, 10)', $item) !== '0';
    }

    public static function unlock($item) {
        self::query_lock('SELECT RELEASE_LOCK(%s)', $item);
    }

    private static function query_lock($query, $item) {
        global $wpdb;

        $show = $wpdb->suppress_errors(true);
        // The name must be unique on the whole database server.
        // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Not a query for data. Both callers pass a fixed string.
        $result = $wpdb->get_var($wpdb->prepare($query, 'aisle_album_' . md5(DB_NAME . '|' . $wpdb->prefix . '|' . $item)));
        $wpdb->suppress_errors($show);
        return $result;
    }

    /**
     * Whether WordPress can convert HEIC photos, which most browsers cannot show, to JPEG.
     */
    public static function can_convert_heic() {
        return version_compare(get_bloginfo('version'), '6.7', '>=')
            && wp_image_editor_supports(array('mime_type' => 'image/heic'));
    }

    public static function is_heic($path) {
        return (bool) preg_match('/\.hei[cf]$/i', $path);
    }

    /**
     * Remove camera data from a photo in the private directory. The new version is
     * written next to it, so it is never in a public place before approval.
     *
     * @return bool Whether the file is now free of it. If not, it is left as it was.
     */
    public static function clean_photo($path) {
        if (!self::is_inside($path, self::get_private_dir())) {
            return false;
        }
        $removed = Aisle_Album_Metadata::remove($path);
        if ($removed !== null) {
            return $removed;
        }

        // Slightly damaged files can often be repaired by saving them again.
        $editor = wp_get_image_editor($path);
        if (is_wp_error($editor)) {
            return false;
        }
        $editor->maybe_exif_rotate();
        $type  = wp_check_filetype(wp_basename($path));
        $saved = $editor->save(dirname($path) . '/' . pathinfo($path, PATHINFO_FILENAME) . '-' . self::get_random_name() . '.' . $type['ext'], $type['type']);
        if (is_wp_error($saved)) {
            return false;
        }
        // Some sites save pictures in another format, which cannot take this file's place.
        if (pathinfo($saved['path'], PATHINFO_EXTENSION) === $type['ext']
            && Aisle_Album_Metadata::remove($saved['path'])
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replaces a file in the same directory.
            && rename($saved['path'], $path)) {
            return true;
        }
        wp_delete_file($saved['path']);
        return false;
    }

    /**
     * Remove camera data from a photo and every other size of it.
     *
     * @return bool Whether all files are now free of it.
     */
    public static function clean_attachment($id) {
        $file = get_attached_file($id, true);
        if (get_post_meta($id, self::CLEANED, true) || !$file || !self::has_files($id, $file)) {
            return true;
        }

        if (self::is_heic($file)) {
            if (!self::can_convert_heic() || !file_exists($file)) {
                return false;
            }
            self::create_sizes($id, $file);
            $file = get_attached_file($id, true);
            if (self::is_heic($file)) {
                return false;
            }
        }

        $unknown = array();
        foreach (self::get_file_names($id, $file) as $name) {
            $path = dirname($file) . '/' . $name;
            if (!file_exists($path)) {
                continue;
            }
            if (self::is_heic($name)) {
                // WordPress keeps the original of a converted photo, camera data included.
                wp_delete_file($path);
                $metadata = wp_get_attachment_metadata($id, true);
                unset($metadata['original_image']);
                wp_update_attachment_metadata($id, $metadata);
            } elseif (!self::clean_photo($path)) {
                $unknown[] = $name;
            }
        }
        if ($unknown && !self::replace_sizes($id, $file, $unknown)) {
            return false;
        }

        // WordPress leaves the original type on a converted photo.
        $type = wp_check_filetype(wp_basename(get_attached_file($id, true)));
        if ($type['type'] && $type['type'] !== get_post_mime_type($id)) {
            wp_update_post(array('ID' => $id, 'post_mime_type' => $type['type']));
        }

        // WordPress also copied some camera data to the database, and the REST API shows it.
        $metadata = wp_get_attachment_metadata($id, true);
        if (!empty($metadata['image_meta'])) {
            foreach ($metadata['image_meta'] as $key => $value) {
                if ($key !== 'orientation') {
                    $metadata['image_meta'][$key] = is_array($value) ? array() : (is_numeric($value) ? 0 : '');
                }
            }
            wp_update_attachment_metadata($id, $metadata);
        }
        update_post_meta($id, self::CLEANED, 1);
        return true;
    }

    /**
     * Some sites save thumbnails in a format this plugin cannot clean, such as AVIF.
     * Create them again from the photo, which is clean by now.
     *
     * @param string[] $unknown Names of the files that could not be cleaned.
     * @return bool
     */
    private static function replace_sizes($id, $file, $unknown) {
        $metadata = wp_get_attachment_metadata($id, true);
        $edited   = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        $source   = wp_basename($file);
        if (!$edited && !empty($metadata['original_image']) && file_exists(dirname($file) . '/' . $metadata['original_image'])) {
            $source = $metadata['original_image'];
        }
        if (in_array($source, $unknown, true) || !file_exists(dirname($file) . '/' . $source)) {
            return false;
        }

        foreach (self::get_file_names($id, $file) as $name) {
            if ($name !== $source) {
                wp_delete_file(dirname($file) . '/' . $name);
            }
        }
        foreach (self::BACKUPS as $key) {
            delete_post_meta($id, $key);
        }
        self::create_sizes($id, dirname($file) . '/' . $source);
        return true;
    }

    private static function create_sizes($id, $source) {
        update_attached_file($id, $source);
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $source));
    }

    /**
     * Make an approved upload public.
     *
     * @return bool
     */
    public static function publish($id) {
        if (self::is_public($id)) {
            return true; // Approved before. Moving it again would break its address.
        }
        // Cleaning writes new files, so it is only done in the plugin's own folder.
        if (wp_attachment_is_image($id) && !get_post_meta($id, self::CLEANED, true)
            && !(self::move($id, true) && self::clean_attachment($id))) {
            return false;
        }
        return self::make_public($id);
    }

    private static function is_public($id) {
        return get_post_field('post_status', $id) === 'inherit'
            && !get_post_meta($id, self::UNAPPROVED, true)
            && !get_post_meta($id, self::MOVE, true)
            && !self::is_private_path((string) get_attached_file($id, true));
    }

    /**
     * Move an upload out of the private directory and make its attachment public.
     *
     * @return bool
     */
    public static function make_public($id) {
        if (!self::move($id, false)) {
            return false;
        }
        self::set_status($id, 'inherit');
        delete_post_meta($id, self::UNAPPROVED);
        return true;
    }

    /**
     * Make an upload private.
     *
     * @return bool False if its files could not be moved, so that they can still be
     *              opened at their old address.
     */
    public static function hide($id) {
        $cover   = self::get_cover($id);
        $context = self::read_move_context($id);

        update_post_meta($id, self::UNAPPROVED, 1);
        self::set_status($id, 'private');

        // Before 1.4.0, WordPress saved a video's cover picture as a public attachment.
        if ($cover) {
            self::hide($cover);
        }
        $moved = self::move($id, true, $context);
        if ($moved && !$cover) {
            return true;
        }
        return !self::is_exposed($id);
    }

    /**
     * Whether the web server hands out any of an upload's files to anyone with its address.
     */
    public static function is_exposed($id) {
        $plan = get_post_meta($id, self::MOVE, true);
        if (is_array($plan) && !(self::is_private_path($plan['from'] . '/') && self::is_private_path($plan['to'] . '/'))) {
            return true; // Some may be in either place.
        }
        $file = get_attached_file($id, true);
        if ($file && !self::is_private_path($file) && self::has_files($id, $file)) {
            return true;
        }
        $cover = self::get_cover($id);
        return $cover && self::is_exposed($cover);
    }

    /**
     * Delete an upload with all its files.
     *
     * @return bool False if a folder is not writable, so that a file would stay online. The
     *              upload is then kept, because nothing else would remember the file.
     */
    public static function delete($id) {
        $cover = self::get_cover($id);
        self::finish_move($id);
        $paths = self::get_paths($id);
        if (!self::can_delete($paths) || ($cover && !self::can_delete(self::get_paths($cover)))) {
            return false;
        }

        // WordPress goes first: other plugins may refuse this, and those for translations
        // keep a file for as long as the database lists it.
        if (!wp_delete_attachment($id, true) && get_post($id)) {
            return false;
        }
        // It leaves extra formats to the plugin that made them, which may be gone.
        foreach ($paths as $path) {
            if (file_exists($path)) {
                wp_delete_file($path);
            }
        }
        if ($cover) {
            self::delete($cover);
        }
        return true;
    }

    /**
     * Paths where an attachment's files may be, also while a move is unfinished.
     *
     * @return string[]
     */
    private static function get_paths($id) {
        $file  = get_attached_file($id, true);
        $paths = array();
        foreach ($file ? self::get_file_names($id, $file) : array() as $name) {
            $paths[] = dirname($file) . '/' . $name;
        }
        $plan = get_post_meta($id, self::MOVE, true);
        foreach (is_array($plan) ? $plan['names'] : array() as $old => $new) {
            $paths[] = $plan['from'] . '/' . $old;
            $paths[] = $plan['to'] . '/' . $new;
        }
        return $paths;
    }

    private static function can_delete($paths) {
        clearstatcache();
        foreach ($paths as $path) {
            if (file_exists($path) && !wp_is_writable(dirname($path))) {
                return false;
            }
        }
        return true;
    }

    private static function set_status($id, $status) {
        if (get_post_field('post_status', $id) !== $status) {
            wp_update_post(array('ID' => $id, 'post_status' => $status));
        }
    }

    /**
     * Find the picture WordPress extracted from a video.
     *
     * @return int 0 if there is none, or if other public media uses it too.
     */
    private static function get_cover($id) {
        global $wpdb;

        $cover = (int) get_post_meta($id, '_thumbnail_id', true);
        if (!$cover || !get_post_meta($cover, '_cover_hash', true)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count that WP_Query cannot do.
        $others = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} cover
            LEFT JOIN {$wpdb->postmeta} hidden ON hidden.post_id = cover.post_id AND hidden.meta_key = %s
            WHERE cover.meta_key = '_thumbnail_id' AND cover.meta_value = %s AND cover.post_id <> %d AND hidden.meta_id IS NULL",
            self::UNAPPROVED,
            (string) $cover,
            $id
        ));
        return $others ? 0 : $cover;
    }

    /**
     * Whether a file is in a directory that the web server is told not to serve.
     */
    public static function is_private_path($path) {
        if (self::is_inside($path, self::get_private_dir())) {
            return true;
        }

        // Wedding Photo Uploader 1.4.0 used this one. Before, only scripts were blocked there.
        $uploads = self::get_upload_dir();
        $old_dir = $uploads['basedir'] . '/wedding-photos';
        if (!self::is_inside($path, $old_dir) || !is_readable($old_dir . '/.htaccess')) {
            return false;
        }
        $rules = file_get_contents($old_dir . '/.htaccess'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A small local file.
        return strpos($rules, 'Require all denied') !== false && strpos($rules, '<FilesMatch') === false;
    }

    private static function is_inside($path, $dir) {
        return strpos(wp_normalize_path($path), wp_normalize_path($dir) . '/') === 0;
    }

    /**
     * Read attachment file path, metadata, backup keys and pending move state while
     * the post_meta cache is still warm.
     */
    private static function read_move_context($id) {
        $backups = array();
        foreach (self::BACKUPS as $key) {
            $backups[$key] = get_post_meta($id, $key, true);
        }
        return array(
            'file'     => get_attached_file($id, true),
            'metadata' => wp_get_attachment_metadata($id, true),
            'backups'  => $backups,
            'has_plan' => is_array(get_post_meta($id, self::MOVE, true)),
        );
    }

    /**
     * Names of all files belonging to an attachment, the main one first.
     *
     * @return string[]
     */
    private static function get_file_names($id, $file) {
        $backups = array();
        foreach (self::BACKUPS as $key) {
            $backups[$key] = get_post_meta($id, $key, true);
        }
        return self::extract_file_names($file, wp_get_attachment_metadata($id, true), $backups);
    }

    /**
     * Extract unique basenames from already-loaded attachment metadata and backups.
     *
     * @return string[]
     */
    private static function extract_file_names($file, $metadata, $backups) {
        $names = array($file);
        $lists = array();
        if (is_array($metadata)) {
            $names[] = $metadata['original_image'] ?? '';
            foreach (self::SIZE_LISTS as $key) {
                $lists[] = $metadata[$key] ?? array();
            }
        }
        foreach (self::BACKUPS as $key) {
            $lists[] = (array) ($backups[$key] ?? array());
        }
        array_walk_recursive($lists, function ($value, $key) use (&$names) {
            if ($key === 'file') {
                $names[] = $value;
            }
        });
        return array_values(array_unique(array_map('wp_basename', array_filter($names))));
    }

    /**
     * Whether any of the given file names exists in $dir.
     */
    private static function any_file_exists($dir, $names) {
        clearstatcache();
        foreach ($names as $name) {
            if (file_exists($dir . '/' . $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether any of an attachment's files is where the database says. The main one may be
     * gone while others are left.
     */
    private static function has_files($id, $file) {
        return self::any_file_exists(dirname($file), self::get_file_names($id, $file));
    }

    /**
     * Move an attachment's files into the private directory, or out of it.
     *
     * @param int        $id         Attachment ID.
     * @param bool       $to_private True to move into the private directory, false to move out.
     * @param array|null $context    Optional pre-read move context from read_move_context().
     * @return bool False if they could not all be moved.
     */
    private static function move($id, $to_private, $context = null) {
        $has_plan = $context !== null ? !empty($context['has_plan']) : is_array(get_post_meta($id, self::MOVE, true));
        if ($has_plan) {
            if (!self::finish_move($id)) {
                return false;
            }
            $context = null;
        }

        if ($context === null) {
            $context = self::read_move_context($id);
        }

        $file = $context['file'];
        if (!$file) {
            return true; // Some sites keep media on another server.
        }
        $names = self::extract_file_names($file, $context['metadata'], $context['backups']);
        if (!self::any_file_exists(dirname($file), $names)) {
            return true; // Some sites keep media on another server.
        }

        if ($to_private) {
            $target = self::get_private_dir();
            if (self::is_inside($file, $target)) {
                return true;
            }
            self::check_private_dir();
        } else {
            if (!self::is_private_path($file)) {
                return true;
            }
            $target = self::get_dir() . '/approved';
            if (!self::ensure_dir($target)) {
                return false;
            }
        }

        $taken = array_filter($names, function ($name) use ($target) {
            return file_exists($target . '/' . $name);
        });
        // A new name on the way in means a saved address stops working.
        $renamed = $to_private || $taken
            ? self::rename_all($names, self::get_random_name())
            : array_combine($names, $names);

        $plan = array(
            'from'  => dirname($file),
            'to'    => $target,
            'file'  => wp_basename($file),
            'names' => $renamed,
        );
        // $has_plan was already cleared above, so self::MOVE does not exist yet;
        // add_post_meta() with $unique = false avoids a post_meta cache-miss reload.
        add_post_meta($id, self::MOVE, wp_slash($plan), false);
        return self::finish_move($id, $plan, $context);
    }

    /**
     * Carry out the planned move of an attachment's files, from wherever it stopped.
     *
     * This only ever goes forward: the main file, then the database, then the other
     * sizes. So the database always points at the file, and nothing is copied, put back
     * or deleted.
     *
     * @param int        $id      Attachment ID.
     * @param array|null $plan    Optional in-memory move plan just written to self::MOVE.
     * @param array|null $context Optional pre-read move context from read_move_context().
     * @return bool False if a file could not be moved. The plan is then kept to try again,
     *              unless nothing has moved yet or none of the files can be found.
     */
    private static function finish_move($id, $plan = null, $context = null) {
        if ($plan === null) {
            $plan = get_post_meta($id, self::MOVE, true);
            if (!is_array($plan)) {
                return true;
            }
        }

        clearstatcache();
        $old = 0;
        $new = 0;
        foreach ($plan['names'] as $old_name => $new_name) {
            $old += (int) file_exists($plan['from'] . '/' . $old_name);
            $new += (int) file_exists($plan['to'] . '/' . $new_name);
        }
        if ((!$old && !$new) || !self::move_file($plan, $plan['file'])) {
            if (!$new) {
                delete_post_meta($id, self::MOVE);
            }
            return false;
        }

        // Repeat this even if the main file is up to date: it may have stopped halfway. If
        // the picture was edited since, it has another name, and the database is right.
        $new_file     = $plan['to'] . '/' . $plan['names'][$plan['file']];
        $current_file = ($context !== null && isset($context['file'])) ? $context['file'] : get_attached_file($id, true);
        if (in_array(wp_basename($current_file), array($plan['file'], wp_basename($new_file)), true)) {
            self::update_file_names($id, $new_file, $plan['names'], $context);
        }

        $complete = true;
        foreach (array_keys($plan['names']) as $name) {
            if ($name === $plan['file']) {
                continue;
            }
            $complete = self::move_file($plan, $name) && $complete;
        }
        if ($complete) {
            delete_post_meta($id, self::MOVE);
        }
        return $complete;
    }

    /**
     * @return bool Whether the file is no longer at its old place.
     */
    private static function move_file($plan, $name) {
        $source = $plan['from'] . '/' . $name;
        clearstatcache();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Within the uploads directory, into the plugin's folder; failure is handled.
        return !file_exists($source) || @rename($source, $plan['to'] . '/' . $plan['names'][$name]);
    }

    /**
     * Point an attachment at its moved files. Safe to repeat: names that were replaced
     * already are not among the old ones.
     */
    private static function update_file_names($id, $new_file, $renamed, $context = null) {
        foreach (self::BACKUPS as $key) {
            $backups = ($context !== null && isset($context['backups']) && array_key_exists($key, $context['backups']))
                ? $context['backups'][$key]
                : get_post_meta($id, $key, true);
            if (is_array($backups)) {
                update_post_meta($id, $key, wp_slash(self::rename_sizes($backups, $renamed)));
            }
        }

        $has_old_meta = $context !== null && array_key_exists('metadata', $context);
        $old_metadata = $has_old_meta ? $context['metadata'] : wp_get_attachment_metadata($id, true);
        $metadata     = $old_metadata;
        if (is_array($metadata)) {
            if (isset($metadata['file'])) {
                $metadata['file'] = _wp_relative_upload_path($new_file);
            }
            if (!empty($metadata['original_image'])) {
                $metadata['original_image'] = self::get_new_name($metadata['original_image'], $renamed);
            }
            foreach (self::SIZE_LISTS as $key) {
                if (!empty($metadata[$key])) {
                    $metadata[$key] = self::rename_sizes($metadata[$key], $renamed);
                }
            }
            if ($has_old_meta && !empty($old_metadata)) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook mirrored from wp_update_attachment_metadata().
                $filtered = apply_filters('wp_update_attachment_metadata', $metadata, $id);
                if ($filtered) {
                    if ($filtered !== $old_metadata && !update_post_meta($id, '_wp_attachment_metadata', wp_slash($filtered), wp_slash($old_metadata))) {
                        wp_update_attachment_metadata($id, $metadata);
                    }
                } else {
                    delete_post_meta($id, '_wp_attachment_metadata');
                }
            } else {
                wp_update_attachment_metadata($id, $metadata);
            }
        }

        if ($context !== null && !empty($context['file'])) {
            $old_rel = _wp_relative_upload_path($context['file']);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook mirrored from update_attached_file().
            $filtered_file = apply_filters('update_attached_file', $new_file, $id);
            if ($filtered_file) {
                $new_rel = _wp_relative_upload_path($filtered_file);
                if ($new_rel !== $old_rel && !update_post_meta($id, '_wp_attached_file', wp_slash($new_rel), wp_slash($old_rel))) {
                    update_attached_file($id, $new_file);
                }
            } else {
                delete_post_meta($id, '_wp_attached_file');
            }
        } else {
            update_attached_file($id, $new_file);
        }
    }

    private static function get_new_name($name, $renamed) {
        return $renamed[wp_basename($name)] ?? $name;
    }

    /**
     * Swap the part all names share for a new one: photo-150x150.jpg to abc-150x150.jpg.
     *
     * @return string[] New names, keyed by the old ones.
     */
    private static function rename_all($names, $new_stem) {
        $stem = pathinfo($names[0], PATHINFO_FILENAME);
        foreach ($names as $name) {
            $other = pathinfo($name, PATHINFO_FILENAME);
            if ($other !== '' && strpos($stem, $other) === 0) {
                $stem = $other;
            }
        }

        $renamed = array();
        foreach ($names as $i => $name) {
            $renamed[$name] = strpos($name, $stem) === 0
                ? $new_stem . substr($name, strlen($stem))
                : $new_stem . '-' . $i . '.' . pathinfo($name, PATHINFO_EXTENSION);
        }
        return $renamed;
    }

    private static function rename_sizes($sizes, $renamed) {
        array_walk_recursive($sizes, function (&$value, $key) use ($renamed) {
            if ($key === 'file') {
                $value = self::get_new_name($value, $renamed);
            }
        });
        return $sizes;
    }

    /**
     * Send an upload to the browser. Used for media the web server will not serve.
     * The caller must check permissions.
     */
    public static function send($id, $thumbnail) {
        $path = get_attached_file($id, true);
        if ($path && $thumbnail) {
            $metadata = wp_get_attachment_metadata($id, true);
            $small    = dirname($path) . '/' . wp_basename($metadata['sizes']['thumbnail']['file'] ?? '');
            $path     = is_file($small) ? $small : $path;
        }

        $type = $path ? wp_check_filetype(wp_basename($path), Aisle_Album_Form::MIME_TYPES) : array('type' => false);
        // phpcs:disable WordPress.WP.AlternativeFunctions -- Sends part of a local file, which WP_Filesystem cannot do.
        $handle = $type['type'] && is_file($path) ? fopen($path, 'rb') : false;
        if (!$handle) {
            wp_die(esc_html__('File missing', 'aisle-album'), '', array('response' => 404));
        }

        $size  = filesize($path);
        $start = 0;
        $end   = $size - 1;

        // Safari only plays videos from servers that can send part of a file.
        $range = isset($_SERVER['HTTP_RANGE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_RANGE'])) : '';
        if (preg_match('/^bytes=(\d*)-(\d*)$/', $range, $match) && ($match[1] !== '' || $match[2] !== '')) {
            if ($match[1] === '') {
                $start = max(0, $size - (int) $match[2]);
            } else {
                $start = (int) $match[1];
                $end   = $match[2] === '' ? $end : min($end, (int) $match[2]);
            }
            if ($start > $end) {
                status_header(416);
                header('Content-Range: bytes */' . $size);
                exit;
            }
            status_header(206);
            header("Content-Range: bytes $start-$end/$size");
        }

        while (ob_get_level()) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: ' . $type['type']);
        header('Content-Length: ' . ($end - $start + 1));
        header('Accept-Ranges: bytes');
        header('X-Content-Type-Options: nosniff');

        fseek($handle, $start);
        for ($left = $end - $start + 1; $left > 0 && !feof($handle) && !connection_aborted(); $left -= MB_IN_BYTES) {
            echo fread($handle, min(MB_IN_BYTES, $left)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Photo or video data, sent as such.
            flush();
        }
        fclose($handle);
        // phpcs:enable
        exit;
    }
}

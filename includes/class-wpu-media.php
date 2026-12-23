<?php
/**
 * Keeps the files of guest uploads in step with their moderation status.
 *
 * Unapproved media is a private attachment under a random name in
 * uploads/wedding-photos/, which Apache is told not to serve. Approving moves it
 * to the normal uploads directory; rejecting moves it back under a new name.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

class Wedding_Photo_Uploader_Media {
    const FOLDER = 'wedding-photos';

    /**
     * Marks unapproved attachments, so the Media Library can leave them out.
     */
    const UNAPPROVED = '_wedding_photo_uploader_unapproved';

    /**
     * Marks photos whose camera data has been removed.
     */
    const CLEANED = '_wedding_photo_uploader_cleaned';

    /**
     * Holds the plan for moving an attachment's files until the move is complete, so
     * that one that was cut short can be finished later.
     */
    const MOVE = '_wedding_photo_uploader_move';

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
     * Absolute path of the directory for unapproved uploads.
     */
    public static function get_private_dir() {
        $uploads = wp_upload_dir(null, false);
        return $uploads['basedir'] . '/' . self::FOLDER;
    }

    /**
     * Create the directory for unapproved uploads and refuse web access to it.
     *
     * Nginx ignores .htaccess files. There, the random file names and private
     * attachments protect the uploads; the readme has a rule to add.
     */
    public static function protect_private_dir() {
        $dir = self::get_private_dir();
        if (!wp_mkdir_p($dir)) {
            return;
        }

        $htaccess = "# Media awaiting approval. Added by Wedding Photo Uploader.\n"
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
     * Filter for 'upload_dir' while a guest upload is stored.
     */
    public static function filter_upload_dir($uploads) {
        $uploads['subdir'] = '/' . self::FOLDER;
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
     * Remove camera data from a photo.
     *
     * @return bool Whether the file is now free of it. If not, it is left as it was.
     */
    public static function clean_photo($path) {
        $removed = Wedding_Photo_Uploader_Metadata::remove($path);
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
            && Wedding_Photo_Uploader_Metadata::remove($saved['path'])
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
        if (get_post_meta($id, self::CLEANED, true) || !$file || !file_exists($file)) {
            return true;
        }

        if (self::is_heic($file)) {
            if (!self::can_convert_heic()) {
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
        if (in_array($source, $unknown, true)) {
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
        require_once ABSPATH . 'wp-admin/includes/image.php';
        update_attached_file($id, $source);
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $source));
    }

    /**
     * Make an approved upload public.
     *
     * @return bool
     */
    public static function publish($id) {
        // Uploads from before 1.4.0 still have their camera data.
        if (wp_attachment_is_image($id) && !self::clean_attachment($id)) {
            return false;
        }
        return self::make_public($id);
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
        update_post_meta($id, self::UNAPPROVED, 1);
        self::set_status($id, 'private');

        // Before 1.4.0, WordPress saved a video's cover picture as a public attachment.
        $cover = self::get_cover($id);
        $moved = !$cover || self::hide($cover);
        return self::move($id, true) && $moved;
    }

    /**
     * Whether the web server hands out an upload's file to anyone with its address.
     */
    public static function is_exposed($id) {
        $file = get_attached_file($id, true);
        return $file && file_exists($file) && !self::is_private_path($file);
    }

    /**
     * Delete an upload with all its files.
     *
     * @return bool
     */
    public static function delete($id) {
        self::finish_move($id);
        $cover = self::get_cover($id);
        $file  = get_attached_file($id, true);
        $names = $file ? self::get_file_names($id, $file) : array();
        if (!wp_delete_attachment($id, true)) {
            return false;
        }
        // WordPress leaves extra formats to the plugin that made them, which may be gone.
        foreach ($names as $name) {
            if (file_exists(dirname($file) . '/' . $name)) {
                wp_delete_file(dirname($file) . '/' . $name);
            }
        }
        if ($cover) {
            wp_delete_attachment($cover, true);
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
     * Whether a file is in the directory for unapproved uploads.
     */
    public static function is_private_path($path) {
        return strpos(wp_normalize_path($path), wp_normalize_path(self::get_private_dir()) . '/') === 0;
    }

    /**
     * Names of all files belonging to an attachment, the main one first.
     *
     * @return string[]
     */
    private static function get_file_names($id, $file) {
        $names    = array($file);
        $metadata = wp_get_attachment_metadata($id, true);
        $lists    = array();
        if (is_array($metadata)) {
            $names[] = $metadata['original_image'] ?? '';
            foreach (self::SIZE_LISTS as $key) {
                $lists[] = $metadata[$key] ?? array();
            }
        }
        foreach (self::BACKUPS as $key) {
            $lists[] = (array) get_post_meta($id, $key, true);
        }
        array_walk_recursive($lists, function ($value, $key) use (&$names) {
            if ($key === 'file') {
                $names[] = $value;
            }
        });
        return array_values(array_unique(array_map('wp_basename', array_filter($names))));
    }

    /**
     * Move an attachment's files into or out of the private directory.
     *
     * @return bool False if they could not be moved. They are then where they were.
     */
    private static function move($id, $to_private) {
        if (!self::finish_move($id)) {
            return false;
        }

        $file = get_attached_file($id, true);
        if (!$file || !file_exists($file)) {
            return true; // Some sites keep media on another server.
        }
        // An early 1.3.0 kept the guest's own file name in the private directory.
        $has_random_name = (bool) preg_match('/^[a-z0-9]{24}[-.]/', wp_basename($file));
        if (self::is_private_path($file) === $to_private && (!$to_private || $has_random_name)) {
            return true;
        }

        if ($to_private) {
            $target = self::get_private_dir();
            if (!file_exists($target . '/index.php')) {
                self::protect_private_dir();
            }
        } else {
            $uploads = wp_upload_dir();
            if ($uploads['error']) {
                return false;
            }
            $target = $uploads['path'];
        }

        $source = dirname($file);
        $names  = self::get_file_names($id, $file);
        $taken  = array_filter($names, function ($name) use ($target) {
            return file_exists($target . '/' . $name);
        });
        // A new name on the way in means a saved address stops working.
        $renamed = $to_private || $taken
            ? self::rename_all($names, self::get_random_name())
            : array_combine($names, $names);

        update_post_meta($id, self::MOVE, wp_slash(array(
            'from'  => $source,
            'to'    => $target,
            'file'  => wp_basename($file),
            'names' => $renamed,
        )));
        return self::finish_move($id);
    }

    /**
     * Carry out the planned move of an attachment's files, from wherever it stopped.
     *
     * @return bool False if a file could not be moved. All are then back in place.
     */
    private static function finish_move($id) {
        $plan = get_post_meta($id, self::MOVE, true);
        if (!is_array($plan)) {
            return true;
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Both paths are in the uploads directory; failure is handled.
        foreach ($plan['names'] as $old => $new) {
            if (!file_exists($plan['from'] . '/' . $old) || @rename($plan['from'] . '/' . $old, $plan['to'] . '/' . $new)) {
                continue;
            }
            foreach ($plan['names'] as $back_to => $from) {
                if (file_exists($plan['to'] . '/' . $from) && !file_exists($plan['from'] . '/' . $back_to)) {
                    @rename($plan['to'] . '/' . $from, $plan['from'] . '/' . $back_to);
                }
            }
            delete_post_meta($id, self::MOVE);
            return false;
        }
        // phpcs:enable

        $new_file = $plan['to'] . '/' . $plan['names'][$plan['file']];
        if (!file_exists($new_file)) {
            delete_post_meta($id, self::MOVE);
            return false;
        }
        update_attached_file($id, $new_file);

        $metadata = wp_get_attachment_metadata($id, true);
        if (is_array($metadata)) {
            if (isset($metadata['file'])) {
                $metadata['file'] = _wp_relative_upload_path($new_file);
            }
            if (!empty($metadata['original_image'])) {
                $metadata['original_image'] = self::get_new_name($metadata['original_image'], $plan['names']);
            }
            foreach (self::SIZE_LISTS as $key) {
                if (!empty($metadata[$key])) {
                    $metadata[$key] = self::rename_sizes($metadata[$key], $plan['names']);
                }
            }
            wp_update_attachment_metadata($id, $metadata);
        }
        foreach (self::BACKUPS as $key) {
            $backups = get_post_meta($id, $key, true);
            if (is_array($backups)) {
                update_post_meta($id, $key, wp_slash(self::rename_sizes($backups, $plan['names'])));
            }
        }
        delete_post_meta($id, self::MOVE);
        return true;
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

        $type = $path ? wp_check_filetype(wp_basename($path), Wedding_Photo_Uploader_Form::MIME_TYPES) : array('type' => false);
        // phpcs:disable WordPress.WP.AlternativeFunctions -- Sends part of a local file, which WP_Filesystem cannot do.
        $handle = $type['type'] && is_file($path) ? fopen($path, 'rb') : false;
        if (!$handle) {
            wp_die(esc_html__('File missing', 'wedding-photo-uploader'), '', array('response' => 404));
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

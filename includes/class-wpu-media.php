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
     * Absolute path of the directory for unapproved uploads.
     */
    public static function get_private_dir() {
        $uploads = wp_upload_dir(null, false);
        return wp_normalize_path($uploads['basedir'] . '/' . self::FOLDER);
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
     * Remove camera data from a photo.
     *
     * @return bool Whether the file is now free of it.
     */
    public static function clean_photo($path) {
        if (Wedding_Photo_Uploader_Metadata::remove($path)) {
            return true;
        }

        // Slightly damaged files can often be repaired by saving them again.
        $editor = wp_get_image_editor($path);
        if (is_wp_error($editor)) {
            return false;
        }
        $editor->maybe_exif_rotate();
        $type  = wp_check_filetype(wp_basename($path));
        $saved = $editor->save($path, $type['type']);
        return !is_wp_error($saved)
            && wp_normalize_path($saved['path']) === wp_normalize_path($path)
            && Wedding_Photo_Uploader_Metadata::remove($path);
    }

    /**
     * Remove camera data from a photo and every other size of it.
     *
     * WordPress converts HEIC photos to JPEG but keeps the original, camera data
     * included, so that original is deleted.
     *
     * @return bool Whether all files are now free of it.
     */
    public static function clean_attachment($id) {
        $file = get_attached_file($id, true);
        if (!$file || !file_exists($file)) {
            return true;
        }

        foreach (self::get_file_names($id, $file) as $name) {
            $path = dirname($file) . '/' . $name;
            if (!file_exists($path)) {
                continue;
            }
            if (preg_match('/\.hei[cf]$/i', $name) && $name !== wp_basename($file)) {
                wp_delete_file($path);
                $metadata = wp_get_attachment_metadata($id, true);
                unset($metadata['original_image']);
                wp_update_attachment_metadata($id, $metadata);
            } elseif (!self::clean_photo($path)) {
                return false;
            }
        }
        return true;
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
     * @return bool
     */
    public static function hide($id) {
        update_post_meta($id, self::UNAPPROVED, 1);
        self::set_status($id, 'private');

        // Before 1.4.0, WordPress saved a video's cover picture as a public attachment.
        $cover = self::get_cover($id);
        if ($cover && !get_post_meta($cover, self::UNAPPROVED, true)) {
            self::hide($cover);
        }
        return self::move($id, true);
    }

    /**
     * Delete an upload with all its files.
     *
     * @return bool
     */
    public static function delete($id) {
        $cover = self::get_cover($id);
        if (!wp_delete_attachment($id, true)) {
            return false;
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
        return strpos(wp_normalize_path($path), self::get_private_dir() . '/') === 0;
    }

    /**
     * Names of all files belonging to an attachment, the main one first.
     *
     * @return string[]
     */
    private static function get_file_names($id, $file) {
        $names    = array($file);
        $metadata = wp_get_attachment_metadata($id, true);
        $backups  = get_post_meta($id, '_wp_attachment_backup_sizes', true);

        if (is_array($metadata)) {
            $names[] = $metadata['original_image'] ?? '';
            $names   = array_merge($names, wp_list_pluck($metadata['sizes'] ?? array(), 'file'));
        }
        if (is_array($backups)) {
            $names = array_merge($names, wp_list_pluck($backups, 'file'));
        }
        return array_values(array_unique(array_map('wp_basename', array_filter($names))));
    }

    /**
     * Move an attachment's files into or out of the private directory.
     *
     * @return bool False if a file could not be moved. All are then back in place.
     */
    private static function move($id, $to_private) {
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

        $moved = array();
        foreach ($renamed as $old => $new) {
            if (!file_exists($source . '/' . $old)) {
                continue;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Both paths are in the uploads directory; failure is handled.
            if (!@rename($source . '/' . $old, $target . '/' . $new)) {
                foreach ($moved as $back_to => $from) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- As above.
                    rename($target . '/' . $from, $source . '/' . $back_to);
                }
                return false;
            }
            $moved[$old] = $new;
        }

        $new_file = $target . '/' . $renamed[wp_basename($file)];
        update_attached_file($id, $new_file);

        $metadata = wp_get_attachment_metadata($id, true);
        if (is_array($metadata)) {
            if (isset($metadata['file'])) {
                $metadata['file'] = _wp_relative_upload_path($new_file);
            }
            if (!empty($metadata['original_image'])) {
                $metadata['original_image'] = $renamed[wp_basename($metadata['original_image'])];
            }
            if (!empty($metadata['sizes'])) {
                $metadata['sizes'] = self::rename_sizes($metadata['sizes'], $renamed);
            }
            wp_update_attachment_metadata($id, $metadata);
        }
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if (is_array($backups)) {
            update_post_meta($id, '_wp_attachment_backup_sizes', self::rename_sizes($backups, $renamed));
        }
        return true;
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
        foreach ($sizes as $key => $size) {
            if (!empty($size['file'])) {
                $sizes[$key]['file'] = $renamed[wp_basename($size['file'])];
            }
        }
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

<?php
/**
 * Privacy, moderation, and attachment lifecycle for guest uploads.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles private storage, REST exclusion, admin preview, and publish/delete flows.
 */
class WPU_Security {

    const GUEST_META_KEY = '_wpu_guest_upload';

    /**
     * Register hooks.
     */
    public function __construct() {
        add_filter('upload_dir', array($this, 'maybe_use_wedding_upload_dir'));
        add_filter('rest_attachment_query', array($this, 'exclude_guest_attachments_from_rest'), 10, 2);
        add_filter('rest_request_before_callbacks', array($this, 'block_pending_guest_attachment_rest'), 10, 3);
        add_filter('ajax_query_attachments_args', array($this, 'exclude_guest_from_media_library'));
        add_action('delete_attachment', array($this, 'delete_wedding_photos_row'), 10, 2);
        add_action('wp_ajax_wpu_preview_media', array($this, 'serve_admin_preview'));
    }

    /**
     * Whether the upload handler is currently processing a guest upload.
     *
     * @var bool
     */
    public static $guest_upload_in_progress = false;

    /**
     * Allowed MIME map for wp_handle_upload (server-side).
     *
     * @return array<string, string>
     */
    public static function get_plugin_mimes() {
        $settings = get_option('wpu_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $allowed_types = isset($settings['allowed_types']) ? $settings['allowed_types'] : array('jpg', 'jpeg', 'png', 'gif', 'webp', 'heif', 'heic', 'mp4', 'mov', 'avi', 'mkv', 'webm');
        $map = array(
            'jpg|jpeg'     => 'image/jpeg',
            'png'          => 'image/png',
            'gif'          => 'image/gif',
            'webp'         => 'image/webp',
            'heif|heic'    => 'image/heif',
            'mp4'          => 'video/mp4',
            'mov'          => 'video/quicktime',
            'avi'          => 'video/x-msvideo',
            'mkv'          => 'video/x-matroska',
            'webm'         => 'video/webm',
        );
        $mimes = array();
        foreach ($map as $ext => $mime) {
            $parts = explode('|', $ext);
            foreach ($parts as $single) {
                if (in_array($single, $allowed_types, true)) {
                    $mimes[ $ext ] = $mime;
                    break;
                }
            }
        }
        return apply_filters('wpu_allowed_upload_mimes', $mimes);
    }

    /**
     * During guest uploads, store files under uploads/wedding-photos/ (not web-accessible).
     *
     * @param array $dirs Upload dir array.
     * @return array
     */
    public function maybe_use_wedding_upload_dir($dirs) {
        if (!self::$guest_upload_in_progress) {
            return $dirs;
        }
        $subdir = '/wedding-photos';
        $dirs['subdir'] = $subdir;
        $dirs['path']   = $dirs['basedir'] . $subdir;
        $dirs['url']    = $dirs['baseurl'] . $subdir;
        if (!file_exists($dirs['path'])) {
            wp_mkdir_p($dirs['path']);
            self::write_protected_htaccess($dirs['path']);
        }
        return $dirs;
    }

    /**
     * Write Apache deny rules for direct HTTP access. Document nginx equivalent in readme/CHANGELOG.
     *
     * @param string $dir Absolute directory path.
     */
    public static function write_protected_htaccess($dir) {
        if (!is_dir($dir)) {
            return;
        }
        $content  = "# Wedding Photo Uploader: block direct HTTP access to pending guest media.\n";
        $content .= "# Nginx: location ^~ /wp-content/uploads/wedding-photos/ { deny all; return 404; }\n";
        $content .= "Options -Indexes\n";
        $content .= "<IfModule mod_authz_core.c>\n";
        $content .= "    Require all denied\n";
        $content .= "</IfModule>\n";
        $content .= "<IfModule !mod_authz_core.c>\n";
        $content .= "    Order deny,allow\n";
        $content .= "    Deny from all\n";
        $content .= "</IfModule>\n";
        $content .= "<FilesMatch \"\\.(?i:php|php3|php4|php5|php7|phtml|pht|phar|cgi|pl|asp|aspx|sh)$\">\n";
        $content .= "    <IfModule mod_authz_core.c>\n";
        $content .= "        Require all denied\n";
        $content .= "    </IfModule>\n";
        $content .= "</FilesMatch>\n";
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        file_put_contents($dir . '/.htaccess', $content);
        if (!file_exists($dir . '/index.php')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
    }

    /**
     * Mark attachment as a guest upload pending moderation.
     *
     * @param int $attachment_id Attachment ID.
     */
    public static function mark_guest_attachment_pending($attachment_id) {
        update_post_meta($attachment_id, self::GUEST_META_KEY, 'pending');
        wp_update_post(array(
            'ID'          => $attachment_id,
            'post_status' => 'private',
        ));
    }

    /**
     * Strip EXIF/metadata from images when possible (Imagick stripImage or editor save).
     *
     * @param string $file_path Absolute path to uploaded file.
     * @param string $mime_type Verified MIME type.
     * @return bool True on success or if skipped (non-image).
     */
    public static function strip_image_metadata($file_path, $mime_type) {
        if (strpos($mime_type, 'image/') !== 0) {
            return true;
        }
        if (!file_exists($file_path)) {
            return false;
        }
        if (class_exists('Imagick')) {
            try {
                $imagick = new Imagick($file_path); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.imagickRemoved
                if (method_exists($imagick, 'stripImage')) {
                    $imagick->stripImage();
                    $imagick->writeImage($file_path);
                }
                $imagick->clear();
                $imagick->destroy();
                return true;
            } catch (Exception $e) {
                error_log('WPU EXIF strip (Imagick): ' . $e->getMessage());
                if (in_array($mime_type, array('image/heif', 'image/heic'), true)) {
                    return true;
                }
            }
        }
        if (!function_exists('wp_get_image_editor')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $editor = wp_get_image_editor($file_path);
        if (is_wp_error($editor)) {
            return true;
        }
        $saved = $editor->save($file_path);
        if (is_wp_error($saved)) {
            error_log('WPU EXIF strip (editor): ' . $saved->get_error_message());
            return true;
        }
        return true;
    }

    /**
     * Classify photo vs video from server-verified MIME.
     *
     * @param string $mime_type MIME type.
     * @return string 'photo' or 'video'.
     */
    public static function classify_file_type($mime_type) {
        if (strpos($mime_type, 'video/') === 0) {
            return 'video';
        }
        return 'photo';
    }

    /**
     * After approval, move attachment into the default public upload tree for gallery URLs.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    public static function publish_guest_attachment($attachment_id) {
        $attachment_id = absint($attachment_id);
        if ($attachment_id < 1) {
            return false;
        }

        if (!self::should_relocate_on_approve($attachment_id)) {
            wp_update_post(array(
                'ID'          => $attachment_id,
                'post_status' => 'inherit',
            ));
            update_post_meta($attachment_id, self::GUEST_META_KEY, 'approved');
            return true;
        }

        $file = get_attached_file($attachment_id);
        if (!$file || !file_exists($file)) {
            return false;
        }

        self::$guest_upload_in_progress = false;
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            return false;
        }
        $filename = wp_unique_filename($upload['path'], basename($file));
        $dest     = $upload['path'] . '/' . $filename;

        if (!wp_mkdir_p($upload['path'])) {
            return false;
        }

        if (!copy($file, $dest)) {
            return false;
        }

        update_attached_file($attachment_id, $dest);
        self::delete_resized_copies($attachment_id, $file);
        wp_delete_file($file);

        wp_update_post(array(
            'ID'          => $attachment_id,
            'post_status' => 'inherit',
        ));
        update_post_meta($attachment_id, self::GUEST_META_KEY, 'approved');

        if (file_exists(ABSPATH . 'wp-admin/includes/image.php')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $meta = wp_generate_attachment_metadata($attachment_id, $dest);
            wp_update_attachment_metadata($attachment_id, $meta);
        }
        return true;
    }

    /**
     * Remove intermediate sizes and the unscaled original left beside a pending file.
     *
     * @param int    $attachment_id Attachment ID.
     * @param string $original_file Absolute path of the file being moved.
     */
    private static function delete_resized_copies($attachment_id, $original_file) {
        $meta = wp_get_attachment_metadata($attachment_id);
        if (!is_array($meta)) {
            return;
        }

        $dir = wp_normalize_path(dirname($original_file));
        $names = array();
        if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
            foreach ($meta['sizes'] as $size) {
                if (is_array($size) && !empty($size['file'])) {
                    $names[] = $size['file'];
                }
            }
        }
        if (!empty($meta['original_image'])) {
            $names[] = $meta['original_image'];
        }

        $original_normalized = wp_normalize_path($original_file);
        foreach ($names as $name) {
            $name = wp_basename($name);
            if ('' === $name) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path) && wp_normalize_path($path) !== $original_normalized) {
                wp_delete_file($path);
            }
        }
    }

    /**
     * Delete attachment and files for rejected items.
     *
     * @param int $image_id Attachment post ID.
     */
    /**
     * Remove plugin table row(s) for an attachment ID.
     *
     * @param int $image_id Attachment post ID.
     */
    public static function delete_wedding_photos_row_by_image_id($image_id) {
        $image_id = absint($image_id);
        if ($image_id < 1) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'wedding_photos';
        $wpdb->delete($table, array('image_id' => $image_id), array('%d'));
    }

    public static function delete_guest_attachment($image_id) {
        $image_id = absint($image_id);
        if ($image_id < 1) {
            return;
        }
        if (get_post($image_id)) {
            wp_delete_attachment($image_id, true);
        }
        self::delete_wedding_photos_row_by_image_id($image_id);
    }

    /**
     * @param array<string, mixed> $args    Query args.
     * @param WP_REST_Request      $request Request.
     * @return array<string, mixed>
     */
    public function exclude_guest_attachments_from_rest($args, $request) {
        $args['meta_query'] = isset($args['meta_query']) ? $args['meta_query'] : array();
        $args['meta_query'][] = array(
            'relation' => 'OR',
            array(
                'key'     => self::GUEST_META_KEY,
                'compare' => 'NOT EXISTS',
            ),
            array(
                'key'     => self::GUEST_META_KEY,
                'value'   => 'approved',
                'compare' => '=',
            ),
        );
        return $args;
    }

    /**
     * Block single-item REST access to pending guest attachments for non-moderators.
     *
     * @param WP_REST_Response|WP_Error|null $result  Response to replace the requested version.
     * @param WP_REST_Server                 $server  Server instance.
     * @param WP_REST_Request                $request Request used to generate the response.
     * @return WP_REST_Response|WP_Error|null
     */
    public function block_pending_guest_attachment_rest($result, $server, $request) {
        if (null !== $result) {
            return $result;
        }
        if (!($request instanceof WP_REST_Request)) {
            return $result;
        }
        if ('GET' !== $request->get_method()) {
            return $result;
        }
        $route = $request->get_route();
        if (!preg_match('#^/wp/v2/media/(\d+)$#', $route, $matches)) {
            return $result;
        }
        if (current_user_can('manage_options')) {
            return $result;
        }
        $attachment_id = absint($matches[1]);
        $flag          = get_post_meta($attachment_id, self::GUEST_META_KEY, true);
        if ($flag && 'approved' !== $flag) {
            return new WP_Error(
                'rest_forbidden',
                __('Media is not available.', 'wedding-photo-uploader'),
                array('status' => 403)
            );
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $query Query args.
     * @return array<string, mixed>
     */
    public function exclude_guest_from_media_library($query) {
        $query['meta_query'] = isset($query['meta_query']) ? $query['meta_query'] : array();
        $query['meta_query'][] = array(
            'relation' => 'OR',
            array(
                'key'     => self::GUEST_META_KEY,
                'compare' => 'NOT EXISTS',
            ),
            array(
                'key'     => self::GUEST_META_KEY,
                'value'   => 'approved',
                'compare' => '=',
            ),
        );
        return $query;
    }

    /**
     * Keep custom table in sync when attachments are removed elsewhere.
     *
     * @param int  $post_id Post ID.
     * @param WP_Post $post Post object.
     */
    public function delete_wedding_photos_row($post_id, $post) {
        if (!$post || 'attachment' !== $post->post_type) {
            return;
        }
        self::delete_wedding_photos_row_by_image_id($post_id);
    }

    /**
     * Whether approve should copy the file out of wedding-photos (1.3.0+ guest uploads).
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    public static function should_relocate_on_approve($attachment_id) {
        if (self::is_protected_guest_attachment($attachment_id)) {
            return true;
        }
        return self::attachment_file_in_wedding_photos($attachment_id);
    }

    /**
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    private static function attachment_file_in_wedding_photos($attachment_id) {
        $file = get_attached_file($attachment_id);
        if (!$file) {
            return false;
        }
        $upload = wp_upload_dir();
        if (empty($upload['basedir'])) {
            return false;
        }
        $normalized = wp_normalize_path($file);
        $base       = wp_normalize_path(trailingslashit($upload['basedir']));
        return strpos($normalized, $base . 'wedding-photos/') === 0;
    }

    /**
     * Capability-checked proxy for moderators to preview pending media.
     */
    public function serve_admin_preview() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden.', 'wedding-photo-uploader'), '', array('response' => 403));
        }
        $attachment_id = isset($_GET['attachment_id']) ? absint($_GET['attachment_id']) : 0;
        $nonce         = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (!$attachment_id || !wp_verify_nonce($nonce, 'wpu_preview_' . $attachment_id)) {
            wp_die(esc_html__('Invalid request.', 'wedding-photo-uploader'), '', array('response' => 403));
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT image_id FROM {$wpdb->prefix}wedding_photos WHERE image_id = %d",
            $attachment_id
        ));
        if (!$row) {
            wp_die(esc_html__('Not found.', 'wedding-photo-uploader'), '', array('response' => 404));
        }
        $file = get_attached_file($attachment_id);
        if (!$file || !is_readable($file)) {
            wp_die(esc_html__('File not found.', 'wedding-photo-uploader'), '', array('response' => 404));
        }
        $mime = get_post_mime_type($attachment_id);
        if (!$mime) {
            $checked = wp_check_filetype_and_ext($file, basename($file), self::get_plugin_mimes());
            $mime    = isset($checked['type']) ? $checked['type'] : 'application/octet-stream';
        }
        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . sanitize_file_name(basename($file)) . '"');
        header('Content-Length: ' . filesize($file));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        readfile($file);
        exit;
    }

    /**
     * Admin preview URL for an attachment (pending / protected storage).
     *
     * @param int $attachment_id Attachment ID.
     * @return string
     */
    public static function get_admin_preview_url($attachment_id) {
        return wp_nonce_url(
            add_query_arg(
                array(
                    'action'        => 'wpu_preview_media',
                    'attachment_id' => absint($attachment_id),
                ),
                admin_url('admin-ajax.php')
            ),
            'wpu_preview_' . absint($attachment_id)
        );
    }

    /**
     * Whether this attachment is still in protected (non-published) guest storage.
     *
     * @param int $attachment_id Attachment ID.
     * @return bool
     */
    public static function is_protected_guest_attachment($attachment_id) {
        $flag = get_post_meta($attachment_id, self::GUEST_META_KEY, true);
        return $flag && 'approved' !== $flag;
    }

    /**
     * Resolve media URL for admin UI (proxy when protected).
     *
     * @param int $attachment_id Attachment ID.
     * @return string
     */
    public static function get_moderation_media_url($attachment_id) {
        if (self::is_protected_guest_attachment($attachment_id)) {
            return self::get_admin_preview_url($attachment_id);
        }
        $url = wp_get_attachment_url($attachment_id);
        return $url ? $url : '';
    }
}
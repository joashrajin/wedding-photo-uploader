<?php
/**
 * The guest upload form block and its upload endpoint.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Form {
    const NONCE_ACTION = 'aisle_album_upload';
    const NONCE_FIELD  = 'aisle_album_nonce';
    const CODE_FIELD   = 'aisle_album_code';

    /**
     * A field guests cannot see. Only automated spam fills it in.
     */
    const TRAP_FIELD = 'aisle_album_extra';

    /**
     * Row status while an upload has reserved a quota slot and is still being processed.
     */
    const RESERVATION_STATUS = 'uploading';

    /**
     * Seconds to wait for the quota lock before asking the guest to retry.
     */
    const QUOTA_LOCK_TIMEOUT = 5;

    /**
     * Seconds after which an unfinished reservation row is considered abandoned.
     */
    const RESERVATION_TTL = 900;

    /**
     * Every media type the plugin can accept, by file extension. The types must
     * match WordPress's own list, or wp_handle_upload() refuses the file.
     */
    const MIME_TYPES = array(
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'heif' => 'image/heif',
        'heic' => 'image/heic',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'mp4'  => 'video/mp4',
        'mov'  => 'video/quicktime',
        'avi'  => 'video/avi',
        'mkv'  => 'video/x-matroska',
        'webm' => 'video/webm',
    );

    /**
     * The upload being saved: its path, its site, and its attachment ID once it has one.
     */
    private $unfinished = null;

    public function __construct() {
        add_action('init', array($this, 'register_block'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_early'));
        add_action('wp_ajax_aisle_album_upload', array($this, 'handle_upload'));
        add_action('wp_ajax_nopriv_aisle_album_upload', array($this, 'handle_upload'));
    }

    /**
     * Register the uploader block and its front-end assets.
     */
    public function register_block() {
        wp_register_style('aisle-album', AISLE_ALBUM_URL . 'assets/css/styles.css', array('dashicons'), AISLE_ALBUM_VERSION);
        wp_register_script('aisle-album-form', AISLE_ALBUM_URL . 'assets/js/scripts.js', array('jquery'), AISLE_ALBUM_VERSION, true);

        register_block_type(AISLE_ALBUM_DIR . 'blocks/uploader', array(
            'render_callback' => array($this, 'render_block'),
        ));
    }

    /**
     * Load the stylesheet in the head when the page is known to contain the block.
     * Anywhere else (widgets, templates) render_block() loads it.
     */
    public function enqueue_early() {
        if (is_singular() && has_block('wedding-photo-uploader/photo-form')) {
            wp_enqueue_style('aisle-album');
        }
    }

    /**
     * Server-side render callback for the block.
     */
    public function render_block($attributes) {
        $settings   = $this->get_settings();
        $extensions = $this->get_allowed_extensions($settings);
        $max_photo  = $this->get_max_file_size($settings, 'photo');
        $max_video  = $this->get_max_file_size($settings, 'video');

        wp_enqueue_style('aisle-album');
        wp_enqueue_script('aisle-album-form');
        wp_localize_script('aisle-album-form', 'aisleAlbum', array(
            'ajaxUrl'       => admin_url('admin-ajax.php'),
            'maxPhotoBytes' => $max_photo,
            'maxVideoBytes' => $max_video,
        ));

        $styles = array();
        if (!empty($attributes['fontSize'])) {
            $styles[] = 'font-size: ' . $this->add_css_unit($attributes['fontSize']);
        }
        if (!empty($attributes['padding']) && is_array($attributes['padding'])) {
            $padding = array_merge(array('top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0), $attributes['padding']);
            $styles[] = 'padding: ' . implode(' ', array(
                $this->add_css_unit($padding['top']),
                $this->add_css_unit($padding['right']),
                $this->add_css_unit($padding['bottom']),
                $this->add_css_unit($padding['left']),
            ));
        }
        if (isset($attributes['borderRadius']) && $attributes['borderRadius'] !== '') {
            $styles[] = 'border-radius: ' . $this->add_css_unit($attributes['borderRadius']);
        }

        $styles = $styles ? array(safecss_filter_attr(implode('; ', $styles))) : array();

        // Checked separately, because safecss_filter_attr() refuses rgb() and hsl().
        foreach (array('background-color' => 'backgroundColor', 'color' => 'textColor') as $property => $name) {
            $color = Aisle_Album_Gallery::sanitize_color($attributes[$name] ?? '');
            if ($color !== '') {
                $styles[] = $property . ': ' . $color;
            }
        }

        $wrapper = array('class' => 'wedding-photo-uploader');
        if ($styles) {
            $wrapper['style'] = implode('; ', $styles) . ';';
        }

        $title       = $attributes['title'] ?? __('Share Your Wedding Media', 'aisle-album');
        $description = $attributes['description'] ?? __('Please upload your wedding photos and videos here. They will be reviewed before being added to the gallery.', 'aisle-album');
        $button      = !empty($attributes['submitButtonText']) ? $attributes['submitButtonText'] : __('Upload Media', 'aisle-album');

        ob_start();
        ?>
        <div <?php echo Aisle_Album_Gallery::get_wrapper_attributes($wrapper); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes these attributes. ?>>
            <h2 class="wedding-photo-uploader-title"><?php echo wp_kses_post($title); ?></h2>
            <p class="wedding-photo-uploader-description"><?php echo wp_kses_post($description); ?></p>

            <form id="wedding-photo-form" class="wpu-form" method="post" enctype="multipart/form-data">
                <noscript>
                    <p class="wpu-noscript"><?php esc_html_e('JavaScript is required to upload files. Please enable it in your browser and reload the page.', 'aisle-album'); ?></p>
                </noscript>
                <div class="form-group">
                    <label for="uploader_name"><?php esc_html_e('Your Name *', 'aisle-album'); ?></label>
                    <input type="text" id="uploader_name" name="uploader_name" maxlength="100" autocomplete="name" required>
                </div>

                <?php if (!empty($settings['access_code_enabled'])): ?>
                    <div class="form-group">
                        <label for="<?php echo esc_attr(self::CODE_FIELD); ?>"><?php esc_html_e('Event Access Code *', 'aisle-album'); ?></label>
                        <input type="text" id="<?php echo esc_attr(self::CODE_FIELD); ?>" name="<?php echo esc_attr(self::CODE_FIELD); ?>" autocomplete="off" autocapitalize="none" spellcheck="false" required>
                    </div>
                <?php endif; ?>

                <div class="form-group">
                    <label for="photo_upload"><?php esc_html_e('Select Photos & Videos *', 'aisle-album'); ?></label>
                    <div class="drag-drop-area">
                        <div class="drag-drop-message">
                            <i class="dashicons dashicons-upload" aria-hidden="true"></i>
                            <p><?php esc_html_e('Drag & drop photos and videos here or click to select', 'aisle-album'); ?></p>
                            <p class="small"><?php
                                echo esc_html(sprintf(
                                    /* translators: 1: list of file extensions, 2: photo size limit such as "20 MB", 3: video size limit, 4: number of files */
                                    __('Accepted formats: %1$s (Photos: max %2$s, Videos: max %3$s, %4$d files max)', 'aisle-album'),
                                    implode(', ', $extensions),
                                    size_format($max_photo),
                                    size_format($max_video),
                                    $this->get_max_files($settings)
                                ));
                            ?></p>
                        </div>
                        <input type="file" id="photo_upload" name="photo_upload[]" multiple
                               accept="<?php echo esc_attr($this->get_accept_attribute($extensions)); ?>" required>
                    </div>
                </div>

                <div class="wpu-extra-field" aria-hidden="true">
                    <label for="<?php echo esc_attr(self::TRAP_FIELD); ?>"><?php esc_html_e('Leave this field empty', 'aisle-album'); ?></label>
                    <input type="text" id="<?php echo esc_attr(self::TRAP_FIELD); ?>" name="<?php echo esc_attr(self::TRAP_FIELD); ?>" tabindex="-1" autocomplete="off">
                </div>

                <?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD, false); ?>

                <div class="form-group">
                    <button type="submit" id="submit-photos" class="wpu-submit-button"><?php echo esc_html($button); ?></button>
                </div>

                <div id="upload-messages" class="wpu-status-message" role="status" aria-live="polite"></div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Receive an upload. This endpoint is open to logged-out visitors.
     */
    public function handle_upload() {
        add_action('add_attachment', array($this, 'note_attachment'), 0);
        register_shutdown_function(array($this, 'discard_unfinished'));

        // Keep stray notices from other code out of the JSON response.
        ob_start();

        try {
            $result = $this->process_upload();
        } catch (Throwable $e) {
            $result = new WP_Error('system_error', __('A system error occurred. Please try again.', 'aisle-album'));
        }

        ob_end_clean();

        if (is_wp_error($result)) {
            wp_send_json_error(array(
                'message' => implode("\n", $result->get_error_messages()),
                // Sending the other files would fail in the same way.
                'stop'    => in_array('stop', array_map(array($result, 'get_error_data'), $result->get_error_codes()), true),
            ));
        }

        wp_send_json_success(sprintf(
            /* translators: %d: number of files */
            _n('Successfully uploaded %d file. It will be reviewed by an administrator.', 'Successfully uploaded %d files. They will be reviewed by an administrator.', $result, 'aisle-album'),
            $result
        ));
    }

    /**
     * Validate the request and store its files.
     *
     * @return int|WP_Error Number of files stored, or what went wrong.
     */
    private function process_upload() {
        if (!check_ajax_referer(self::NONCE_ACTION, self::NONCE_FIELD, false)) {
            return new WP_Error('expired', __('This page has expired. Please reload it and try again.', 'aisle-album'), 'stop');
        }

        if (!empty($_POST[self::TRAP_FIELD])) {
            return new WP_Error('trap', __('This upload could not be accepted. Please reload the page and try again.', 'aisle-album'), 'stop');
        }

        // Throttle per client to prevent resource-exhaustion abuse.
        if (!$this->check_rate_limit()) {
            return new WP_Error('rate_limit', __('Too many uploads from your connection. Please wait a while and try again.', 'aisle-album'), 'stop');
        }

        $settings = $this->get_settings();
        if (!$settings) {
            // The installer has not finished, so nobody knows whether a code is required.
            return new WP_Error('not_ready', __('Uploads are not possible right now. Please try again later.', 'aisle-album'), 'stop');
        }
        if (!empty($settings['access_code_enabled']) && !isset($_POST[self::CODE_FIELD])) {
            // The guest opened the form, or a cache stored it, before a code was required.
            return new WP_Error('expired', __('This page has expired. Please reload it and try again.', 'aisle-album'), 'stop');
        }
        $code     = isset($_POST[self::CODE_FIELD]) ? self::normalize_code(wp_unslash($_POST[self::CODE_FIELD])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_code() sanitizes it.
        $refused  = $this->check_access_code($code, $settings);
        if ($refused) {
            return new WP_Error('code', $refused, 'stop');
        }

        $uploader_name = isset($_POST['uploader_name']) ? sanitize_text_field(wp_unslash($_POST['uploader_name'])) : '';
        $uploader_name = trim(mb_substr($uploader_name, 0, 100)); // Column width.
        if ($uploader_name === '') {
            return new WP_Error('no_name', __('Please provide your name.', 'aisle-album'), 'stop');
        }

        $files = $this->get_submitted_files();
        if (!$files) {
            return new WP_Error('no_files', __('Please select at least one file to upload.', 'aisle-album'));
        }

        // The front end sends one file per request, so this only bounds bulk requests.
        $max_per_request = (int) apply_filters('aisle_album_max_files_per_request', 25);
        if (count($files) > $max_per_request) {
            return new WP_Error('too_many', sprintf(
                /* translators: %d: number of files */
                __('Too many files in one request. Please upload at most %d at a time.', 'aisle-album'),
                $max_per_request
            ));
        }

        $errors = new WP_Error();
        $stored = 0;

        foreach ($files as $file) {
            $result = $this->store_file($file, $uploader_name, $settings);
            if (is_wp_error($result)) {
                $errors->add($result->get_error_code(), $result->get_error_message(), $result->get_error_data());
                if ($result->get_error_data() === 'stop') {
                    break;
                }
            } else {
                $stored++;
            }
        }

        if ($stored) {
            // A mail failure must never fail the upload.
            try {
                $this->maybe_send_upload_notification($settings);
            } catch (Throwable $e) {
                unset($e);
            }
        }

        return $errors->get_error_codes() ? $errors : $stored;
    }

    /**
     * Turn PHP's $_FILES layout into one array per file.
     *
     * @return array[]
     */
    private function get_submitted_files() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- process_upload() checked the nonce; store_file() validates every field.
        if (empty($_FILES['photo_upload']['name'])) {
            return array();
        }
        $raw = $_FILES['photo_upload'];
        // phpcs:enable

        $files = array();
        foreach (array_keys((array) $raw['name']) as $i) {
            $file = array();
            foreach (array('name', 'tmp_name', 'error', 'size') as $field) {
                $values = (array) $raw[$field];
                $file[$field] = $values[$i] ?? '';
            }
            if (!is_string($file['name']) || !is_string($file['tmp_name'])) {
                continue; // Nested field names; not something the form sends.
            }
            $files[] = $file;
        }
        return $files;
    }

    /**
     * Validate one file and save it as a private attachment awaiting review.
     *
     * @return true|WP_Error
     */
    private function store_file($file, $uploader_name, $settings) {
        $name = sanitize_file_name($file['name']);

        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            return new WP_Error('upload', sprintf('%s: %s', $name, $this->get_upload_error_message((int) $file['error'])));
        }

        // Decide the type from the extension. The type sent by the browser is
        // untrusted, and is often empty or non-standard for HEIC, AVI and MKV.
        $extensions = $this->get_allowed_extensions($settings);
        $allowed    = array_intersect_key(self::MIME_TYPES, array_flip($extensions));
        $filetype   = wp_check_filetype($name, $allowed);
        if (!$filetype['type']) {
            return new WP_Error('type', sprintf(
                /* translators: 1: file name, 2: list of file extensions */
                __('%1$s: this file type is not accepted. Accepted formats: %2$s', 'aisle-album'),
                $name,
                implode(', ', $extensions)
            ));
        }

        $kind     = strpos($filetype['type'], 'video/') === 0 ? 'video' : 'photo';
        $max_size = $this->get_max_file_size($settings, $kind);
        if ((int) $file['size'] > $max_size) {
            return new WP_Error('size', sprintf(
                /* translators: 1: file name, 2: size such as "20 MB" */
                __('%1$s: this file is too large. The limit is %2$s.', 'aisle-album'),
                $name,
                size_format($max_size)
            ));
        }

        // The content must be an allowed media type too, whatever the name says.
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $real  = $finfo ? finfo_file($finfo, $file['tmp_name']) : '';
            if ($real === 'video/x-msvideo') {
                $real = 'video/avi'; // Two names for the same format.
            }
            // Cameras label the same kinds of video in many ways. WordPress checks them again below.
            $is_video = $kind === 'video' && $real
                && (strpos($real, 'video/') === 0 || ($real === 'application/octet-stream' && $this->is_quicktime($file['tmp_name'])));
            if ($real && !$is_video && !in_array($real, $allowed, true)) {
                return new WP_Error('content', sprintf(
                    /* translators: %s: file name */
                    __('%s: this file is damaged or is not a real photo or video.', 'aisle-album'),
                    $name
                ));
            }
        }

        $reservation = $this->reserve_quota_slot($uploader_name, $name, $kind, $settings);
        if (is_wp_error($reservation)) {
            return $reservation;
        }

        $this->unfinished = array(
            'path'           => '',
            'site'           => get_current_blog_id(),
            'id'             => 0,
            'reservation_id' => $reservation,
        );

        // Other plugins may act on new media, and fail.
        $file['name'] = $name;
        try {
            Aisle_Album_Media::check_private_dir();
            $error = $this->save_file($file, $kind, $allowed, $uploader_name, $reservation);
        } catch (Throwable $e) {
            $error = $this->get_save_error($name);
        }
        if ($error) {
            $this->discard_unfinished();
            return new WP_Error('save', $error);
        }
        $this->unfinished = null;
        return true;
    }

    /**
     * Save a valid file, create its thumbnails and add it to the moderation queue.
     *
     * @return string What to tell the guest if that failed, or ''.
     */
    private function save_file($file, $kind, $allowed, $uploader_name, $reservation_id) {
        global $wpdb;

        $name = $file['name'];
        add_filter('upload_dir', array('Aisle_Album_Media', 'filter_upload_dir'));
        try {
            $upload = wp_handle_upload($file, array(
                'test_form'                => false,
                'mimes'                    => $allowed,
                'unique_filename_callback' => array($this, 'random_filename'),
            ));
        } finally {
            remove_filter('upload_dir', array('Aisle_Album_Media', 'filter_upload_dir'));
        }
        if (isset($upload['error'])) {
            return sprintf('%s: %s', $name, $upload['error']);
        }

        // Clean photos before WordPress copies their camera data to every thumbnail.
        // HEIC is cleaned below, once WordPress has converted it.
        $is_heic = Aisle_Album_Media::is_heic($upload['file']);
        if ($kind === 'photo' && !$is_heic && !Aisle_Album_Media::clean_photo($upload['file'])) {
            return $this->get_photo_error($name);
        }

        $attach_id = wp_insert_attachment(array(
            'post_mime_type' => $upload['type'],
            'post_title'     => preg_replace('/\.[^.]+$/', '', $name),
            'post_content'   => '',
            'post_status'    => 'private', // Made public when an admin approves it.
            'meta_input'     => $kind === 'photo' && !$is_heic ? array(Aisle_Album_Media::CLEANED => 1) : array(),
        ), $upload['file'], 0, true);
        if (is_wp_error($attach_id)) {
            return $this->get_save_error($name);
        }

        add_filter('wp_read_video_metadata', array($this, 'drop_cover'));
        try {
            $metadata = wp_generate_attachment_metadata($attach_id, $upload['file']);
        } finally {
            remove_filter('wp_read_video_metadata', array($this, 'drop_cover'));
        }
        wp_update_attachment_metadata($attach_id, $metadata);

        if ($kind === 'photo' && (empty($metadata['width'])
            || !wp_attachment_is_image($attach_id)
            || !Aisle_Album_Media::clean_attachment($attach_id))) {
            return $this->get_photo_error($name);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $saved = $wpdb->update(
            $wpdb->prefix . 'aisle_album_uploads',
            array(
                'image_id'      => $attach_id,
                'status'        => 'pending',
                'date_uploaded' => current_time('mysql'),
            ),
            array(
                'id'     => $reservation_id,
                'status' => self::RESERVATION_STATUS,
            ),
            array('%d', '%s', '%s'),
            array('%d', '%s')
        );
        if (!$saved) {
            return $this->get_save_error($name);
        }

        // Last, so that if the server is stopped halfway, the upload is left in the Media
        // Library, where the owner can find and delete it.
        update_post_meta($attach_id, Aisle_Album_Media::UNAPPROVED, 1);
        return '';
    }

    /**
     * Note the attachment made for the upload being saved.
     */
    public function note_attachment($attachment_id) {
        if ($this->unfinished && !$this->unfinished['id'] && $this->is_unfinished($attachment_id)) {
            $this->unfinished['id'] = $attachment_id;
        }
    }

    /**
     * Whether an attachment is the upload being saved, and not other media that a
     * plugin added meanwhile, or media with the same ID on another site of a network.
     */
    private function is_unfinished($attachment_id) {
        if (!$this->unfinished || $this->unfinished['path'] === '') {
            return false;
        }
        $file = (string) get_attached_file($attachment_id, true);
        return get_current_blog_id() === $this->unfinished['site']
            && strpos(wp_basename($file), pathinfo($this->unfinished['path'], PATHINFO_FILENAME)) === 0;
    }

    /**
     * Remove what is left of an upload that failed. Also runs when PHP stops, for
     * example because a photo needs more memory than the server allows.
     */
    public function discard_unfinished() {
        if (!$this->unfinished) {
            return;
        }
        // A plugin that failed while it copied the upload to another site is still there.
        while (is_multisite() && ms_is_switched() && get_current_blog_id() !== $this->unfinished['site']) {
            restore_current_blog();
        }

        $path           = $this->unfinished['path'];
        $id             = $this->unfinished['id'];
        $reservation_id = (int) ($this->unfinished['reservation_id'] ?? 0);
        $delete         = $id && $this->is_unfinished($id);
        $this->unfinished = null;

        if ($reservation_id) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
            $wpdb->delete(
                $wpdb->prefix . 'aisle_album_uploads',
                array(
                    'id'     => $reservation_id,
                    'status' => self::RESERVATION_STATUS,
                ),
                array('%d', '%s')
            );
        }

        if ($delete) {
            Aisle_Album_Media::delete($id);
        }
        if ($path !== '') {
            // Every file made from the upload starts with its random name.
            $names = is_dir(dirname($path)) ? scandir(dirname($path)) : array();
            foreach ($names as $name) {
                if (strpos($name, pathinfo($path, PATHINFO_FILENAME)) === 0) {
                    wp_delete_file(dirname($path) . '/' . $name);
                }
            }
        }
    }

    /**
     * Recognise MP4 and MOV files that PHP cannot name, by the label of their first part.
     */
    private function is_quicktime($path) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The first bytes of a local file.
        $start = (string) file_get_contents($path, false, null, 4, 4);
        return in_array($start, array('ftyp', 'free', 'skip', 'wide', 'mdat', 'moov'), true);
    }

    /**
     * Ignore a video's cover picture. WordPress would save it as a separate, public
     * attachment, which nobody has approved.
     */
    public function drop_cover($metadata) {
        if (is_array($metadata)) {
            unset($metadata['image']);
        }
        return $metadata;
    }

    /**
     * Name stored files unpredictably, so that the address of an unapproved
     * upload cannot be guessed.
     */
    public function random_filename($dir, $name, $ext) {
        do {
            $filename = Aisle_Album_Media::get_random_name() . strtolower($ext);
        } while (file_exists($dir . '/' . $filename));

        $reservation_id   = is_array($this->unfinished) ? (int) ($this->unfinished['reservation_id'] ?? 0) : 0;
        $this->unfinished = array(
            'path'           => $dir . '/' . $filename,
            'site'           => get_current_blog_id(),
            'id'             => 0,
            'reservation_id' => $reservation_id,
        );
        return $filename;
    }

    /**
     * Count this request against the limits for the visitor's connection.
     *
     * The form sends one file per request, and all guests at a venue may share one
     * connection, so the defaults are generous. Tune them with the
     * 'aisle_album_upload_rate_limit' (per minute), '..._upload_rate_limit_hourly'
     * and '..._upload_rate_limit_daily' filters; 0 turns a limit off.
     *
     * @return bool Whether the request may continue.
     */
    private function check_rate_limit() {
        $limits = array(
            array((int) apply_filters('aisle_album_upload_rate_limit', 200), MINUTE_IN_SECONDS),
            array((int) apply_filters('aisle_album_upload_rate_limit_hourly', 3000), HOUR_IN_SECONDS),
            array((int) apply_filters('aisle_album_upload_rate_limit_daily', 10000), DAY_IN_SECONDS),
        );
        foreach ($limits as $limit) {
            if ($limit[0] > 0 && !$this->count_event('upload', $limit[0], $limit[1])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Count something the visitor's connection did, unless it has reached the limit.
     *
     * @return bool Whether it is still within the limit.
     */
    private function count_event($event, $limit, $period, $add = true) {
        // Proxy headers are spoofable, so only the connecting address counts.
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }

        // Bucket by time so the count resets even while requests keep arriving.
        $key   = 'aisle_album_' . $event . '_' . $period . '_' . wp_hash($ip . '|' . (int) floor(time() / $period));
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return false;
        }
        if ($add) {
            set_transient($key, $count + 1, $period - time() % $period);
        }
        return true;
    }

    /**
     * Tidy an access code, so that what the owner set and what a guest types compare equal.
     */
    public static function normalize_code($code) {
        return is_string($code) ? sanitize_text_field($code) : '';
    }

    /**
     * Check the event access code, if the site owner requires one.
     *
     * @return string What to tell the guest, or '' if the upload may continue.
     */
    private function check_access_code($code, $settings) {
        if (empty($settings['access_code_enabled'])) {
            return '';
        }
        if (empty($settings['access_code_hash'])) {
            return __('Uploads are closed because no event access code has been set. Please contact the site owner.', 'aisle-album');
        }
        if ($code === '') {
            return __('Please enter the event access code.', 'aisle-album');
        }

        // Bound guessing, without locking out a venue where a few guests mistype.
        $attempts = array('code', 50, 10 * MINUTE_IN_SECONDS);
        if (!$this->count_event($attempts[0], $attempts[1], $attempts[2], false)) {
            return __('Too many wrong access codes were entered. Please wait ten minutes and try again.', 'aisle-album');
        }
        if (!wp_check_password($code, $settings['access_code_hash'])) {
            $this->count_event($attempts[0], $attempts[1], $attempts[2]);
            return __('That event access code is not correct.', 'aisle-album');
        }
        return '';
    }

    /**
     * Atomically check quotas and reserve a row before slow media processing.
     *
     * @return int|WP_Error The reserved row ID, or what went wrong.
     */
    private function reserve_quota_slot($uploader_name, $name, $kind, $settings) {
        global $wpdb;

        $lock = $this->acquire_quota_lock();
        if (!$lock) {
            return new WP_Error(
                'quota_busy',
                __('Too many uploads are being processed right now. Please try again in a moment.', 'aisle-album')
            );
        }

        try {
            $this->cleanup_stale_reservations();

            $full = $this->check_quota($uploader_name, $settings);
            if ($full) {
                return new WP_Error('quota', $full, 'stop');
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
            $inserted = $wpdb->insert(
                $wpdb->prefix . 'aisle_album_uploads',
                array(
                    'image_id'      => 0,
                    'uploader_name' => $uploader_name,
                    'filename'      => mb_substr($name, 0, 255),
                    'file_type'     => $kind,
                    'status'        => self::RESERVATION_STATUS,
                    'date_uploaded' => current_time('mysql'),
                ),
                array('%d', '%s', '%s', '%s', '%s', '%s')
            );
            $reservation_id = $inserted ? (int) $wpdb->insert_id : 0;
            if (!$reservation_id) {
                return new WP_Error('save', $this->get_save_error($name));
            }

            return $reservation_id;
        } finally {
            $this->release_quota_lock($lock);
        }
    }

    /**
     * Acquire a site-scoped lock around quota checks and slot reservations.
     *
     * Uses MySQL advisory locks when available, falling back to a local file lock
     * on database engines that do not implement GET_LOCK().
     *
     * @return array|null Lock descriptor on success, or null if the lock could not be acquired.
     */
    private function acquire_quota_lock() {
        global $wpdb;

        $db_name   = defined('DB_NAME') ? DB_NAME : '';
        $lock_name = 'aisle_album_quota_' . md5($db_name . '|' . $wpdb->prefix);
        $timeout   = max(1, (int) apply_filters('aisle_album_quota_lock_timeout', self::QUOTA_LOCK_TIMEOUT));

        $show             = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not a data query.
        $result           = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, $timeout));
        $last_error       = $wpdb->last_error;
        $wpdb->suppress_errors($show);

        if ($result === '1' || $result === 1) {
            return array('type' => 'db', 'name' => $lock_name);
        }
        if ($result === '0' || $result === 0) {
            return null;
        }
        if ($last_error !== '') {
            return $this->acquire_file_quota_lock($lock_name, $timeout);
        }
        return null;
    }

    /**
     * Fallback file lock for environments where MySQL GET_LOCK() is unavailable.
     *
     * @return array|null Lock descriptor on success, or null on timeout/error.
     */
    private function acquire_file_quota_lock($lock_name, $timeout) {
        $dir = function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir();
        $path = rtrim($dir, '/\\') . '/' . $lock_name . '.lock';

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Advisory file lock when DB locks are unavailable.
        $handle = @fopen($path, 'c');
        if (!$handle) {
            return null;
        }

        $deadline = microtime(true) + $timeout;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return array('type' => 'file', 'handle' => $handle);
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases handle on lock timeout.
        fclose($handle);
        return null;
    }

    /**
     * Release the lock previously returned by acquire_quota_lock().
     */
    private function release_quota_lock($lock) {
        if (!is_array($lock) || empty($lock['type'])) {
            return;
        }

        if ($lock['type'] === 'db') {
            global $wpdb;
            $show = $wpdb->suppress_errors(true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock release.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock['name']));
            $wpdb->suppress_errors($show);
            return;
        }

        if ($lock['type'] === 'file' && !empty($lock['handle']) && is_resource($lock['handle'])) {
            flock($lock['handle'], LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases fallback file lock.
            fclose($lock['handle']);
        }
    }

    /**
     * Remove abandoned reservation rows left behind if a worker crashed before
     * discard_unfinished() could run.
     */
    private function cleanup_stale_reservations() {
        global $wpdb;

        $ttl = max(60, (int) apply_filters('aisle_album_quota_reservation_ttl', self::RESERVATION_TTL));
        $now = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', current_time('mysql'), new DateTimeZone('UTC'));
        if (!$now) {
            return;
        }
        $cutoff = $now->modify('-' . $ttl . ' seconds')->format('Y-m-d H:i:s');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}aisle_album_uploads WHERE status = %s AND date_uploaded < %s",
            self::RESERVATION_STATUS,
            $cutoff
        ));
    }

    /**
     * Check the limits on stored files: per uploader name, and for the whole site.
     *
     * @return string What to tell the guest, or '' if there is room.
     */
    private function check_quota($uploader_name, $settings) {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the counts must be current.
        $by_name = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}aisle_album_uploads WHERE uploader_name = %s",
            $uploader_name
        ));
        if ($by_name >= $this->get_max_files($settings)) {
            return __('The upload limit for this name has been reached. Please contact the site owner.', 'aisle-album');
        }

        $site_limit = absint($settings['global_max_uploads'] ?? 0);
        if ($site_limit && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aisle_album_uploads") >= $site_limit) {
            return __('This site has reached its upload limit. Please contact the site owner.', 'aisle-album');
        }
        // phpcs:enable
        return '';
    }

    /**
     * Email the site owner that media is awaiting review.
     *
     * At most one email per 15 minutes by default, so a guest uploading many
     * files, or abuse of the endpoint, cannot flood the inbox. Return an empty
     * 'aisle_album_notification_recipient' to turn it off.
     */
    private function maybe_send_upload_notification($settings) {
        $to = !empty($settings['notification_email']) ? sanitize_email($settings['notification_email']) : get_option('admin_email');
        $to = apply_filters('aisle_album_notification_recipient', $to);
        if (empty($to) || !is_email($to)) {
            return;
        }

        $window = (int) apply_filters('aisle_album_notification_throttle', 15 * MINUTE_IN_SECONDS);
        if ($window > 0) {
            if (get_transient('aisle_album_notified')) {
                return;
            }
            set_transient('aisle_album_notified', 1, $window);
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the count must be current.
        $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aisle_album_uploads WHERE status = 'pending'");

        /* translators: %s: site name */
        $subject = sprintf(__('[%s] New wedding media awaiting review', 'aisle-album'), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
        $message = sprintf(
            /* translators: 1: number of items awaiting review, 2: admin moderation URL */
            __("New wedding media has been uploaded and is waiting for your approval.\n\nItems currently awaiting review: %1\$d\n\nReview them here:\n%2\$s", 'aisle-album'),
            $pending,
            admin_url('admin.php?page=aisle-album')
        );

        wp_mail(
            $to,
            apply_filters('aisle_album_notification_subject', $subject),
            apply_filters('aisle_album_notification_message', $message, $pending)
        );
    }

    private function get_photo_error($name) {
        return sprintf(
            /* translators: %s: file name */
            __('%s: this photo could not be processed. Please try saving it as a JPEG.', 'aisle-album'),
            $name
        );
    }

    private function get_save_error($name) {
        return sprintf(
            /* translators: %s: file name */
            __('%s: the file could not be saved. Please try again.', 'aisle-album'),
            $name
        );
    }

    private function get_upload_error_message($error_code) {
        switch ($error_code) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return __('this file is larger than the server accepts.', 'aisle-album');
            case UPLOAD_ERR_PARTIAL:
                return __('the upload was interrupted. Please try again.', 'aisle-album');
            case UPLOAD_ERR_NO_FILE:
                return __('no file was received.', 'aisle-album');
            default:
                return __('the server could not store this file. Please contact the site owner.', 'aisle-album');
        }
    }

    private function get_settings() {
        $settings = get_option('aisle_album_settings', array());
        return is_array($settings) ? $settings : array();
    }

    private function get_max_files($settings) {
        return max(1, absint($settings['max_files'] ?? 200));
    }

    /**
     * Largest accepted file in bytes: the setting, or the server's own limit if lower.
     */
    private function get_max_file_size($settings, $kind) {
        $megabytes = $kind === 'video' ? ($settings['video_max_size'] ?? 500) : ($settings['max_file_size'] ?? 200);
        return (int) min(max(1, absint($megabytes)) * MB_IN_BYTES, wp_max_upload_size());
    }

    /**
     * Extensions guests may upload. HEIC and HEIF are only offered when WordPress
     * can convert them to JPEG, because most browsers cannot display them. When they
     * are not offered, iPhones convert photos to JPEG themselves.
     */
    private function get_allowed_extensions($settings) {
        $extensions = !empty($settings['allowed_types']) && is_array($settings['allowed_types'])
            ? $settings['allowed_types']
            : array('jpg', 'jpeg', 'png');
        $extensions = array_values(array_intersect($extensions, array_keys(self::MIME_TYPES)));

        return Aisle_Album_Media::can_convert_heic() ? $extensions : array_values(array_diff($extensions, array('heic', 'heif')));
    }

    /**
     * Add 'px' to a bare number and leave values that carry a unit untouched.
     */
    private function add_css_unit($value) {
        $value = trim((string) $value);
        return is_numeric($value) ? $value . 'px' : $value;
    }

    /**
     * Build the file input's accept attribute. Extensions are listed as well as
     * types because some systems have no type registered for HEIC or MKV.
     */
    private function get_accept_attribute($extensions) {
        $accept = array();
        foreach ($extensions as $ext) {
            $accept[] = self::MIME_TYPES[$ext];
            $accept[] = '.' . $ext;
        }
        return implode(',', array_unique($accept));
    }
}

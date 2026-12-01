<?php
/**
 * The uploader block functionality
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPU_Uploader {
    /**
     * Register the uploader block
     */
    public function register_block() {
        register_block_type(WPU_PLUGIN_DIR . 'blocks/uploader', array(
            'render_callback' => array($this, 'render_block')
        ));
    }

    /**
     * Enqueue scripts and styles
     */
    public function enqueue_scripts() {
        // Only enqueue on frontend pages that might have the uploader block
        if (is_admin()) {
            return;
        }

        wp_enqueue_style('dashicons');
        wp_enqueue_style('wpu-styles', WPU_PLUGIN_URL . 'assets/css/styles.css', array(), WPU_VERSION);
        wp_enqueue_script('wpu-scripts', WPU_PLUGIN_URL . 'assets/js/scripts.js', array('jquery'), WPU_VERSION, true);
        
        $settings = get_option('wpu_settings', array());
        wp_localize_script('wpu-scripts', 'wpu_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpu_upload_nonce'),
            'access_code_required' => !empty($settings['access_code_enabled']),
            'max_photo_mb' => isset($settings['max_file_size']) ? absint($settings['max_file_size']) : 50,
            'max_video_mb' => isset($settings['video_max_size']) ? absint($settings['video_max_size']) : 200,
        ));
    }

    /**
     * Server-side render callback for the block
     */
    public function render_block($attributes, $content) {
        // Get settings
        $settings = get_option('wpu_settings', array());
        
        $declarations = array();
        if (!empty($attributes['backgroundColor'])) {
            $color = $this->sanitize_css_color($attributes['backgroundColor']);
            if ('' !== $color) {
                $declarations[] = 'background-color: ' . $color;
            }
        }
        if (!empty($attributes['textColor'])) {
            $color = $this->sanitize_css_color($attributes['textColor']);
            if ('' !== $color) {
                $declarations[] = 'color: ' . $color;
            }
        }
        if (!empty($attributes['fontSize'])) {
            $font_size = $this->add_css_unit($attributes['fontSize']);
            if ('' !== $font_size) {
                $declarations[] = 'font-size: ' . $font_size;
            }
        }
        if (!empty($attributes['padding']) && is_array($attributes['padding'])) {
            $padding = $attributes['padding'];
            $top = $this->add_css_unit(isset($padding['top']) ? $padding['top'] : '');
            $right = $this->add_css_unit(isset($padding['right']) ? $padding['right'] : '');
            $bottom = $this->add_css_unit(isset($padding['bottom']) ? $padding['bottom'] : '');
            $left = $this->add_css_unit(isset($padding['left']) ? $padding['left'] : '');
            if ('' !== $top && '' !== $right && '' !== $bottom && '' !== $left) {
                $declarations[] = 'padding: ' . $top . ' ' . $right . ' ' . $bottom . ' ' . $left;
            }
        }
        if (!empty($attributes['borderRadius'])) {
            $radius = $this->add_css_unit($attributes['borderRadius']);
            if ('' !== $radius) {
                $declarations[] = 'border-radius: ' . $radius;
            }
        }
        $style_value = implode('; ', $declarations);

        // Start output buffering
        ob_start();
        ?>
        <div class="wedding-photo-uploader"<?php echo '' !== $style_value ? ' style="' . esc_attr($style_value) . '"' : ''; ?>>
            <h2 class="wedding-photo-uploader-title"><?php echo esc_html($attributes['title'] ?? __('Share Your Wedding Media', 'wedding-photo-uploader')); ?></h2>
            <p class="wedding-photo-uploader-description"><?php echo esc_html($attributes['description'] ?? __('Please upload your wedding photos and videos here. They will be reviewed before being added to the gallery.', 'wedding-photo-uploader')); ?></p>
            
            <form id="wedding-photo-form" class="wpu-form" enctype="multipart/form-data">
                <noscript>
                    <p class="wpu-noscript"><?php esc_html_e('JavaScript is required to upload files. Please enable it in your browser and reload the page.', 'wedding-photo-uploader'); ?></p>
                </noscript>
                <div class="form-group">
                    <label for="uploader_name"><?php esc_html_e('Your Name *', 'wedding-photo-uploader'); ?></label>
                    <input type="text" id="uploader_name" name="uploader_name" required autocomplete="name">
                </div>

                <?php if (!empty($settings['access_code_enabled'])) : ?>
                <div class="form-group">
                    <label for="wpu_event_code"><?php esc_html_e('Event Access Code *', 'wedding-photo-uploader'); ?></label>
                    <input type="password" id="wpu_event_code" name="wpu_event_code" required autocomplete="off">
                </div>
                <?php endif; ?>

                <div class="wpu-hp-field" aria-hidden="true" style="position:absolute;left:-9999px;height:0;overflow:hidden;">
                    <label for="wpu_website"><?php esc_html_e('Website', 'wedding-photo-uploader'); ?></label>
                    <input type="text" id="wpu_website" name="wpu_website" value="" tabindex="-1" autocomplete="off">
                </div>
                
                <div class="form-group">
                    <label for="photo_upload"><?php esc_html_e('Select Photos & Videos *', 'wedding-photo-uploader'); ?></label>
                    <div class="drag-drop-area">
                        <div class="drag-drop-message">
                            <i class="dashicons dashicons-upload" aria-hidden="true"></i>
                            <p><?php esc_html_e('Drag & drop photos and videos here or click to select', 'wedding-photo-uploader'); ?></p>
                            <p class="small"><?php 
                                $accepted_formats = $settings['allowed_types'] ?? array('jpg', 'jpeg', 'png');
                                $photo_size = $settings['max_file_size'] ?? 50;
                                $video_size = $settings['video_max_size'] ?? 200;
                                printf(
                                    /* translators: 1: file extensions, 2: photo size in MB, 3: video size in MB, 4: maximum file count */
                                    esc_html__('Accepted formats: %1$s (Photos: max %2$dMB, Videos: max %3$dMB, %4$d files max)', 'wedding-photo-uploader'),
                                    esc_html(implode(', ', (array) $accepted_formats)),
                                    absint($photo_size),
                                    absint($video_size),
                                    absint($settings['max_files'] ?? 200)
                                );
                            ?></p>
                        </div>
                        <input type="file" id="photo_upload" name="photo_upload[]" multiple 
                               accept="<?php echo esc_attr($this->get_accept_attribute($settings)); ?>" required>
                    </div>
                </div>
                
                <?php wp_nonce_field('wpu_upload_nonce', 'wpu_nonce'); ?>
                
                <div class="form-group">
                    <button type="submit" id="submit-photos" class="wpu-submit-button">
                        <?php echo esc_html($attributes['submitButtonText'] ?? __('Upload Files', 'wedding-photo-uploader')); ?>
                    </button>
                </div>
                
                <div id="upload-messages" class="wpu-status-message" role="status" aria-live="polite"></div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Handle photo upload
     */
    public function handle_upload() {
        // Start output buffering to prevent any accidental output
        ob_start();
        
        try {
            // Clear any previous output that might interfere with JSON
            if (ob_get_length()) {
                ob_clean();
            }
            
            // Verify nonce
            if (!isset($_POST['wpu_nonce']) || !wp_verify_nonce(sanitize_key($_POST['wpu_nonce']), 'wpu_upload_nonce')) {
                throw new Exception('Security check failed. Please try again.');
            }

            // Honeypot — bots only.
            if (!empty($_POST['wpu_website'])) {
                throw new Exception('Unable to process upload.');
            }

            // This endpoint is reachable by anonymous visitors (wp_ajax_nopriv).
            // Throttle per client to prevent resource-exhaustion abuse.
            $this->enforce_rate_limit();

            // Validate required fields
            if (empty($_POST['uploader_name'])) {
                throw new Exception('Please provide your name.');
            }

            $settings_early = get_option('wpu_settings', array());
            $event_code     = isset($_POST['wpu_event_code']) ? sanitize_text_field(wp_unslash($_POST['wpu_event_code'])) : '';
            if (!wpu_verify_event_access_code($event_code)) {
                if (!empty($settings_early['access_code_enabled']) && empty($settings_early['access_code_hash'])) {
                    throw new Exception('Guest uploads are unavailable because the event access code is not configured. Please contact the site owner.');
                }
                throw new Exception('Invalid event access code.');
            }

            // Check if files were uploaded
            if (empty($_FILES['photo_upload'])) {
                throw new Exception('Please select at least one file to upload.');
            }

            $uploader_name    = sanitize_text_field(wp_unslash($_POST['uploader_name']));
            $uploader_ip_hash = wpu_hash_client_ip(wpu_get_client_ip());
            $uploaded_files = array();
            $errors = array();

            // Get plugin settings with error handling
            $settings = get_option('wpu_settings', array());
            if (!is_array($settings)) {
                $settings = array();
            }

            // Handle both single file and multiple file uploads
            $files_to_process = array();
            
            if (is_array($_FILES['photo_upload']['name'])) {
                // Multiple files upload (legacy support)
                $file_count = count($_FILES['photo_upload']['name']);
                for ($i = 0; $i < $file_count; $i++) {
                    $files_to_process[] = array(
                        'name' => $_FILES['photo_upload']['name'][$i],
                        'type' => $_FILES['photo_upload']['type'][$i],
                        'tmp_name' => $_FILES['photo_upload']['tmp_name'][$i],
                        'error' => $_FILES['photo_upload']['error'][$i],
                        'size' => $_FILES['photo_upload']['size'][$i]
                    );
                }
            } else {
                // Single file upload (new approach)
                $files_to_process[] = array(
                    'name' => $_FILES['photo_upload']['name'],
                    'type' => $_FILES['photo_upload']['type'],
                    'tmp_name' => $_FILES['photo_upload']['tmp_name'],
                    'error' => $_FILES['photo_upload']['error'],
                    'size' => $_FILES['photo_upload']['size']
                );
            }

            // Cap the number of files accepted per request. The front-end uploads
            // one file per request, so this only bounds abusive bulk requests.
            $max_per_request = (int) apply_filters('wpu_max_files_per_request', 25);
            $batch_count = count($files_to_process);
            if ($batch_count > $max_per_request) {
                throw new Exception(sprintf('Too many files in one request. Please upload at most %d at a time.', $max_per_request));
            }

            if (function_exists('wpu_check_uploader_limit') && !wpu_check_uploader_limit($uploader_name, $uploader_ip_hash, $batch_count)) {
                throw new Exception('Upload limit reached. Please contact the site owner.');
            }

            WPU_Security::$guest_upload_in_progress = true;

            // Process each file
            foreach ($files_to_process as $file_data) {
                if ($file_data['error'] !== UPLOAD_ERR_OK) {
                    $errors[] = sprintf(
                        'Error uploading "%s": %s',
                        $file_data['name'],
                        $this->get_upload_error_message($file_data['error'])
                    );
                    continue;
                }

                $file = array(
                    'name' => sanitize_file_name($file_data['name']),
                    'type' => sanitize_mime_type($file_data['type']),
                    'tmp_name' => $file_data['tmp_name'],
                    'error' => $file_data['error'],
                    'size' => intval($file_data['size'])
                );

                $plugin_mimes = WPU_Security::get_plugin_mimes();
                $checked      = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $plugin_mimes);
                if (empty($checked['ext']) || empty($checked['type'])) {
                    $errors[] = sprintf('File "%s" is not a valid file format. Allowed formats: %s', $file['name'], implode(', ', $this->get_allowed_extensions($settings)));
                    continue;
                }

                $verified_mime = $checked['type'];
                $file_type     = WPU_Security::classify_file_type($verified_mime);

                // Validate file size using settings (different limits for photos vs videos)
                $max_file_size = $this->get_max_file_size($settings, $file_type);
                if ($file['size'] > $max_file_size) {
                    $max_size_mb = $max_file_size / (1024 * 1024);
                    $errors[] = sprintf('File "%s" is too large. Maximum size for %ss is %dMB.', $file['name'], $file_type, $max_size_mb);
                    continue;
                }

                $allowed_types = array_values(array_unique($plugin_mimes));
                if (!in_array($verified_mime, $allowed_types, true)) {
                    $errors[] = sprintf('File "%s" is not a valid file format.', $file['name']);
                    continue;
                }

                // Upload file with error handling
                $upload = wp_handle_upload($file, array(
                    'test_form' => false,
                    'mimes'     => $plugin_mimes,
                ));

                if (isset($upload['error'])) {
                    $errors[] = sprintf('Error uploading "%s": %s', $file['name'], $upload['error']);
                    continue;
                }

                if (!isset($upload['file']) || !isset($upload['url'])) {
                    $errors[] = sprintf('Error uploading "%s": Invalid upload response.', $file['name']);
                    continue;
                }

                $final_mime = !empty($upload['type']) ? $upload['type'] : $verified_mime;
                WPU_Security::strip_image_metadata($upload['file'], $final_mime);

                // Create attachment (private until approved)
                $attachment = array(
                    'post_mime_type' => $final_mime,
                    'post_title' => preg_replace('/\.[^.]+$/', '', $file['name']),
                    'post_content' => '',
                    'post_status' => 'private',
                );

                $attach_id = wp_insert_attachment($attachment, $upload['file']);

                if (is_wp_error($attach_id)) {
                    $errors[] = sprintf('Error creating attachment for "%s": %s', $file['name'], $attach_id->get_error_message());
                    continue;
                }

                if (!$attach_id || $attach_id < 1) {
                    $errors[] = sprintf('Error creating attachment for "%s": Invalid attachment ID.', $file['name']);
                    continue;
                }

                WPU_Security::mark_guest_attachment_pending($attach_id);

                // Generate metadata and thumbnails
                if (file_exists(ABSPATH . 'wp-admin/includes/image.php')) {
                    require_once(ABSPATH . 'wp-admin/includes/image.php');
                    $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
                    wp_update_attachment_metadata($attach_id, $attach_data);
                }

                // Save to custom table with error handling
                global $wpdb;
                $table_name = $wpdb->prefix . 'wedding_photos';
                
                // Verify table exists
                // Note: Table names cannot be parameterized in prepared statements
                $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table_name));
                if ($table_exists != $table_name) {
                    $errors[] = sprintf('Database table missing. Please deactivate and reactivate the plugin.');
                    wp_delete_attachment($attach_id, true);
                    continue;
                }
                
                $result = $wpdb->insert(
                    $table_name,
                    array(
                        'image_id' => $attach_id,
                        'uploader_name' => $uploader_name,
                        'uploader_ip' => $uploader_ip_hash,
                        'filename' => basename($upload['file']),
                        'file_type' => $file_type,
                        'status' => 'pending',
                        'date_uploaded' => current_time('mysql')
                    ),
                    array('%d', '%s', '%s', '%s', '%s', '%s', '%s')
                );

                if ($result === false) {
                    $wpdb_error = $wpdb->last_error ? $wpdb->last_error : 'Unknown database error';
                    error_log('Wedding Photo Uploader - Database Error: ' . $wpdb_error);
                    $errors[] = sprintf('Error saving "%s" to database. Please try again.', $file['name']);
                    wp_delete_attachment($attach_id, true);
                    continue;
                }

                $uploaded_files[] = $file['name'];
            }

            WPU_Security::$guest_upload_in_progress = false;

            if (!empty($errors)) {
                throw new Exception(implode('<br>', $errors));
            }

            if (empty($uploaded_files)) {
                throw new Exception('No files were uploaded successfully.');
            }

            // Let the site admin know new media is awaiting moderation. Best-effort
            // and debounced; a mail failure must never fail the upload response.
            try {
                $this->maybe_send_upload_notification();
            } catch (Throwable $mail_error) {
                // ignore — notification is non-critical
            }

            // Clear output buffer before sending JSON
            ob_clean();

            // Return success message
            $success_message = sprintf(
                'Successfully uploaded %d file(s). They will be reviewed by an administrator.',
                count($uploaded_files)
            );

            wp_send_json_success($success_message);

        } catch (Exception $e) {
            WPU_Security::$guest_upload_in_progress = false;
            // Clear output buffer before sending error JSON
            ob_clean();
            
            // Log the error for debugging
            error_log('Wedding Photo Uploader - Upload Error: ' . $e->getMessage());
            
            wp_send_json_error($e->getMessage());
        } catch (Throwable $e) {
            WPU_Security::$guest_upload_in_progress = false;
            // Catch any other PHP errors
            ob_clean();
            
            // Log the error for debugging
            error_log('Wedding Photo Uploader - Fatal Error: ' . $e->getMessage());
            
            wp_send_json_error('A system error occurred. Please try again.');
        }
        
        // Cleanup output buffer
        if (ob_get_level()) {
            ob_end_clean();
        }
    }

    /**
     * Per-IP rate limit for the anonymous upload endpoint.
     *
     * Uses a short rolling window stored in a transient. The default ceiling is
     * generous enough for a wedding's worth of guests sharing one connection,
     * while still bounding automated flooding. Tune via the 'wpu_upload_rate_limit'
     * filter (max requests per minute per IP).
     *
     * @throws Exception when the limit is exceeded.
     */
    private function enforce_rate_limit() {
        $ip = $this->get_client_ip();
        if (empty($ip)) {
            return; // Cannot identify the client; skip rather than block everyone.
        }

        $max_per_minute = (int) apply_filters('wpu_upload_rate_limit', 30);
        if ($max_per_minute < 1) {
            return; // Rate limiting disabled via filter.
        }

        $ip_key = wpu_hash_client_ip($ip);
        $bucket = (int) floor(time() / MINUTE_IN_SECONDS);
        $key    = 'wpu_u_rl_' . substr($ip_key, 0, 32) . '_' . $bucket;
        $count  = (int) get_transient($key);

        if ($count >= $max_per_minute) {
            throw new Exception('Too many uploads from your connection. Please wait a moment and try again.');
        }

        set_transient($key, $count + 1, 2 * MINUTE_IN_SECONDS);

        $max_per_hour = (int) apply_filters('wpu_upload_rate_limit_hourly', 120, $ip);
        if ($max_per_hour > 0) {
            $hour_bucket = (int) floor(time() / HOUR_IN_SECONDS);
            $hour_key    = 'wpu_u_rl_h_' . substr($ip_key, 0, 32) . '_' . $hour_bucket;
            $hour_count  = (int) get_transient($hour_key);
            if ($hour_count >= $max_per_hour) {
                throw new Exception('Upload limit reached for your connection. Please try again later.');
            }
            set_transient($hour_key, $hour_count + 1, 2 * HOUR_IN_SECONDS);
        }

        $max_per_day = (int) apply_filters('wpu_upload_rate_limit_daily', 400, $ip);
        if ($max_per_day > 0) {
            $day_bucket = gmdate('Ymd');
            $day_key    = 'wpu_u_rl_d_' . substr($ip_key, 0, 32) . '_' . $day_bucket;
            $day_count  = (int) get_transient($day_key);
            if ($day_count >= $max_per_day) {
                throw new Exception('Daily upload limit reached. Please try again tomorrow.');
            }
            set_transient($day_key, $day_count + 1, DAY_IN_SECONDS + HOUR_IN_SECONDS);
        }
    }

    /**
     * Best-effort client IP for rate limiting. Validates the address and does
     * not trust proxy headers (which are spoofable).
     *
     * @return string Validated IP address, or '' if unavailable.
     */
    private function get_client_ip() {
        return wpu_get_client_ip();
    }

    /**
     * Send the site admin a (debounced) notification that new media has been
     * uploaded and is awaiting moderation. The upload form does not collect guest
     * emails, so the recipient is the configured notification_email (falling back
     * to the site admin email). A short global throttle keeps a burst of
     * single-file uploads — or abuse of the public endpoint — from flooding the
     * inbox. Disable by returning an empty recipient via 'wpu_notification_recipient'.
     */
    private function maybe_send_upload_notification() {
        $settings = get_option('wpu_settings', array());
        $to = (is_array($settings) && !empty($settings['notification_email']))
            ? sanitize_email($settings['notification_email'])
            : get_option('admin_email');
        $to = apply_filters('wpu_notification_recipient', $to);
        if (empty($to) || !is_email($to)) {
            return;
        }

        // Global debounce: many uploads in a short span send at most one email.
        $window = (int) apply_filters('wpu_notification_throttle', 15 * MINUTE_IN_SECONDS);
        if ($window > 0) {
            if (get_transient('wpu_upload_notified')) {
                return;
            }
            set_transient('wpu_upload_notified', 1, $window);
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'wedding_photos';
        $pending = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE status = %s",
            'pending'
        ));

        $site_name    = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $moderate_url = admin_url('admin.php?page=wedding-photo-uploader');

        /* translators: %s: site name */
        $subject = sprintf(__('[%s] New wedding media awaiting review', 'wedding-photo-uploader'), $site_name);
        /* translators: 1: number of items awaiting review, 2: admin moderation URL */
        $message = sprintf(
            __("New wedding media has been uploaded and is waiting for your approval.\n\nItems currently awaiting review: %1\$d\n\nReview them here:\n%2\$s", 'wedding-photo-uploader'),
            $pending,
            $moderate_url
        );

        wp_mail(
            $to,
            apply_filters('wpu_notification_subject', $subject),
            apply_filters('wpu_notification_message', $message, $pending)
        );
    }

    /**
     * Get upload error message
     */
    private function get_upload_error_message($error_code) {
        switch ($error_code) {
            case UPLOAD_ERR_INI_SIZE:
                return 'The uploaded file exceeds the upload_max_filesize directive in php.ini.';
            case UPLOAD_ERR_FORM_SIZE:
                return 'The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form.';
            case UPLOAD_ERR_PARTIAL:
                return 'The uploaded file was only partially uploaded.';
            case UPLOAD_ERR_NO_FILE:
                return 'No file was uploaded.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'Missing a temporary folder.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Failed to write file to disk.';
            case UPLOAD_ERR_EXTENSION:
                return 'A PHP extension stopped the file upload.';
            default:
                return 'Unknown upload error.';
        }
    }
    
    /**
     * Determine file type based on MIME type
     */
    private function get_file_type($mime_type) {
        $photo_types = array('image/jpeg', 'image/png', 'image/heif', 'image/heic', 'image/gif', 'image/webp');
        $video_types = array('video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska', 'video/webm');
        
        if (in_array($mime_type, $photo_types)) {
            return 'photo';
        } elseif (in_array($mime_type, $video_types)) {
            return 'video';
        }
        
        return 'photo'; // default fallback
    }
    
    /**
     * Get maximum file size based on file type
     */
    private function get_max_file_size($settings, $file_type) {
        if ($file_type === 'video') {
            $max_size = isset($settings['video_max_size']) ? $settings['video_max_size'] : 200;
        } else {
            $max_size = isset($settings['max_file_size']) ? $settings['max_file_size'] : 50;
        }
        
        return $max_size * 1024 * 1024; // Convert MB to bytes
    }
    
    /**
     * Get allowed MIME types based on settings
     */
    private function get_allowed_mime_types($settings) {
        $mime_types = array();
        
        // Get allowed types from settings
        $allowed_types = isset($settings['allowed_types']) ? $settings['allowed_types'] : array('jpg', 'jpeg', 'png');
        
        // Map extensions to MIME types
        $extension_to_mime = array(
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'heif' => 'image/heif',
            'heic' => 'image/heic',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            'mkv' => 'video/x-matroska',
            'webm' => 'video/webm'
        );
        
        foreach ($allowed_types as $ext) {
            if (isset($extension_to_mime[$ext])) {
                $mime_types[] = $extension_to_mime[$ext];
            }
        }
        
        return $mime_types;
    }
    
    /**
     * Get allowed extensions based on settings
     */
    private function get_allowed_extensions($settings) {
        return isset($settings['allowed_types']) ? $settings['allowed_types'] : array('jpg', 'jpeg', 'png');
    }
    
    /**
     * Accept only a number plus px, em, rem, or %. Bare numbers get px.
     *
     * @param mixed $value Raw length.
     * @return string Safe CSS length, or an empty string.
     */
    private function add_css_unit($value) {
        $value = strtolower(trim((string) $value));
        if (!preg_match('/^([0-9]*\.?[0-9]+)(px|em|rem|%)?$/', $value, $matches)) {
            return '';
        }
        $unit = (isset($matches[2]) && '' !== $matches[2]) ? $matches[2] : 'px';
        return $matches[1] . $unit;
    }

    /**
     * Accept hex and rgb/rgba colors only.
     *
     * @param mixed $value Raw color.
     * @return string Safe CSS color, or an empty string.
     */
    private function sanitize_css_color($value) {
        $value = trim((string) $value);
        if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value)) {
            return $value;
        }
        if (preg_match('/^rgba?\(\s*(?:[01]?\d?\d|2[0-4]\d|25[0-5])\s*,\s*(?:[01]?\d?\d|2[0-4]\d|25[0-5])\s*,\s*(?:[01]?\d?\d|2[0-4]\d|25[0-5])(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)$/', $value)) {
            return $value;
        }
        return '';
    }

    /**
     * Generate accept attribute for file input
     */
    private function get_accept_attribute($settings) {
        $allowed_types = $this->get_allowed_extensions($settings);
        $accept_values = array();
        
        // Map extensions to accept attribute values
        $extension_to_accept = array(
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'heif' => 'image/heif',
            'heic' => 'image/heic',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            'mkv' => 'video/x-matroska',
            'webm' => 'video/webm'
        );
        
        foreach ($allowed_types as $ext) {
            if (isset($extension_to_accept[$ext])) {
                $accept_values[] = $extension_to_accept[$ext];
            }
        }
        
        return implode(',', $accept_values);
    }
} 
<?php
/**
 * The admin screens: moderation and settings.
 *
 * @since      1.0.0
 * @package    Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

class Wedding_Photo_Uploader_Admin {
    const PAGE          = 'wedding-photo-uploader';
    const SETTINGS_PAGE = 'wedding-photo-uploader-settings';

    /**
     * Hook suffixes of the plugin's admin screens.
     *
     * @var string[]
     */
    private $screens = array();

    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'handle_single_action'));
        add_action('admin_init', array($this, 'handle_bulk_action'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_init', array($this, 'suggest_privacy_policy'));
        add_action('delete_attachment', array($this, 'forget_attachment'));
        add_action('wp_ajax_wedding_photo_uploader_preview', array($this, 'send_preview'));
        add_filter('ajax_query_attachments_args', array($this, 'leave_out_unapproved'));
        add_action('pre_get_posts', array($this, 'leave_out_unapproved_in_list'));
    }

    /**
     * Load styles and scripts on the plugin's own screens only.
     */
    public function enqueue_assets($hook_suffix) {
        if (!in_array($hook_suffix, $this->screens, true)) {
            return;
        }

        wp_enqueue_style('wedding-photo-uploader-admin', WEDDING_PHOTO_UPLOADER_URL . 'assets/css/admin.css', array(), WEDDING_PHOTO_UPLOADER_VERSION);
        wp_enqueue_script('wedding-photo-uploader-admin', WEDDING_PHOTO_UPLOADER_URL . 'assets/js/admin.js', array('jquery'), WEDDING_PHOTO_UPLOADER_VERSION, true);
        wp_localize_script('wedding-photo-uploader-admin', 'weddingPhotoUploaderAdmin', array(
            'noAction' => __('Please select a bulk action.', 'wedding-photo-uploader'),
            'noItems'  => __('Please select at least one item.', 'wedding-photo-uploader'),
            'confirm'  => array(
                'approve' => __('Are you sure you want to approve the selected items?', 'wedding-photo-uploader'),
                'reject'  => __('Are you sure you want to reject the selected items?', 'wedding-photo-uploader'),
                'delete'  => __('Are you sure you want to delete the selected items? This action cannot be undone.', 'wedding-photo-uploader'),
            ),
        ));
    }

    /**
     * Add menu items for the admin area.
     *
     * @since    1.0.0
     */
    public function add_admin_menu() {
        $this->screens[] = add_menu_page(
            __('Wedding Media', 'wedding-photo-uploader'),
            __('Wedding Media', 'wedding-photo-uploader'),
            'manage_options',
            self::PAGE,
            array($this, 'render_admin_page'),
            'dashicons-camera',
            30
        );

        $this->screens[] = add_submenu_page(
            self::PAGE,
            __('Settings', 'wedding-photo-uploader'),
            __('Settings', 'wedding-photo-uploader'),
            'manage_options',
            self::SETTINGS_PAGE,
            array($this, 'render_settings_page')
        );
    }

    /**
     * Approve or reject one item from its link in the moderation table.
     */
    public function handle_single_action() {
        if (!isset($_GET['page'], $_GET['action'], $_GET['photo_id']) || $_GET['page'] !== self::PAGE) {
            return;
        }

        $this->require_permission();
        check_admin_referer('wedding_photo_uploader_item');

        $action = sanitize_key($_GET['action']);
        $tab    = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
        if (!in_array($action, array('approve', 'reject'), true)) {
            wp_die(esc_html__('Invalid action', 'wedding-photo-uploader'));
        }

        $outcomes = $this->apply_to_all($action, array(absint($_GET['photo_id'])), $tab);

        // From the pending tab, follow the item to its new tab.
        if (!$outcomes['failed'] && $tab === 'pending') {
            $tab = $action === 'approve' ? 'approved' : 'rejected';
        }
        $this->redirect($tab, $action, $outcomes);
    }

    /**
     * Apply a bulk action submitted from the moderation table.
     */
    public function handle_bulk_action() {
        if (!isset($_GET['page'], $_POST['bulk_action']) || $_GET['page'] !== self::PAGE) {
            return;
        }

        $this->require_permission();
        check_admin_referer('wedding_photo_uploader_bulk', 'bulk_nonce');

        $action = sanitize_key($_POST['bulk_action']);
        $tab    = isset($_POST['current_tab']) ? sanitize_key($_POST['current_tab']) : 'pending';
        $ids    = isset($_POST['photo_ids']) ? array_filter(array_map('absint', (array) $_POST['photo_ids'])) : array();

        if (!in_array($action, array('approve', 'reject', 'delete'), true)) {
            $this->redirect($tab, 'no_action');
        }
        if (!$ids) {
            $this->redirect($tab, 'no_items');
        }

        $this->redirect($tab, $action, $this->apply_to_all($action, $ids, $tab));
    }

    /**
     * Apply an action to several items.
     *
     * @return int[] How many items had each outcome of apply_action().
     */
    private function apply_to_all($action, $ids, $tab) {
        $outcomes = array('count' => 0, 'failed' => 0, 'exposed' => 0);
        if (Wedding_Photo_Uploader_Activator::is_upgrading()) {
            $this->redirect($tab, 'busy');
        }
        foreach ($ids as $id) {
            $outcomes[$this->apply_action($action, $id)]++;
        }
        return $outcomes;
    }

    private function require_permission() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'wedding-photo-uploader'), 403);
        }
    }

    private function redirect($tab, $result, $outcomes = array()) {
        wp_safe_redirect(add_query_arg(array_merge(array(
            'page'   => self::PAGE,
            'tab'    => $tab,
            'result' => $result,
        ), $outcomes), admin_url('admin.php')));
        exit;
    }

    /**
     * Approve, reject or delete one item, keeping its files in step so that only
     * approved media is public.
     *
     * @return string 'count' if it succeeded, 'failed' if nothing changed, or 'exposed'
     *                if the item was rejected but its file is still publicly reachable.
     */
    private function apply_action($action, $id) {
        global $wpdb;
        $table = $wpdb->prefix . 'wedding_photos';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $image_id = (int) $wpdb->get_var($wpdb->prepare("SELECT image_id FROM {$wpdb->prefix}wedding_photos WHERE id = %d", $id));
        if (!$image_id) {
            return 'failed';
        }

        if ($action === 'delete') {
            // Removes the file, all its thumbnails and the Media Library entry.
            if (get_post($image_id) && !Wedding_Photo_Uploader_Media::delete($image_id)) {
                return 'failed';
            }
            $wpdb->delete($table, array('id' => $id), array('%d'));
            return 'count';
        }

        $approve = $action === 'approve';
        $moved   = true;
        if (get_post($image_id)) {
            $moved = $approve ? Wedding_Photo_Uploader_Media::publish($image_id) : Wedding_Photo_Uploader_Media::hide($image_id);
            if ($approve && !$moved) {
                return 'failed';
            }
        }
        $updated = $wpdb->update($table, array('status' => $approve ? 'approved' : 'rejected'), array('id' => $id), array('%s'), array('%d'));
        // phpcs:enable
        if ($updated === false) {
            return 'failed';
        }
        return $moved ? 'count' : 'exposed';
    }

    /**
     * Drop an item whose file was deleted from the Media Library.
     */
    public function forget_attachment($attachment_id) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $wpdb->delete($wpdb->prefix . 'wedding_photos', array('image_id' => $attachment_id), array('%d'));
    }

    /**
     * Print the outcome of the last action.
     */
    private function render_result_notice() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only chooses which message to show.
        $result  = isset($_GET['result']) ? sanitize_key($_GET['result']) : '';
        $count   = isset($_GET['count']) ? absint($_GET['count']) : 0;
        $failed  = isset($_GET['failed']) ? absint($_GET['failed']) : 0;
        $exposed = isset($_GET['exposed']) ? absint($_GET['exposed']) : 0;
        // phpcs:enable

        if (Wedding_Photo_Uploader_Activator::has_failed()) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html__('Some earlier uploads could not be moved, so files that are not approved may still open at their old address. Please ask your host to make the WordPress uploads directory writable. The plugin tries again every hour.', 'wedding-photo-uploader'));
        }

        $type = 'success';
        switch ($result) {
            case 'approve':
                /* translators: %d: number of items */
                $message = sprintf(_n('%d item approved.', '%d items approved.', $count, 'wedding-photo-uploader'), $count);
                break;
            case 'reject':
                /* translators: %d: number of items */
                $message = sprintf(_n('%d item rejected.', '%d items rejected.', $count, 'wedding-photo-uploader'), $count);
                break;
            case 'delete':
                /* translators: %d: number of items */
                $message = sprintf(_n('%d item deleted.', '%d items deleted.', $count, 'wedding-photo-uploader'), $count);
                break;
            case 'busy':
                $type    = 'error';
                $message = __('Your earlier uploads are still being updated. Please try again in a few minutes.', 'wedding-photo-uploader');
                break;
            case 'no_action':
                $type    = 'error';
                $message = __('Please select a bulk action.', 'wedding-photo-uploader');
                break;
            case 'no_items':
                $type    = 'error';
                $message = __('Please select at least one item.', 'wedding-photo-uploader');
                break;
            default:
                return;
        }

        if ($count || $type === 'error') {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($type), esc_html($message));
        }
        if ($failed) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html(sprintf(
                /* translators: %d: number of items */
                _n('%d item could not be updated. Its file may be damaged, missing or in a format this server cannot convert (such as HEIC), or the uploads directory may not be writable.', '%d items could not be updated. Their files may be damaged, missing or in a format this server cannot convert (such as HEIC), or the uploads directory may not be writable.', $failed, 'wedding-photo-uploader'),
                $failed
            )));
        }
        if ($exposed) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html(sprintf(
                /* translators: %d: number of items */
                _n('%d item was rejected, but its file could not be moved and still opens at its old address. Make the WordPress uploads directory writable, then reject it again.', '%d items were rejected, but their files could not be moved and still open at their old addresses. Make the WordPress uploads directory writable, then reject them again.', $exposed, 'wedding-photo-uploader'),
                $exposed
            )));
        }
    }

    /**
     * Address of an item's file for moderators. The web server does not hand out
     * unapproved files, so those come from send_preview().
     *
     * @return string Empty if the file is missing.
     */
    private function get_media_url($item, $thumbnail = false) {
        $file = get_attached_file($item->image_id);
        if (!$file) {
            return '';
        }
        if (!Wedding_Photo_Uploader_Media::is_private_path($file)) {
            $image = $thumbnail ? wp_get_attachment_image_url($item->image_id, 'thumbnail') : '';
            return (string) ($image ? $image : wp_get_attachment_url($item->image_id));
        }
        return add_query_arg(array(
            'action'      => 'wedding_photo_uploader_preview',
            'photo_id'    => $item->id,
            'thumbnail'   => $thumbnail ? 1 : 0,
            '_ajax_nonce' => wp_create_nonce('wedding_photo_uploader_preview'),
        ), admin_url('admin-ajax.php'));
    }

    /**
     * Show a moderator an unapproved photo or video.
     */
    public function send_preview() {
        global $wpdb;

        $this->require_permission();
        check_ajax_referer('wedding_photo_uploader_preview');

        $id = isset($_GET['photo_id']) ? absint($_GET['photo_id']) : 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $image_id = (int) $wpdb->get_var($wpdb->prepare("SELECT image_id FROM {$wpdb->prefix}wedding_photos WHERE id = %d", $id));
        Wedding_Photo_Uploader_Media::send($image_id, !empty($_GET['thumbnail']));
    }

    /**
     * Keep unapproved uploads out of the Media Library and the media picker.
     */
    public function leave_out_unapproved($query) {
        $approved = array(
            'key'     => Wedding_Photo_Uploader_Media::UNAPPROVED,
            'compare' => 'NOT EXISTS',
        );
        // Nested, because another plugin's conditions may be joined with OR.
        $query['meta_query'] = empty($query['meta_query']) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin only, and few posts have this key.
            ? array($approved)
            : array('relation' => 'AND', $query['meta_query'], $approved);
        return $query;
    }

    /**
     * The same for the Media Library's list view.
     */
    public function leave_out_unapproved_in_list($query) {
        global $pagenow;
        if ($pagenow === 'upload.php' && is_admin() && $query->is_main_query()) {
            $args = $this->leave_out_unapproved(array('meta_query' => $query->get('meta_query'))); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- As above.
            $query->set('meta_query', $args['meta_query']);
        }
    }

    /**
     * Suggest text for the site's privacy policy.
     */
    public function suggest_privacy_policy() {
        $text = array(
            __('When you upload photos or videos through our upload form, we store the files, their original names and the name you enter. Once we approve an upload, it appears in our gallery and may be credited to that name.', 'wedding-photo-uploader'),
            __('Location and other camera data is removed from photos when you upload them. Videos keep the information your camera saved in them, which can include where they were filmed.', 'wedding-photo-uploader'),
            __('To prevent abuse, we count uploads per internet connection. The address is stored only as a one-way hash, and is deleted within about two days.', 'wedding-photo-uploader'),
            __('The upload form does not send your files or details to any other service.', 'wedding-photo-uploader'),
        );
        wp_add_privacy_policy_content(
            __('Wedding Photo Uploader', 'wedding-photo-uploader'),
            '<p>' . implode('</p><p>', array_map('esc_html', $text)) . '</p>'
        );
    }

    /**
     * Render the moderation page.
     *
     * @since    1.0.0
     */
    public function render_admin_page() {
        $this->require_permission();
        include WEDDING_PHOTO_UPLOADER_DIR . 'includes/admin-interface.php';
    }

    /**
     * Render the settings page.
     *
     * @since    1.0.0
     */
    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Set by options.php after it verified the nonce.
        if (isset($_GET['settings-updated'])) {
            add_settings_error('wedding_photo_uploader_messages', 'wedding_photo_uploader_message', __('Settings Saved', 'wedding-photo-uploader'), 'updated');
        }

        settings_errors('wedding_photo_uploader_messages');
        ?>
        <div class="wrap wpu-settings-page">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            <div class="wpu-settings-card">
                <form action="options.php" method="post">
                    <?php
                    settings_fields('wedding_photo_uploader_settings_group');
                    do_settings_sections('wedding_photo_uploader_settings_group');
                    submit_button(__('Save Settings', 'wedding-photo-uploader'));
                    ?>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Register settings for the plugin.
     *
     * Operates on the 'wedding_photo_uploader_settings' option — the same option the uploader reads
     * for its size and file-count limits — so admin changes actually take effect.
     *
     * @since    1.0.0
     */
    public function register_settings() {
        register_setting('wedding_photo_uploader_settings_group', 'wedding_photo_uploader_settings', array(
            'type'              => 'array',
            'sanitize_callback' => array($this, 'sanitize_settings'),
        ));

        add_settings_section(
            'wedding_photo_uploader_main_section',
            __('Upload Settings', 'wedding-photo-uploader'),
            array($this, 'render_section_description'),
            'wedding_photo_uploader_settings_group'
        );

        add_settings_field(
            'wedding_photo_uploader_notification_email',
            __('Notification Email', 'wedding-photo-uploader'),
            array($this, 'render_notification_email_field'),
            'wedding_photo_uploader_settings_group',
            'wedding_photo_uploader_main_section'
        );

        add_settings_field(
            'wedding_photo_uploader_max_file_size',
            __('Maximum Photo Size (MB)', 'wedding-photo-uploader'),
            array($this, 'render_max_file_size_field'),
            'wedding_photo_uploader_settings_group',
            'wedding_photo_uploader_main_section'
        );

        add_settings_field(
            'wedding_photo_uploader_video_max_size',
            __('Maximum Video Size (MB)', 'wedding-photo-uploader'),
            array($this, 'render_video_max_size_field'),
            'wedding_photo_uploader_settings_group',
            'wedding_photo_uploader_main_section'
        );

        add_settings_field(
            'wedding_photo_uploader_max_files',
            __('Maximum Files Per Uploader', 'wedding-photo-uploader'),
            array($this, 'render_max_files_field'),
            'wedding_photo_uploader_settings_group',
            'wedding_photo_uploader_main_section'
        );

        add_settings_field(
            'wedding_photo_uploader_global_max_uploads',
            __('Maximum Files in Total', 'wedding-photo-uploader'),
            array($this, 'render_global_max_uploads_field'),
            'wedding_photo_uploader_settings_group',
            'wedding_photo_uploader_main_section'
        );

        add_settings_field(
            'wedding_photo_uploader_access_code',
            __('Event Access Code', 'wedding-photo-uploader'),
            array($this, 'render_access_code_field'),
            'wedding_photo_uploader_settings_group',
            'wedding_photo_uploader_main_section'
        );
    }

    /**
     * Sanitize and validate submitted settings, merging into the existing
     * 'wedding_photo_uploader_settings' option so gallery/other keys are preserved.
     *
     * @since    1.1.7
     * @param    array    $input    Submitted settings.
     * @return   array              Sanitized settings to store.
     */
    public function sanitize_settings($input) {
        $existing = get_option('wedding_photo_uploader_settings', array());
        if (!is_array($existing)) {
            $existing = array();
        }
        $out = $existing;

        if (!is_array($input)) {
            return $out;
        }

        if (isset($input['notification_email'])) {
            $email = sanitize_email($input['notification_email']);
            $out['notification_email'] = $email ? $email : get_option('admin_email');
        }
        if (isset($input['max_file_size'])) {
            $out['max_file_size'] = max(1, min(500, absint($input['max_file_size'])));
        }
        if (isset($input['video_max_size'])) {
            $out['video_max_size'] = max(1, min(2000, absint($input['video_max_size'])));
        }
        if (isset($input['max_files'])) {
            $out['max_files'] = max(1, min(1000, absint($input['max_files'])));
        }
        if (isset($input['global_max_uploads'])) {
            $out['global_max_uploads'] = min(100000, absint($input['global_max_uploads']));
        }

        // WordPress can run this twice on one save; the second time, the code is already a hash.
        if (!empty($input['access_code_hash']) && is_string($input['access_code_hash'])) {
            $out['access_code_hash'] = $input['access_code_hash'];
        }
        $code = Wedding_Photo_Uploader_Form::normalize_code($input['access_code'] ?? '');
        if ($code !== '') {
            $out['access_code_hash'] = wp_hash_password($code);
        }
        if (isset($input['access_code_enabled'])) {
            $out['access_code_enabled'] = (bool) $input['access_code_enabled'];
            if ($out['access_code_enabled'] && empty($out['access_code_hash'])) {
                $out['access_code_enabled'] = false;
                add_settings_error(
                    'wedding_photo_uploader_messages',
                    'wedding_photo_uploader_no_code',
                    __('The event access code is not switched on, because no code was entered.', 'wedding-photo-uploader')
                );
            }
        }

        return $out;
    }

    /**
     * Render the section description.
     *
     * @since    1.0.0
     */
    public function render_section_description() {
        echo '<p>' . esc_html__('Configure upload limits for the Wedding Media Uploader. These limits are enforced on every upload, including anonymous guest uploads.', 'wedding-photo-uploader') . '</p>';
        echo '<p>' . esc_html(sprintf(
            /* translators: %s: size such as "20 MB" */
            __('Your server currently accepts files of up to %s, whatever is set below. Ask your host to raise this if you need more.', 'wedding-photo-uploader'),
            size_format(wp_max_upload_size())
        )) . '</p>';
    }

    /**
     * Render the notification email field.
     *
     * @since    1.0.0
     */
    public function render_notification_email_field() {
        $options = get_option('wedding_photo_uploader_settings', array());
        $value = isset($options['notification_email']) ? $options['notification_email'] : get_option('admin_email');
        ?>
        <input type="email" name="wedding_photo_uploader_settings[notification_email]" value="<?php echo esc_attr($value); ?>" class="regular-text">
        <p class="description"><?php esc_html_e('New uploads are announced to this address, at most once every 15 minutes.', 'wedding-photo-uploader'); ?></p>
        <?php
    }

    /**
     * Render the maximum photo size field.
     *
     * @since    1.1.7
     */
    public function render_max_file_size_field() {
        $options = get_option('wedding_photo_uploader_settings', array());
        $value = isset($options['max_file_size']) ? absint($options['max_file_size']) : 200;
        ?>
        <input type="number" name="wedding_photo_uploader_settings[max_file_size]" value="<?php echo esc_attr($value); ?>" min="1" max="500" class="small-text">
        <p class="description"><?php esc_html_e('Maximum size in megabytes for an uploaded photo (1–500).', 'wedding-photo-uploader'); ?></p>
        <?php
    }

    /**
     * Render the maximum video size field.
     *
     * @since    1.1.7
     */
    public function render_video_max_size_field() {
        $options = get_option('wedding_photo_uploader_settings', array());
        $value = isset($options['video_max_size']) ? absint($options['video_max_size']) : 500;
        ?>
        <input type="number" name="wedding_photo_uploader_settings[video_max_size]" value="<?php echo esc_attr($value); ?>" min="1" max="2000" class="small-text">
        <p class="description"><?php esc_html_e('Maximum size in megabytes for an uploaded video (1–2000).', 'wedding-photo-uploader'); ?></p>
        <?php
    }

    /**
     * Render the maximum files-per-uploader field.
     *
     * @since    1.1.7
     */
    public function render_max_files_field() {
        $options = get_option('wedding_photo_uploader_settings', array());
        $value = isset($options['max_files']) ? absint($options['max_files']) : 200;
        ?>
        <input type="number" name="wedding_photo_uploader_settings[max_files]" value="<?php echo esc_attr($value); ?>" min="1" max="1000" class="small-text">
        <p class="description"><?php esc_html_e('Maximum number of files a single uploader name may submit (1–1000).', 'wedding-photo-uploader'); ?></p>
        <?php
    }

    /**
     * Render the site-wide maximum field.
     *
     * @since    1.4.0
     */
    public function render_global_max_uploads_field() {
        $options = get_option('wedding_photo_uploader_settings', array());
        ?>
        <input type="number" name="wedding_photo_uploader_settings[global_max_uploads]" value="<?php echo esc_attr(absint($options['global_max_uploads'] ?? 0)); ?>" min="0" max="100000" class="small-text">
        <p class="description"><?php esc_html_e('Maximum number of files from all guests together (0 for no limit).', 'wedding-photo-uploader'); ?></p>
        <?php
    }

    /**
     * Render the event access code fields.
     *
     * @since    1.4.0
     */
    public function render_access_code_field() {
        $options  = get_option('wedding_photo_uploader_settings', array());
        $has_code = !empty($options['access_code_hash']);
        ?>
        <input type="hidden" name="wedding_photo_uploader_settings[access_code_enabled]" value="0">
        <label>
            <input type="checkbox" name="wedding_photo_uploader_settings[access_code_enabled]" value="1" <?php checked(!empty($options['access_code_enabled'])); ?>>
            <?php esc_html_e('Ask guests for a code before they can upload', 'wedding-photo-uploader'); ?>
        </label>
        <p>
            <input type="text" name="wedding_photo_uploader_settings[access_code]" value="" class="regular-text" autocomplete="off" spellcheck="false"
                   aria-label="<?php esc_attr_e('Event access code', 'wedding-photo-uploader'); ?>"
                   placeholder="<?php echo $has_code ? esc_attr__('Enter a new code to change it', 'wedding-photo-uploader') : esc_attr__('Enter a code', 'wedding-photo-uploader'); ?>">
        </p>
        <p class="description"><?php esc_html_e('Capital letters matter. The code is stored scrambled and cannot be shown again, so note it down. Leave this empty to keep the current code.', 'wedding-photo-uploader'); ?></p>
        <?php
    }
}

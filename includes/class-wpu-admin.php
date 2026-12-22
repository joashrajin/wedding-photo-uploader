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
        add_action('delete_attachment', array($this, 'forget_attachment'));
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

        $done = $this->apply_action($action, absint($_GET['photo_id']));

        // From the pending tab, follow the item to its new tab.
        if ($tab === 'pending') {
            $tab = $action === 'approve' ? 'approved' : 'rejected';
        }
        $this->redirect($tab, $action, $done ? 1 : 0);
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
            $this->redirect($tab, 'no_action', 0);
        }
        if (!$ids) {
            $this->redirect($tab, 'no_items', 0);
        }

        $done = 0;
        foreach ($ids as $id) {
            if ($this->apply_action($action, $id)) {
                $done++;
            }
        }
        $this->redirect($tab, $action, $done);
    }

    private function require_permission() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'wedding-photo-uploader'), 403);
        }
    }

    private function redirect($tab, $result, $count) {
        wp_safe_redirect(add_query_arg(array(
            'page'   => self::PAGE,
            'tab'    => $tab,
            'result' => $result,
            'count'  => $count,
        ), admin_url('admin.php')));
        exit;
    }

    /**
     * Approve, reject or delete one item, keeping its attachment in step so that
     * only approved media is public.
     *
     * @return bool Whether the item existed and the action succeeded.
     */
    private function apply_action($action, $id) {
        global $wpdb;
        $table = $wpdb->prefix . 'wedding_photos';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $image_id = (int) $wpdb->get_var($wpdb->prepare("SELECT image_id FROM {$wpdb->prefix}wedding_photos WHERE id = %d", $id));
        if (!$image_id) {
            return false;
        }

        if ($action === 'delete') {
            // Removes the file, all its thumbnails and the Media Library entry.
            if (get_post($image_id) && !wp_delete_attachment($image_id, true)) {
                return false;
            }
            $wpdb->delete($table, array('id' => $id), array('%d'));
            return true;
        }

        $approve = $action === 'approve';
        if (get_post($image_id)) {
            wp_update_post(array(
                'ID'          => $image_id,
                'post_status' => $approve ? 'inherit' : 'private',
            ));
        }
        $updated = $wpdb->update($table, array('status' => $approve ? 'approved' : 'rejected'), array('id' => $id), array('%s'), array('%d'));
        // phpcs:enable
        return $updated !== false;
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
        $result = isset($_GET['result']) ? sanitize_key($_GET['result']) : '';
        $count  = isset($_GET['count']) ? absint($_GET['count']) : 0;
        // phpcs:enable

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

        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($type), esc_html($message));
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
}

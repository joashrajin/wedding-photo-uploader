<?php
/**
 * The admin screens: moderation and settings.
 *
 * @since      1.0.0
 * @package    Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Admin {
    const PAGE          = 'aisle-album';
    const SETTINGS_PAGE = 'aisle-album-settings';

    /**
     * Items on one page of the moderation screen. PHP ignores all but the first 1,000
     * fields of a form, so a list without pages would leave out items of a bulk action.
     */
    const PER_PAGE = 50;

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
        add_action('admin_init', array($this, 'dismiss_taken_over_notice'));
        add_action('admin_notices', array($this, 'render_taken_over_notice'));
        add_action('admin_notices', array($this, 'render_waiting_sites_notice'));
        add_action('network_admin_notices', array($this, 'render_waiting_sites_notice'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_init', array($this, 'suggest_privacy_policy'));
        add_action('delete_attachment', array($this, 'forget_attachment'));
        add_action('wp_ajax_aisle_album_preview', array($this, 'send_preview'));
        add_action('wp_ajax_aisle_album_captions', array($this, 'send_captions'));
        add_action('wp_ajax_nopriv_aisle_album_captions', array($this, 'send_captions'));
        add_action('wp_ajax_aisle_album_get_captions', array($this, 'ajax_get_captions'));
        add_action('wp_ajax_aisle_album_save_captions', array($this, 'ajax_save_captions'));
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

        wp_enqueue_style('aisle-album-admin', AISLE_ALBUM_URL . 'assets/css/admin.css', array(), AISLE_ALBUM_VERSION);
        wp_enqueue_script('aisle-album-admin', AISLE_ALBUM_URL . 'assets/js/admin.js', array('jquery'), AISLE_ALBUM_VERSION, true);
        wp_localize_script('aisle-album-admin', 'aisleAlbumAdmin', array(
            'ajaxUrl'       => admin_url('admin-ajax.php'),
            'captionsNonce' => wp_create_nonce('aisle_album_captions_edit'),
            'defaultLang'   => Aisle_Album_Video::get_default_language(),
            'noAction'      => __('Please select a bulk action.', 'aisle-album'),
            'noItems'       => __('Please select at least one item.', 'aisle-album'),
            'confirm'       => array(
                'approve' => __('Are you sure you want to approve the selected items?', 'aisle-album'),
                'reject'  => __('Are you sure you want to reject the selected items?', 'aisle-album'),
                'delete'  => __('Are you sure you want to delete the selected items? This action cannot be undone.', 'aisle-album'),
            ),
            'captions'      => array(
                'loading'       => __('Loading captions…', 'aisle-album'),
                'saving'        => __('Saving…', 'aisle-album'),
                'save'          => __('Save Captions', 'aisle-album'),
                'loadError'     => __('Could not load captions for this video. Please try again.', 'aisle-album'),
                'saveError'     => __('Could not save captions. Please check the format and try again.', 'aisle-album'),
                'fileReadError' => __('Could not read the selected .vtt file.', 'aisle-album'),
                'fileTooLarge'  => __('The selected file exceeds the 512 KB limit.', 'aisle-album'),
                'captioned'     => __('Captioned', 'aisle-album'),
                'noCaptions'    => __('No captions', 'aisle-album'),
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
            __('Wedding Media', 'aisle-album'),
            __('Wedding Media', 'aisle-album'),
            'manage_options',
            self::PAGE,
            array($this, 'render_admin_page'),
            'dashicons-camera',
            30
        );

        $this->screens[] = add_submenu_page(
            self::PAGE,
            __('Settings', 'aisle-album'),
            __('Settings', 'aisle-album'),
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
        check_admin_referer('aisle_album_item');

        $action = sanitize_key($_GET['action']);
        $tab    = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
        $page   = isset($_GET['paged']) ? absint($_GET['paged']) : 1;
        if (!in_array($action, array('approve', 'reject'), true)) {
            wp_die(esc_html__('Invalid action', 'aisle-album'));
        }

        $this->redirect($tab, $page, $action, $this->apply_to_all($action, array(absint($_GET['photo_id'])), $tab, $page));
    }

    /**
     * Apply a bulk action submitted from the moderation table.
     */
    public function handle_bulk_action() {
        if (!isset($_GET['page'], $_POST['bulk_action']) || $_GET['page'] !== self::PAGE) {
            return;
        }

        $this->require_permission();
        check_admin_referer('aisle_album_bulk', 'bulk_nonce');

        $action = sanitize_key($_POST['bulk_action']);
        $tab    = isset($_POST['current_tab']) ? sanitize_key($_POST['current_tab']) : 'pending';
        $page   = isset($_POST['current_page']) ? absint($_POST['current_page']) : 1;
        $ids    = isset($_POST['photo_ids']) ? array_filter(array_map('absint', (array) $_POST['photo_ids'])) : array();

        if (!in_array($action, array('approve', 'reject', 'delete'), true)) {
            $this->redirect($tab, $page, 'no_action');
        }
        if (!$ids) {
            $this->redirect($tab, $page, 'no_items');
        }

        $this->redirect($tab, $page, $action, $this->apply_to_all($action, $ids, $tab, $page));
    }

    /**
     * Apply an action to several items.
     *
     * @return int[] How many items had each outcome of apply_action().
     */
    private function apply_to_all($action, $ids, $tab, $page) {
        $outcomes = array('count' => 0, 'failed' => 0, 'exposed' => 0);
        if (Aisle_Album_Activator::is_upgrading()) {
            $this->redirect($tab, $page, 'busy');
        }
        foreach ($ids as $id) {
            $outcomes[$this->apply_action($action, $id)]++;
        }
        return $outcomes;
    }

    private function require_permission() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'aisle-album'), 403);
        }
    }

    private function redirect($tab, $page, $result, $outcomes = array()) {
        wp_safe_redirect(add_query_arg(array_merge(array(
            'page'   => self::PAGE,
            'tab'    => $tab,
            'paged'  => $page,
            'result' => $result,
        ), $outcomes), admin_url('admin.php')));
        exit;
    }

    /**
     * Approve, reject or delete one item, keeping its files in step so that only
     * approved media is public.
     *
     * @return string 'count' if it succeeded, 'failed' if it did not, or 'exposed' if the
     *                item was rejected but its file is still publicly reachable.
     */
    private function apply_action($action, $id) {
        if (!Aisle_Album_Media::lock($id)) {
            return 'failed';
        }
        try {
            return $this->change_item($action, $id);
        } finally {
            Aisle_Album_Media::unlock($id);
        }
    }

    private function change_item($action, $id) {
        global $wpdb;
        $table = $wpdb->prefix . 'aisle_album_uploads';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $image_id = (int) $wpdb->get_var($wpdb->prepare("SELECT image_id FROM {$wpdb->prefix}aisle_album_uploads WHERE id = %d", $id));
        if (!$image_id) {
            return 'failed';
        }

        if ($action === 'delete') {
            // Removes the file, all its thumbnails and the Media Library entry.
            if (get_post($image_id) && !Aisle_Album_Media::delete($image_id)) {
                return 'failed';
            }
            $wpdb->delete($table, array('id' => $id), array('%d'));
            return 'count';
        }

        $approve = $action === 'approve';
        $moved   = true;
        if (get_post($image_id)) {
            $moved = $approve ? Aisle_Album_Media::publish($image_id) : Aisle_Album_Media::hide($image_id);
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
        $wpdb->delete($wpdb->prefix . 'aisle_album_uploads', array('image_id' => $attachment_id), array('%d'));
    }

    /**
     * Tell the owner that the data of Wedding Photo Uploader was taken over and that Nginx
     * needs a new rule, or that files could not be moved. Shown on the Plugins screen and
     * this plugin's own screens.
     */
    public function render_taken_over_notice() {
        $screen = get_current_screen();
        if (!current_user_can('manage_options') || !$screen || !in_array($screen->id, array_merge(array('plugins'), $this->screens), true)) {
            return;
        }
        if (Aisle_Album_Activator::has_failed()) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html__('Some earlier uploads could not be taken over or moved. Files that are not approved may still open at their old address, and approved ones may be missing from the gallery. Please ask your host to make the WordPress uploads directory writable, and to let WordPress create and change its database tables. The plugin tries again every hour.', 'aisle-album'));
            return;
        }
        if (!get_option(Aisle_Album_Activator::TAKEN_OVER)) {
            return;
        }
        ?>
        <div class="notice notice-info">
            <?php if (is_multisite()): ?>
                <p><?php esc_html_e('Aisle Album has taken over the uploads of Wedding Photo Uploader on this site, and its settings unless Aisle Album had its own already. Before you delete Wedding Photo Uploader, open the dashboard of every other site in your network that used it, make sure that Aisle Album is active there and Wedding Photo Uploader is not, and check that the uploads are listed under Wedding Media.', 'aisle-album'); ?></p>
            <?php else: ?>
                <p><?php esc_html_e('Aisle Album has taken over the uploads of Wedding Photo Uploader, and its settings unless Aisle Album had its own already. Please check both. After that, you can delete Wedding Photo Uploader.', 'aisle-album'); ?></p>
            <?php endif; ?>
            <p><?php esc_html_e('Does your site run on Nginx? Uploads that are not approved are now in a new folder. To block it from the web, add this rule to your server configuration, or ask your host to:', 'aisle-album'); ?></p>
            <p><code><?php echo esc_html(Aisle_Album_Media::get_nginx_rule()); ?></code></p>
            <p><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=' . self::PAGE . '&aisle_album_dismiss=1'), 'aisle_album_dismiss')); ?>"><?php esc_html_e('Dismiss', 'aisle-album'); ?></a></p>
        </div>
        <?php
    }

    /**
     * List the network's sites that would lose their uploads if the old plugin was deleted
     * now. Shown on Plugins screens. WordPress only runs this plugin on the network's own,
     * where plugins are deleted, if it is active for the network or the main site.
     */
    public function render_waiting_sites_notice() {
        $screen = get_current_screen();
        if (!is_multisite() || !$screen || !in_array($screen->id, array('plugins', 'plugins-network'), true)
            || !current_user_can('manage_network_plugins') || !Aisle_Album_Activator::is_old_plugin_installed()) {
            return;
        }
        $sites = Aisle_Album_Activator::get_waiting_sites();
        if (!$sites) {
            return;
        }
        $shown = array_slice($sites, 0, 20);
        $more  = count($sites) - count($shown);
        ?>
        <div class="notice notice-warning">
            <p><?php esc_html_e('Please do not delete Wedding Photo Uploader yet. These sites would lose their list of uploads, because Aisle Album has not taken it over there. Open the Plugins screen of each one, and make sure that Aisle Album is active and Wedding Photo Uploader is not:', 'aisle-album'); ?></p>
            <ul class="ul-disc">
                <?php foreach ($shown as $site): ?>
                    <li><a href="<?php echo esc_url(get_admin_url($site, 'plugins.php')); ?>"><?php echo esc_html(get_blog_option($site, 'blogname') . ' (' . get_home_url($site) . ')'); ?></a></li>
                <?php endforeach; ?>
                <?php if ($more): ?>
                    <li><?php
                        /* translators: %d: number of sites */
                        echo esc_html(sprintf(_n('and %d more site', 'and %d more sites', $more, 'aisle-album'), $more));
                    ?></li>
                <?php endif; ?>
            </ul>
        </div>
        <?php
    }

    public function dismiss_taken_over_notice() {
        if (!isset($_GET['page'], $_GET['aisle_album_dismiss']) || $_GET['page'] !== self::PAGE) {
            return;
        }
        $this->require_permission();
        check_admin_referer('aisle_album_dismiss');
        delete_option(Aisle_Album_Activator::TAKEN_OVER);
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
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

        $type = 'success';
        switch ($result) {
            case 'approve':
                /* translators: %d: number of items */
                $message = sprintf(_n('%d item approved.', '%d items approved.', $count, 'aisle-album'), $count);
                break;
            case 'reject':
                /* translators: %d: number of items */
                $message = sprintf(_n('%d item rejected.', '%d items rejected.', $count, 'aisle-album'), $count);
                break;
            case 'delete':
                /* translators: %d: number of items */
                $message = sprintf(_n('%d item deleted.', '%d items deleted.', $count, 'aisle-album'), $count);
                break;
            case 'busy':
                $type    = 'error';
                $message = __('Your earlier uploads are still being updated. Please try again in a few minutes.', 'aisle-album');
                break;
            case 'no_action':
                $type    = 'error';
                $message = __('Please select a bulk action.', 'aisle-album');
                break;
            case 'no_items':
                $type    = 'error';
                $message = __('Please select at least one item.', 'aisle-album');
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
                _n('%d item could not be updated. Its file may be damaged, missing or in a format this server cannot convert (such as HEIC), or the uploads directory may not be writable.', '%d items could not be updated. Their files may be damaged, missing or in a format this server cannot convert (such as HEIC), or the uploads directory may not be writable.', $failed, 'aisle-album'),
                $failed
            )));
        }
        if ($exposed) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html(sprintf(
                /* translators: %d: number of items */
                _n('%d item was rejected, but its file could not be moved and still opens at its old address. Make the WordPress uploads directory writable, then reject it again.', '%d items were rejected, but their files could not be moved and still open at their old addresses. Make the WordPress uploads directory writable, then reject them again.', $exposed, 'aisle-album'),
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
        if (!Aisle_Album_Media::is_private_path($file)) {
            $image = $thumbnail ? wp_get_attachment_image_url($item->image_id, 'thumbnail') : '';
            return (string) ($image ? $image : wp_get_attachment_url($item->image_id));
        }
        if (!file_exists($file)) {
            return '';
        }
        return add_query_arg(array(
            'action'      => 'aisle_album_preview',
            'photo_id'    => $item->id,
            'thumbnail'   => $thumbnail ? 1 : 0,
            '_ajax_nonce' => wp_create_nonce('aisle_album_preview'),
        ), admin_url('admin-ajax.php'));
    }

    /**
     * Show a moderator an unapproved photo or video.
     */
    public function send_preview() {
        global $wpdb;

        $this->require_permission();
        check_ajax_referer('aisle_album_preview');

        $id = isset($_GET['photo_id']) ? absint($_GET['photo_id']) : 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $image_id = (int) $wpdb->get_var($wpdb->prepare("SELECT image_id FROM {$wpdb->prefix}aisle_album_uploads WHERE id = %d", $id));
        Aisle_Album_Media::send($image_id, !empty($_GET['thumbnail']));
    }

    /**
     * Serve WebVTT captions for a video.
     *
     * Approved videos are served publicly with cache headers; pending or rejected
     * videos require manage_options and a valid nonce, returning HTTP 403 otherwise.
     */
    public function send_captions() {
        global $wpdb;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below when the video is not approved.
        $id = isset($_GET['photo_id']) ? absint($_GET['photo_id']) : 0;
        if (!$id) {
            status_header(404);
            exit;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $item = $wpdb->get_row($wpdb->prepare(
            "SELECT image_id, status, file_type FROM {$wpdb->prefix}aisle_album_uploads WHERE id = %d",
            $id
        ));
        if (!$item || $item->file_type !== 'video') {
            status_header(404);
            exit;
        }

        $is_approved = $item->status === 'approved'
            && !get_post_meta($item->image_id, Aisle_Album_Media::UNAPPROVED, true);

        if (!$is_approved) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below.
            $nonce = isset($_GET['_ajax_nonce']) ? sanitize_text_field(wp_unslash($_GET['_ajax_nonce'])) : '';
            if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'aisle_album_captions')) {
                status_header(403);
                header('Content-Type: text/plain; charset=utf-8');
                header('X-Content-Type-Options: nosniff');
                echo esc_html__('Forbidden', 'aisle-album');
                exit;
            }
        }

        $captions = Aisle_Album_Video::get_captions($item->image_id);
        if (!$captions['has_captions']) {
            status_header(404);
            exit;
        }

        while (ob_get_level()) {
            ob_end_clean();
        }
        status_header(200);
        header('Content-Type: text/vtt; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        if ($is_approved) {
            header('Cache-Control: public, max-age=3600');
        } else {
            header('Cache-Control: private, no-store');
            header('Pragma: no-cache');
        }
        echo $captions['vtt']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated plain-text WebVTT served as text/vtt with nosniff.
        exit;
    }

    /**
     * Return a video's stored WebVTT captions, language, and transcript for the admin modal.
     */
    public function ajax_get_captions() {
        global $wpdb;

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('You do not have sufficient permissions.', 'aisle-album')), 403);
        }
        check_ajax_referer('aisle_album_captions_edit', 'nonce');

        $id = isset($_GET['photo_id']) ? absint($_GET['photo_id']) : 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $item = $wpdb->get_row($wpdb->prepare(
            "SELECT id, image_id, file_type FROM {$wpdb->prefix}aisle_album_uploads WHERE id = %d",
            $id
        ));
        if (!$item || $item->file_type !== 'video') {
            wp_send_json_error(array('message' => __('Video not found.', 'aisle-album')), 404);
        }

        $captions  = Aisle_Album_Video::get_captions($item->image_id);
        $track_url = $captions['has_captions']
            ? Aisle_Album_Video::get_track_url($item->id, true, $captions['version'])
            : '';

        wp_send_json_success(array(
            'photo_id'       => (int) $item->id,
            'vtt'            => $captions['vtt'],
            'lang'           => $captions['lang'],
            'label'          => $captions['label'],
            'transcript'     => $captions['transcript'],
            'has_captions'   => $captions['has_captions'],
            'has_transcript' => $captions['has_transcript'],
            'track_url'      => $track_url,
        ));
    }

    /**
     * Validate and save WebVTT captions and optional transcript from the admin modal.
     */
    public function ajax_save_captions() {
        global $wpdb;

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('You do not have sufficient permissions.', 'aisle-album')), 403);
        }
        check_ajax_referer('aisle_album_captions_edit', 'nonce');

        $id = isset($_POST['photo_id']) ? absint($_POST['photo_id']) : 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
        $item = $wpdb->get_row($wpdb->prepare(
            "SELECT id, image_id, file_type FROM {$wpdb->prefix}aisle_album_uploads WHERE id = %d",
            $id
        ));
        if (!$item || $item->file_type !== 'video') {
            wp_send_json_error(array('message' => __('Video not found.', 'aisle-album')), 404);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized and validated by Aisle_Album_Video::save_captions().
        $raw_vtt = isset($_POST['vtt']) ? (string) wp_unslash($_POST['vtt']) : '';
        $raw_lang = isset($_POST['lang']) ? sanitize_text_field(wp_unslash($_POST['lang'])) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by Aisle_Album_Video::save_captions().
        $raw_transcript = isset($_POST['transcript']) ? (string) wp_unslash($_POST['transcript']) : '';

        $saved = Aisle_Album_Video::save_captions($item->image_id, $raw_vtt, $raw_lang, $raw_transcript);
        if (is_wp_error($saved)) {
            wp_send_json_error(array('message' => $saved->get_error_message()), 400);
        }

        $track_url = $saved['has_captions']
            ? Aisle_Album_Video::get_track_url($item->id, true, $saved['version'])
            : '';

        wp_send_json_success(array(
            'photo_id'       => (int) $item->id,
            'has_captions'   => $saved['has_captions'],
            'has_transcript' => $saved['has_transcript'],
            'lang'           => $saved['lang'],
            'label'          => $saved['label'],
            'transcript'     => $saved['transcript'],
            'track_url'      => $track_url,
            'status_label'   => $saved['has_captions']
                ? __('Captioned', 'aisle-album')
                : __('No captions', 'aisle-album'),
        ));
    }

    /**
     * Keep unapproved uploads out of the Media Library and the media picker.
     */
    public function leave_out_unapproved($query) {
        $approved = array(
            'key'     => Aisle_Album_Media::UNAPPROVED,
            'compare' => 'NOT EXISTS',
        );
        // Nested, because another plugin's conditions may be joined with OR.
        $query['meta_query'] = empty($query['meta_query']) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin only, and few posts have this key.
            ? array($approved)
            : array('relation' => 'AND', $query['meta_query'], $approved);
        return $query;
    }

    /**
     * The same for the Media Library's list view, and the older picker some plugins open.
     */
    public function leave_out_unapproved_in_list($query) {
        global $pagenow;
        if (in_array($pagenow, array('upload.php', 'media-upload.php'), true) && is_admin() && $query->is_main_query()) {
            $args = $this->leave_out_unapproved(array('meta_query' => $query->get('meta_query'))); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- As above.
            $query->set('meta_query', $args['meta_query']);
        }
    }

    /**
     * Suggest text for the site's privacy policy.
     */
    public function suggest_privacy_policy() {
        $text = array(
            __('When you upload photos or videos through our upload form, we store the files, their original names and the name you enter. Once we approve an upload, it appears in our gallery and may be credited to that name. Uploads that we do not approve are kept privately until we delete them.', 'aisle-album'),
            __('Location and other camera data is removed from photos when you upload them. Videos keep the information your camera saved in them, which can include where they were filmed.', 'aisle-album'),
            __('To prevent abuse, we count uploads per internet connection. The address is stored only as a one-way hash, and is deleted within about two days.', 'aisle-album'),
            __('The upload form does not send your files or details to any other service.', 'aisle-album'),
        );
        wp_add_privacy_policy_content(
            __('Aisle Album', 'aisle-album'),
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
        Aisle_Album_Media::check_private_dir();
        include AISLE_ALBUM_DIR . 'includes/admin-interface.php';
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
            add_settings_error('aisle_album_messages', 'aisle_album_message', __('Settings Saved', 'aisle-album'), 'updated');
        }

        settings_errors('aisle_album_messages');
        ?>
        <div class="wrap wpu-settings-page">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            <div class="wpu-settings-card">
                <form action="options.php" method="post">
                    <?php
                    settings_fields('aisle_album_settings_group');
                    do_settings_sections('aisle_album_settings_group');
                    submit_button(__('Save Settings', 'aisle-album'));
                    ?>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Register settings for the plugin.
     *
     * Operates on the 'aisle_album_settings' option — the same option the uploader reads
     * for its size and file-count limits — so admin changes actually take effect.
     *
     * @since    1.0.0
     */
    public function register_settings() {
        register_setting('aisle_album_settings_group', 'aisle_album_settings', array(
            'type'              => 'array',
            'sanitize_callback' => array($this, 'sanitize_settings'),
        ));

        add_settings_section(
            'aisle_album_main_section',
            __('Upload Settings', 'aisle-album'),
            array($this, 'render_section_description'),
            'aisle_album_settings_group'
        );

        add_settings_field(
            'aisle_album_notification_email',
            __('Notification Email', 'aisle-album'),
            array($this, 'render_notification_email_field'),
            'aisle_album_settings_group',
            'aisle_album_main_section',
            array('label_for' => 'aisle_album_notification_email')
        );

        add_settings_field(
            'aisle_album_max_file_size',
            __('Maximum Photo Size (MB)', 'aisle-album'),
            array($this, 'render_max_file_size_field'),
            'aisle_album_settings_group',
            'aisle_album_main_section',
            array('label_for' => 'aisle_album_max_file_size')
        );

        add_settings_field(
            'aisle_album_video_max_size',
            __('Maximum Video Size (MB)', 'aisle-album'),
            array($this, 'render_video_max_size_field'),
            'aisle_album_settings_group',
            'aisle_album_main_section',
            array('label_for' => 'aisle_album_video_max_size')
        );

        add_settings_field(
            'aisle_album_max_files',
            __('Maximum Files Per Uploader', 'aisle-album'),
            array($this, 'render_max_files_field'),
            'aisle_album_settings_group',
            'aisle_album_main_section',
            array('label_for' => 'aisle_album_max_files')
        );

        add_settings_field(
            'aisle_album_global_max_uploads',
            __('Maximum Files in Total', 'aisle-album'),
            array($this, 'render_global_max_uploads_field'),
            'aisle_album_settings_group',
            'aisle_album_main_section',
            array('label_for' => 'aisle_album_global_max_uploads')
        );

        add_settings_field(
            'aisle_album_access_code',
            __('Event Access Code', 'aisle-album'),
            array($this, 'render_access_code_field'),
            'aisle_album_settings_group',
            'aisle_album_main_section'
        );
    }

    /**
     * Sanitize and validate submitted settings, merging into the existing
     * 'aisle_album_settings' option so gallery/other keys are preserved.
     *
     * @since    1.1.7
     * @param    array    $input    Submitted settings.
     * @return   array              Sanitized settings to store.
     */
    public function sanitize_settings($input) {
        $existing = get_option('aisle_album_settings', array());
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
        $code = Aisle_Album_Form::normalize_code($input['access_code'] ?? '');
        if ($code !== '') {
            $out['access_code_hash'] = wp_hash_password($code);
        }
        if (isset($input['access_code_enabled'])) {
            $out['access_code_enabled'] = (bool) $input['access_code_enabled'];
            if ($out['access_code_enabled'] && empty($out['access_code_hash'])) {
                $out['access_code_enabled'] = false;
                add_settings_error(
                    'aisle_album_messages',
                    'aisle_album_no_code',
                    __('The event access code is not switched on, because no code was entered.', 'aisle-album')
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
        echo '<p>' . esc_html__('Configure the upload limits. These limits are enforced on every upload, including anonymous guest uploads.', 'aisle-album') . '</p>';
        $limit = Aisle_Album_Form::get_server_limit();
        if ($limit < PHP_INT_MAX) {
            echo '<p>' . esc_html(sprintf(
                /* translators: %s: size such as "20 MB" */
                __('Your server currently accepts files of up to %s, whatever is set below. Ask your host to raise this if you need more.', 'aisle-album'),
                Aisle_Album_Form::format_size($limit)
            )) . '</p>';
        }
    }

    /**
     * Render the notification email field.
     *
     * @since    1.0.0
     */
    public function render_notification_email_field() {
        $options = get_option('aisle_album_settings', array());
        $value = isset($options['notification_email']) ? $options['notification_email'] : get_option('admin_email');
        ?>
        <input type="email" id="aisle_album_notification_email" name="aisle_album_settings[notification_email]" value="<?php echo esc_attr($value); ?>" class="regular-text" aria-describedby="aisle_album_notification_email_description">
        <p id="aisle_album_notification_email_description" class="description"><?php esc_html_e('You get an email here when the first new file arrives, and then no more for 15 minutes. Check Wedding Media for files that came in after it.', 'aisle-album'); ?></p>
        <?php
    }

    /**
     * Render the maximum photo size field.
     *
     * @since    1.1.7
     */
    public function render_max_file_size_field() {
        $options = get_option('aisle_album_settings', array());
        $value = isset($options['max_file_size']) ? absint($options['max_file_size']) : 200;
        ?>
        <input type="number" id="aisle_album_max_file_size" name="aisle_album_settings[max_file_size]" value="<?php echo esc_attr($value); ?>" min="1" max="500" class="small-text" aria-describedby="aisle_album_max_file_size_description" required>
        <p id="aisle_album_max_file_size_description" class="description"><?php esc_html_e('Maximum size in megabytes for an uploaded photo (1–500).', 'aisle-album'); ?></p>
        <?php
    }

    /**
     * Render the maximum video size field.
     *
     * @since    1.1.7
     */
    public function render_video_max_size_field() {
        $options = get_option('aisle_album_settings', array());
        $value = isset($options['video_max_size']) ? absint($options['video_max_size']) : 500;
        ?>
        <input type="number" id="aisle_album_video_max_size" name="aisle_album_settings[video_max_size]" value="<?php echo esc_attr($value); ?>" min="1" max="2000" class="small-text" aria-describedby="aisle_album_video_max_size_description" required>
        <p id="aisle_album_video_max_size_description" class="description"><?php esc_html_e('Maximum size in megabytes for an uploaded video (1–2000).', 'aisle-album'); ?></p>
        <?php
    }

    /**
     * Render the maximum files-per-uploader field.
     *
     * @since    1.1.7
     */
    public function render_max_files_field() {
        $options = get_option('aisle_album_settings', array());
        $value = isset($options['max_files']) ? absint($options['max_files']) : 200;
        ?>
        <input type="number" id="aisle_album_max_files" name="aisle_album_settings[max_files]" value="<?php echo esc_attr($value); ?>" min="1" max="1000" class="small-text" aria-describedby="aisle_album_max_files_description" required>
        <p id="aisle_album_max_files_description" class="description"><?php esc_html_e('Maximum number of files a single uploader name may submit (1–1000).', 'aisle-album'); ?></p>
        <?php
    }

    /**
     * Render the site-wide maximum field.
     *
     * @since    1.4.0
     */
    public function render_global_max_uploads_field() {
        $options = get_option('aisle_album_settings', array());
        ?>
        <input type="number" id="aisle_album_global_max_uploads" name="aisle_album_settings[global_max_uploads]" value="<?php echo esc_attr(absint($options['global_max_uploads'] ?? 0)); ?>" min="0" max="100000" class="small-text" aria-describedby="aisle_album_global_max_uploads_description">
        <p id="aisle_album_global_max_uploads_description" class="description"><?php esc_html_e('Maximum number of files from all guests together (0 for no limit).', 'aisle-album'); ?></p>
        <?php
    }

    /**
     * Render the event access code fields.
     *
     * @since    1.4.0
     */
    public function render_access_code_field() {
        $options  = get_option('aisle_album_settings', array());
        $has_code = !empty($options['access_code_hash']);
        ?>
        <input type="hidden" name="aisle_album_settings[access_code_enabled]" value="0">
        <label>
            <input type="checkbox" name="aisle_album_settings[access_code_enabled]" value="1" <?php checked(!empty($options['access_code_enabled'])); ?>>
            <?php esc_html_e('Ask guests for a code before they can upload', 'aisle-album'); ?>
        </label>
        <p>
            <input type="text" name="aisle_album_settings[access_code]" value="" class="regular-text" autocomplete="off" spellcheck="false"
                   aria-label="<?php esc_attr_e('Event access code', 'aisle-album'); ?>"
                   placeholder="<?php echo $has_code ? esc_attr__('Enter a new code to change it', 'aisle-album') : esc_attr__('Enter a code', 'aisle-album'); ?>">
        </p>
        <p class="description"><?php esc_html_e('Capital letters matter. The code is stored scrambled and cannot be shown again, so note it down. Leave this empty to keep the current code.', 'aisle-album'); ?></p>
        <?php
    }
}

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
    const UPLOAD_BLOCK  = 'wedding-photo-uploader/photo-form';
    const GALLERY_BLOCK = 'wedding-photo-uploader/gallery';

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
        add_action('admin_init', array($this, 'maybe_redirect_after_activation'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'handle_create_starter_pages'));
        add_action('admin_init', array($this, 'handle_dismiss_setup'));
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
        add_filter('ajax_query_attachments_args', array($this, 'leave_out_unapproved'));
        add_action('pre_get_posts', array($this, 'leave_out_unapproved_in_list'));
        if (defined('AISLE_ALBUM_FILE')) {
            add_filter('plugin_action_links_' . plugin_basename(AISLE_ALBUM_FILE), array($this, 'add_plugin_action_links'));
        }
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
            'noAction'   => __('Please select a bulk action.', 'aisle-album'),
            'noItems'    => __('Please select at least one item.', 'aisle-album'),
            'copyLink'   => __('Copy Link', 'aisle-album'),
            'copied'     => __('Copied!', 'aisle-album'),
            'copyFailed' => __('Could not copy link. Please copy it manually.', 'aisle-album'),
            'confirm'    => array(
                'approve' => __('Are you sure you want to approve the selected items?', 'aisle-album'),
                'reject'  => __('Are you sure you want to reject the selected items?', 'aisle-album'),
                'delete'  => __('Are you sure you want to delete the selected items? This action cannot be undone.', 'aisle-album'),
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
     * Redirect an administrator to Wedding Media once after single-plugin activation.
     */
    public function maybe_redirect_after_activation() {
        if (!get_transient(Aisle_Album_Activator::ACTIVATION_REDIRECT)) {
            return;
        }
        delete_transient(Aisle_Album_Activator::ACTIVATION_REDIRECT);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checking WordPress core bulk-activation and current page flags.
        $is_bulk = isset($_GET['activate-multi']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checking current admin page slug.
        $page    = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';
        if (!current_user_can('manage_options') || wp_doing_ajax() || is_network_admin()
            || (defined('WP_CLI') && WP_CLI) || $is_bulk || $page === self::PAGE) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
    }

    /**
     * Add Setup and Settings action links on the Plugins screen.
     *
     * @param string[] $links Existing plugin action links.
     * @return string[]
     */
    public function add_plugin_action_links($links) {
        if (!current_user_can('manage_options')) {
            return $links;
        }

        $setup        = $this->get_setup_state();
        $action_links = array();

        if (!$setup['dismissed'] && !$setup['is_complete']) {
            $action_links['setup'] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=' . self::PAGE)),
                esc_html__('Setup', 'aisle-album')
            );
        }

        $action_links['settings'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=' . self::SETTINGS_PAGE)),
            esc_html__('Settings', 'aisle-album')
        );

        return array_merge($action_links, $links);
    }

    /**
     * Return a configured page ID if it points to a published page, or 0 otherwise.
     *
     * @param string $key Setting key ('upload_page_id' or 'gallery_page_id').
     * @return int
     */
    private function get_linked_page_id($key) {
        $settings = get_option('aisle_album_settings', array());
        if (!is_array($settings) || empty($settings[$key])) {
            return 0;
        }
        $page_id = absint($settings[$key]);
        if ($page_id && get_post_type($page_id) === 'page' && get_post_status($page_id) === 'publish') {
            return $page_id;
        }
        return 0;
    }

    /**
     * Find an existing published page containing the given Gutenberg block.
     *
     * @param string $block_name Full block name, e.g. 'wedding-photo-uploader/photo-form'.
     * @return int Matching page ID, or 0 if none found.
     */
    private function find_page_with_block($block_name) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin setup check for existing block pages.
        $candidates = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT 20",
            '%<!-- wp:' . $wpdb->esc_like($block_name) . '%'
        ));

        foreach ((array) $candidates as $post_id) {
            $post_id = (int) $post_id;
            if ($post_id && has_block($block_name, $post_id)) {
                return $post_id;
            }
        }

        return 0;
    }

    /**
     * Build a summary of the current onboarding / setup state.
     *
     * @param int|null $total_uploads Optional total upload count across all statuses.
     * @return array
     */
    public function get_setup_state($total_uploads = null) {
        $settings = get_option('aisle_album_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }

        $upload_page_id  = $this->get_linked_page_id('upload_page_id');
        $gallery_page_id = $this->get_linked_page_id('gallery_page_id');
        $updated         = false;

        // Auto-detect existing published block pages if the host has not explicitly set or cleared them yet.
        if (!$upload_page_id && !array_key_exists('upload_page_id', $settings)) {
            $detected = $this->find_page_with_block(self::UPLOAD_BLOCK);
            if ($detected) {
                $upload_page_id             = $detected;
                $settings['upload_page_id'] = $detected;
                $updated                    = true;
            }
        }
        if (!$gallery_page_id && !array_key_exists('gallery_page_id', $settings)) {
            $detected = $this->find_page_with_block(self::GALLERY_BLOCK);
            if ($detected) {
                $gallery_page_id             = $detected;
                $settings['gallery_page_id'] = $detected;
                $updated                     = true;
            }
        }
        if ($updated) {
            update_option('aisle_album_settings', $settings);
        }

        $pages_ready       = $upload_page_id > 0 && $gallery_page_id > 0;
        $settings_reviewed = !empty($settings['settings_reviewed']);
        $has_uploads       = $total_uploads !== null && $total_uploads > 0;
        $step3_complete    = $upload_page_id > 0 && $has_uploads;

        $completed_steps = ($pages_ready ? 1 : 0) + ($settings_reviewed ? 1 : 0) + ($step3_complete ? 1 : 0);

        return array(
            'upload_page'         => $this->describe_page($upload_page_id),
            'gallery_page'        => $this->describe_page($gallery_page_id),
            'pages_ready'         => $pages_ready,
            'settings_reviewed'   => $settings_reviewed,
            'step3_complete'      => $step3_complete,
            'completed_steps'     => $completed_steps,
            'total_steps'         => 3,
            'is_complete'         => $pages_ready && $settings_reviewed,
            'dismissed'           => !empty($settings['setup_dismissed']),
            'notification_email'  => !empty($settings['notification_email']) ? $settings['notification_email'] : get_option('admin_email'),
            'access_code_enabled' => !empty($settings['access_code_enabled']),
        );
    }

    /**
     * Return display metadata for a linked page, or null when unset/unpublished.
     *
     * @param int $page_id Published page ID.
     * @return array|null
     */
    private function describe_page($page_id) {
        if (!$page_id) {
            return null;
        }
        return array(
            'id'       => $page_id,
            'title'    => get_the_title($page_id),
            'view_url' => (string) get_permalink($page_id),
            'edit_url' => (string) get_edit_post_link($page_id, 'raw'),
        );
    }

    /**
     * Create (or link existing) Upload and Gallery starter pages in one click.
     */
    public function handle_create_starter_pages() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below via check_admin_referer().
        if (!isset($_POST['aisle_album_setup_action']) || $_POST['aisle_album_setup_action'] !== 'create_starter_pages') {
            return;
        }

        $this->require_permission();
        check_admin_referer('aisle_album_create_starter_pages', 'aisle_album_setup_nonce');

        $settings = get_option('aisle_album_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }

        $targets = array(
            'upload_page_id'  => array(
                'block' => self::UPLOAD_BLOCK,
                'title' => __('Share Wedding Photos', 'aisle-album'),
            ),
            'gallery_page_id' => array(
                'block' => self::GALLERY_BLOCK,
                'title' => __('Wedding Photo Gallery', 'aisle-album'),
            ),
        );

        $created = 0;
        $linked  = 0;
        $errors  = 0;

        foreach ($targets as $key => $target) {
            if ($this->get_linked_page_id($key)) {
                continue;
            }

            $existing = $this->find_page_with_block($target['block']);
            if ($existing) {
                $settings[$key] = $existing;
                $linked++;
                continue;
            }

            $page_id = wp_insert_post(array(
                'post_title'   => $target['title'],
                'post_content' => sprintf('<!-- wp:%s /-->', $target['block']),
                'post_status'  => 'publish',
                'post_type'    => 'page',
            ), true);

            if (is_wp_error($page_id) || !$page_id) {
                $errors++;
                continue;
            }

            $settings[$key] = (int) $page_id;
            $created++;
        }

        update_option('aisle_album_settings', $settings);

        if ($errors) {
            $result = 'starter_pages_error';
        } elseif ($created) {
            $result = 'starter_pages_created';
        } elseif ($linked) {
            $result = 'starter_pages_linked';
        } else {
            $result = 'starter_pages_ready';
        }

        $this->redirect('pending', $result);
    }

    /**
     * Dismiss the guided setup checklist from Wedding Media.
     */
    public function handle_dismiss_setup() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below via check_admin_referer().
        if (!isset($_POST['aisle_album_setup_action']) || $_POST['aisle_album_setup_action'] !== 'dismiss_setup') {
            return;
        }

        $this->require_permission();
        check_admin_referer('aisle_album_dismiss_setup', 'aisle_album_dismiss_nonce');

        $settings = get_option('aisle_album_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $settings['setup_dismissed'] = true;
        update_option('aisle_album_settings', $settings);

        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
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
            case 'starter_pages_created':
                $count   = 1;
                $message = __('Starter pages are published and linked. You can preview them below or copy your guest upload link.', 'aisle-album');
                break;
            case 'starter_pages_linked':
                $count   = 1;
                $message = __('Existing Upload and Gallery pages were detected and linked.', 'aisle-album');
                break;
            case 'starter_pages_ready':
                $count   = 1;
                $message = __('Your Upload and Gallery pages are already published and linked.', 'aisle-album');
                break;
            case 'starter_pages_error':
                $type    = 'error';
                $message = __('Could not create one or more starter pages. Please check your permissions and try again.', 'aisle-album');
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
                    ?>
                    <input type="hidden" name="aisle_album_settings[settings_form_submitted]" value="1">
                    <?php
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

        add_settings_section(
            'aisle_album_pages_section',
            __('Pages & Setup', 'aisle-album'),
            array($this, 'render_pages_section_description'),
            'aisle_album_settings_group'
        );

        add_settings_field(
            'aisle_album_upload_page_id',
            __('Upload Page', 'aisle-album'),
            array($this, 'render_upload_page_field'),
            'aisle_album_settings_group',
            'aisle_album_pages_section'
        );

        add_settings_field(
            'aisle_album_gallery_page_id',
            __('Gallery Page', 'aisle-album'),
            array($this, 'render_gallery_page_field'),
            'aisle_album_settings_group',
            'aisle_album_pages_section'
        );

        add_settings_field(
            'aisle_album_show_setup_checklist',
            __('Setup Checklist', 'aisle-album'),
            array($this, 'render_setup_checklist_field'),
            'aisle_album_settings_group',
            'aisle_album_pages_section'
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

        foreach (array('upload_page_id', 'gallery_page_id') as $page_key) {
            if (array_key_exists($page_key, $input)) {
                $page_id = absint($input[$page_key]);
                $out[$page_key] = ($page_id && get_post_type($page_id) === 'page' && get_post_status($page_id) === 'publish')
                    ? $page_id
                    : 0;
            }
        }

        if (isset($input['show_setup_checklist'])) {
            $out['setup_dismissed'] = empty($input['show_setup_checklist']);
        } elseif (isset($input['setup_dismissed'])) {
            $out['setup_dismissed'] = (bool) $input['setup_dismissed'];
        }
        unset($out['show_setup_checklist']);

        if (!empty($input['settings_form_submitted']) || !empty($input['settings_reviewed'])) {
            $out['settings_reviewed'] = true;
        }
        unset($out['settings_form_submitted']);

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

    /**
     * Render the Pages & Setup section description.
     */
    public function render_pages_section_description() {
        echo '<p id="aisle-album-pages">' . esc_html__('Choose the published pages that hold your Wedding Media Uploader and Wedding Media Gallery blocks.', 'aisle-album') . '</p>';
    }

    /**
     * Render the Upload Page selector.
     */
    public function render_upload_page_field() {
        $this->render_page_dropdown_field(
            'upload_page_id',
            'aisle_album_upload_page_id',
            __('Empty galleries link guests to this page when it is published.', 'aisle-album')
        );
    }

    /**
     * Render the Gallery Page selector.
     */
    public function render_gallery_page_field() {
        $this->render_page_dropdown_field(
            'gallery_page_id',
            'aisle_album_gallery_page_id',
            __('Page displaying your approved wedding photos and videos.', 'aisle-album')
        );
    }

    /**
     * Render a published-page dropdown selector with View/Edit links when linked.
     *
     * @param string $key         Option key inside aisle_album_settings.
     * @param string $field_id    HTML id attribute.
     * @param string $description Help text below the selector.
     */
    private function render_page_dropdown_field($key, $field_id, $description) {
        $selected = $this->get_linked_page_id($key);
        wp_dropdown_pages(array(
            'name'              => 'aisle_album_settings[' . $key . ']',
            'id'                => $field_id,
            'selected'          => $selected,
            'show_option_none'  => __('— None —', 'aisle-album'),
            'option_none_value' => '0',
            'post_status'       => array('publish'),
        ));
        if ($selected) {
            $view_url = get_permalink($selected);
            $edit_url = get_edit_post_link($selected, 'raw');
            echo '<p class="wpu-page-links">';
            if ($view_url) {
                printf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url($view_url), esc_html__('View', 'aisle-album'));
            }
            if ($view_url && $edit_url) {
                echo ' &middot; ';
            }
            if ($edit_url) {
                printf('<a href="%s">%s</a>', esc_url($edit_url), esc_html__('Edit', 'aisle-album'));
            }
            echo '</p>';
        }
        echo '<p class="description">' . esc_html($description) . '</p>';
    }

    /**
     * Render the "Show setup checklist" reset toggle.
     */
    public function render_setup_checklist_field() {
        $options = get_option('aisle_album_settings', array());
        $shown   = empty($options['setup_dismissed']);
        ?>
        <input type="hidden" name="aisle_album_settings[show_setup_checklist]" value="0">
        <label>
            <input type="checkbox" name="aisle_album_settings[show_setup_checklist]" value="1" <?php checked($shown); ?>>
            <?php esc_html_e('Show the guided setup checklist on the Wedding Media screen', 'aisle-album'); ?>
        </label>
        <p class="description"><?php esc_html_e('Turn this back on if you dismissed the setup checklist and want to view it again.', 'aisle-album'); ?></p>
        <?php
    }
}

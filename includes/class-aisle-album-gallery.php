<?php
/**
 * The gallery block: shows approved photos and videos.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Gallery {
    /**
     * Names WordPress gives the script and stylesheet listed in blocks/gallery/block.json.
     */
    const EDITOR_SCRIPT  = 'wedding-photo-uploader-gallery-editor-script';
    const STYLE          = 'wedding-photo-uploader-gallery-style';
    const AJAX_ACTION    = 'aisle_album_gallery_page';
    const PAGE_QUERY_ARG = 'aisle_page';
    const DEFAULT_PER_PAGE = 24;
    const MAX_PER_PAGE     = 100;

    /**
     * Allowlisted SQL ORDER BY clauses with deterministic id tie-breakers.
     */
    const SORT_OPTIONS = array(
        'date_desc'     => 'date_uploaded DESC, id DESC',
        'date_asc'      => 'date_uploaded ASC, id ASC',
        'name_asc'      => 'uploader_name ASC, id ASC',
        'name_desc'     => 'uploader_name DESC, id DESC',
        'filename_asc'  => 'filename ASC, id ASC',
        'filename_desc' => 'filename DESC, id DESC',
    );

    public function __construct() {
        add_action('init', array($this, 'register_block'));
        add_action('enqueue_block_editor_assets', array($this, 'add_editor_data'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_early'));
        add_action('wp_ajax_' . self::AJAX_ACTION, array($this, 'handle_gallery_page'));
        add_action('wp_ajax_nopriv_' . self::AJAX_ACTION, array($this, 'handle_gallery_page'));
        add_filter('wp_get_attachment_image_src', array($this, 'leave_out_unapproved'), 10, 2);
    }

    /**
     * Register the gallery block and its front-end assets.
     */
    public function register_block() {
        // Bundled locally: https://github.com/andreknieriem/simplelightbox
        wp_register_style('aisle-album-lightbox', AISLE_ALBUM_URL . 'assets/css/simple-lightbox.min.css', array(), '2.14.3');
        wp_register_script('aisle-album-lightbox', AISLE_ALBUM_URL . 'assets/js/simple-lightbox.min.js', array(), '2.14.3', true);

        wp_register_script('aisle-album-gallery-view', AISLE_ALBUM_URL . 'assets/js/gallery.js', array('jquery', 'aisle-album-lightbox'), AISLE_ALBUM_VERSION, true);

        register_block_type(AISLE_ALBUM_DIR . 'blocks/gallery', array(
            'render_callback' => array($this, 'render_block'),
        ));
    }

    /**
     * Give the editor the site's image sizes.
     */
    public function add_editor_data() {
        $sizes = array();
        foreach (get_intermediate_image_sizes() as $size) {
            $sizes[$size] = $size;
        }
        $sizes['full'] = 'full';

        wp_localize_script(
            self::EDITOR_SCRIPT,
            'aisleAlbumGallery',
            array('imageSizes' => $sizes)
        );
    }

    /**
     * Load styles in the head when the page is known to contain the block.
     * Anywhere else (widgets, templates) render_block() loads them.
     */
    public function enqueue_early() {
        if (is_singular() && has_block('wedding-photo-uploader/gallery')) {
            $this->enqueue_styles();
        }
    }

    private function enqueue_styles() {
        wp_enqueue_style('dashicons');
        wp_enqueue_style('aisle-album-lightbox');
        // The block's own stylesheet; WordPress adds it by itself in most places.
        wp_enqueue_style(self::STYLE);
    }

    /**
     * Render the gallery block.
     */
    public function render_block($attributes) {
        $attributes = $this->sanitize_attributes($attributes);
        $page       = $this->get_requested_page();
        $offset     = ($page - 1) * $attributes['perPage'];
        $result     = $this->get_items($attributes['filterType'], $attributes['sortBy'], $attributes['perPage'], $offset);
        $items      = $result['items'];
        $has_more   = $result['has_more'];

        $this->enqueue_styles();

        if (!$items) {
            return '<p class="no-items wedding-gallery-empty">' . esc_html__('No approved items yet.', 'aisle-album') . '</p>';
        }

        wp_enqueue_script('aisle-album-gallery-view');
        wp_localize_script('aisle-album-gallery-view', 'aisleAlbumGalleryView', array(
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'action'   => self::AJAX_ACTION,
            'pageArg'  => self::PAGE_QUERY_ARG,
            'loadMore' => __('Load more', 'aisle-album'),
            'loading'  => __('Loading…', 'aisle-album'),
            'error'    => __('Could not load more items. Please try again.', 'aisle-album'),
        ));

        $styles = array(
            '--columns: ' . $attributes['columns'],
            '--gutter: ' . $attributes['gutter'] . 'px',
        );
        if ($attributes['backgroundColor']) {
            $styles[] = 'background-color: ' . $attributes['backgroundColor'];
            $styles[] = 'padding: 20px';
        }
        if ($attributes['textColor']) {
            $styles[] = '--text-color: ' . $attributes['textColor'];
        }
        if ($attributes['fontSize']) {
            $styles[] = '--font-size: ' . $attributes['fontSize'] . 'px';
        }
        if ($attributes['borderRadius'] !== null) {
            $styles[] = '--border-radius: ' . $attributes['borderRadius'] . 'px';
        }

        $wrapper = self::get_wrapper_attributes(array(
            'class'                   => 'wedding-gallery-container',
            'style'                   => implode('; ', $styles) . ';',
            'data-page'               => (string) $page,
            'data-per-page'           => (string) $attributes['perPage'],
            'data-filter-type'        => $attributes['filterType'],
            'data-sort-by'            => $attributes['sortBy'],
            'data-image-size'         => $attributes['imageSize'],
            'data-show-uploader-info' => $attributes['showUploaderInfo'] ? '1' : '0',
            'data-has-more'           => $has_more ? '1' : '0',
        ));

        $active_filter = $attributes['filterType'] === 'both' ? 'all' : $attributes['filterType'];
        $next_page     = $page + 1;
        $next_page_url = add_query_arg(self::PAGE_QUERY_ARG, $next_page);
        $items_html    = $this->render_items($items, $attributes);

        ob_start();
        ?>
        <div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes these attributes. ?>>
            <?php if ($attributes['showFilters'] && $this->has_multiple_types($items, $attributes['filterType'], $has_more, $page)): ?>
                <div class="gallery-filters">
                    <button type="button" class="filter-btn<?php echo $active_filter === 'all' ? ' active' : ''; ?>" data-filter="all" aria-pressed="<?php echo $active_filter === 'all' ? 'true' : 'false'; ?>"><?php esc_html_e('All', 'aisle-album'); ?></button>
                    <button type="button" class="filter-btn<?php echo $active_filter === 'photo' ? ' active' : ''; ?>" data-filter="photo" aria-pressed="<?php echo $active_filter === 'photo' ? 'true' : 'false'; ?>"><?php esc_html_e('Photos', 'aisle-album'); ?></button>
                    <button type="button" class="filter-btn<?php echo $active_filter === 'video' ? ' active' : ''; ?>" data-filter="video" aria-pressed="<?php echo $active_filter === 'video' ? 'true' : 'false'; ?>"><?php esc_html_e('Videos', 'aisle-album'); ?></button>
                </div>
            <?php endif; ?>

            <div class="wedding-gallery columns-<?php echo esc_attr($attributes['columns']); ?>">
                <?php echo $items_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_photo() and render_video(). ?>
            </div>

            <p class="no-items wedding-gallery-empty" hidden><?php esc_html_e('No approved items yet.', 'aisle-album'); ?></p>

            <div class="wedding-gallery-pagination"<?php echo $has_more ? '' : ' hidden'; ?>>
                <a href="<?php echo esc_url($next_page_url); ?>"
                   class="wedding-gallery-load-more"
                   data-next-page="<?php echo esc_attr($next_page); ?>">
                    <?php esc_html_e('Load more', 'aisle-album'); ?>
                </a>
            </div>
            <p class="wedding-gallery-status" role="status" aria-live="polite" hidden></p>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render a list of approved media rows into HTML gallery items.
     */
    private function render_items($items, $attributes) {
        ob_start();
        foreach ($items as $item) {
            if ($item->file_type === 'video') {
                $this->render_video($item, $attributes);
            } else {
                $this->render_photo($item, $attributes);
            }
        }
        return ob_get_clean();
    }

    /**
     * Public AJAX endpoint returning one rendered page of gallery items.
     */
    public function handle_gallery_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only endpoint returning approved gallery items.
        $params = array(
            'page'               => isset($_REQUEST['page']) ? wp_unslash($_REQUEST['page']) : 1, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'per_page'           => isset($_REQUEST['per_page']) ? wp_unslash($_REQUEST['per_page']) : self::DEFAULT_PER_PAGE, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'filter_type'        => isset($_REQUEST['filter_type']) ? wp_unslash($_REQUEST['filter_type']) : 'both', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'sort_by'            => isset($_REQUEST['sort_by']) ? wp_unslash($_REQUEST['sort_by']) : 'date_desc', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'image_size'         => isset($_REQUEST['image_size']) ? wp_unslash($_REQUEST['image_size']) : 'medium', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'show_uploader_info' => isset($_REQUEST['show_uploader_info']) ? wp_unslash($_REQUEST['show_uploader_info']) : '1', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        );

        wp_send_json_success($this->get_page_response($params));
    }

    /**
     * Build a validated page payload for AJAX requests.
     *
     * @param array $params Raw request parameters.
     * @return array{html: string, has_more: bool, page: int, count: int}
     */
    public function get_page_response($params) {
        $page        = max(1, (int) ($params['page'] ?? 1));
        $per_page    = $this->sanitize_per_page($params['per_page'] ?? self::DEFAULT_PER_PAGE);
        $filter_type = $this->sanitize_filter_type($params['filter_type'] ?? 'both');
        $sort_by     = $this->sanitize_sort_by($params['sort_by'] ?? 'date_desc');
        $image_size  = $this->sanitize_image_size($params['image_size'] ?? 'medium');
        $show_info   = filter_var($params['show_uploader_info'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $result = $this->get_items($filter_type, $sort_by, $per_page, ($page - 1) * $per_page);
        $html   = $this->render_items($result['items'], array(
            'imageSize'        => $image_size,
            'showUploaderInfo' => $show_info,
        ));

        return array(
            'html'     => $html,
            'has_more' => $result['has_more'],
            'page'     => $page,
            'count'    => count($result['items']),
        );
    }

    /**
     * Read the requested page number from the URL query string for no-JS pagination.
     */
    private function get_requested_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only pagination parameter.
        if (!isset($_GET[self::PAGE_QUERY_ARG])) {
            return 1;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to positive int via absint().
        return max(1, absint(wp_unslash($_GET[self::PAGE_QUERY_ARG])));
    }

    private function render_photo($item, $attributes) {
        $image = wp_get_attachment_image_src($item->image_id, $attributes['imageSize']);
        $full  = wp_get_attachment_image_src($item->image_id, 'full');
        if (!$image || !$full) {
            return;
        }
        if ($attributes['showUploaderInfo']) {
            /* translators: %s: Uploader's name */
            $caption = sprintf(__('Photo by %s', 'aisle-album'), $item->uploader_name);
        } else {
            $caption = __('Wedding photo', 'aisle-album');
        }
        ?>
        <div class="gallery-item photo-item" data-type="photo">
            <a href="<?php echo esc_url($full[0]); ?>" class="gallery-image"
               data-caption="<?php echo esc_attr($attributes['showUploaderInfo'] ? $caption : ''); ?>">
                <img src="<?php echo esc_url($image[0]); ?>"
                     alt="<?php echo esc_attr($caption); ?>"
                     width="<?php echo esc_attr($image[1]); ?>"
                     height="<?php echo esc_attr($image[2]); ?>"
                     loading="lazy">
            </a>
            <?php $this->render_meta($item, $attributes); ?>
        </div>
        <?php
    }

    private function render_video($item, $attributes) {
        $url = wp_get_attachment_url($item->image_id);
        if (!$url) {
            return;
        }
        if ($attributes['showUploaderInfo']) {
            /* translators: %s: Uploader's name */
            $caption = sprintf(__('Video by %s', 'aisle-album'), $item->uploader_name);
        } else {
            $caption = __('Wedding video', 'aisle-album');
        }
        ?>
        <div class="gallery-item video-item" data-type="video">
            <div class="video-container" role="button" tabindex="0"
                 aria-label="<?php echo esc_attr($caption); ?>"
                 data-video-url="<?php echo esc_url($url); ?>"
                 data-caption="<?php echo esc_attr($attributes['showUploaderInfo'] ? $caption : ''); ?>">
                <div class="video-thumbnail">
                    <video data-src="<?php echo esc_url($url); ?>#t=0.1" preload="metadata" muted playsinline tabindex="-1"></video>
                    <div class="video-overlay">
                        <div class="play-button">
                            <i class="dashicons dashicons-controls-play" aria-hidden="true"></i>
                        </div>
                    </div>
                </div>
            </div>
            <?php $this->render_meta($item, $attributes); ?>
        </div>
        <?php
    }

    private function render_meta($item, $attributes) {
        if (!$attributes['showUploaderInfo']) {
            return;
        }
        ?>
        <div class="item-meta">
            <span class="uploader-name"><?php echo esc_html($item->uploader_name); ?></span>
            <span class="upload-date"><?php echo esc_html(mysql2date(get_option('date_format'), $item->date_uploaded)); ?></span>
        </div>
        <?php
    }

    /**
     * Sanitize block attributes.
     */
    private function sanitize_attributes($attributes) {
        return array(
            'columns'          => min(6, max(1, absint($attributes['columns'] ?? 3))),
            'gutter'           => absint($attributes['gutter'] ?? 20),
            'imageSize'        => $this->sanitize_image_size($attributes['imageSize'] ?? 'medium'),
            'showUploaderInfo' => (bool) ($attributes['showUploaderInfo'] ?? true),
            'filterType'       => $this->sanitize_filter_type($attributes['filterType'] ?? 'both'),
            'sortBy'           => $this->sanitize_sort_by($attributes['sortBy'] ?? 'date_desc'),
            'showFilters'      => (bool) ($attributes['showFilters'] ?? true),
            'perPage'          => $this->sanitize_per_page($attributes['perPage'] ?? self::DEFAULT_PER_PAGE),
            'backgroundColor'  => self::sanitize_color($attributes['backgroundColor'] ?? ''),
            'textColor'        => self::sanitize_color($attributes['textColor'] ?? ''),
            'fontSize'         => absint($attributes['fontSize'] ?? 0),
            'borderRadius'     => isset($attributes['borderRadius']) ? absint($attributes['borderRadius']) : null,
        );
    }

    private function sanitize_filter_type($type) {
        $type = is_string($type) ? sanitize_key($type) : 'both';
        if ($type === 'all') {
            return 'both';
        }
        return in_array($type, array('both', 'photo', 'video'), true) ? $type : 'both';
    }

    private function sanitize_sort_by($sort_by) {
        $sort_by = is_string($sort_by) ? sanitize_key($sort_by) : 'date_desc';
        return array_key_exists($sort_by, self::SORT_OPTIONS) ? $sort_by : 'date_desc';
    }

    private function sanitize_per_page($per_page) {
        $value = (int) $per_page;
        if ($value < 1) {
            return self::DEFAULT_PER_PAGE;
        }
        return min(self::MAX_PER_PAGE, $value);
    }

    private function sanitize_image_size($size) {
        $size    = is_string($size) ? sanitize_text_field($size) : 'medium';
        $allowed = array_merge(get_intermediate_image_sizes(), array('full'));
        return in_array($size, $allowed, true) ? $size : 'medium';
    }

    /**
     * Get a block's HTML attributes. Newer WordPress versions drop colours written as
     * rgb() or hsl() from them, which the blocks have checked already.
     */
    public static function get_wrapper_attributes($attributes) {
        $allow = function ($allowed, $declaration) {
            return $allowed || preg_match('/^\s*(background-color|color|--text-color)\s*:\s*(rgb|hsl)a?\([\w\s.,%\/+-]+\)\s*$/i', $declaration);
        };
        add_filter('safecss_filter_attr_allow_css', $allow, 10, 2);
        $html = get_block_wrapper_attributes($attributes);
        remove_filter('safecss_filter_attr_allow_css', $allow, 10);
        return $html;
    }

    /**
     * Allow hex, rgb(), hsl(), var() and named colours; nothing that could end the declaration.
     */
    public static function sanitize_color($color) {
        return is_string($color) && preg_match('/^[#a-z0-9(),.%\s\/-]+$/i', $color) ? $color : '';
    }

    /**
     * Get one bounded page of approved items, filtered and sorted in SQL.
     *
     * Fetches one extra row (LIMIT + 1) to detect whether additional pages exist
     * without running a separate COUNT(*) query.
     *
     * @param string $type    'both', 'photo', or 'video'.
     * @param string $sort_by One of self::SORT_OPTIONS keys.
     * @param int    $limit   Maximum number of items to return.
     * @param int    $offset  Zero-based row offset.
     * @return array{items: array, has_more: bool}
     */
    public function get_items($type = 'both', $sort_by = 'date_desc', $limit = self::DEFAULT_PER_PAGE, $offset = 0) {
        global $wpdb;

        $type        = $this->sanitize_filter_type($type);
        $sort_by     = $this->sanitize_sort_by($sort_by);
        $order_by    = self::SORT_OPTIONS[$sort_by];
        $limit       = $this->sanitize_per_page($limit);
        $offset      = max(0, (int) $offset);
        $query_limit = $limit + 1;
        $table       = $wpdb->prefix . 'aisle_album_uploads';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix, ORDER BY is allowlisted, and approvals must show at once.
        if ($type !== 'both') {
            $sql = $wpdb->prepare(
                "SELECT id, image_id, uploader_name, filename, date_uploaded, file_type
                 FROM {$table}
                 WHERE status = 'approved' AND file_type = %s
                 ORDER BY {$order_by}
                 LIMIT %d OFFSET %d",
                $type,
                $query_limit,
                $offset
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT id, image_id, uploader_name, filename, date_uploaded, file_type
                 FROM {$table}
                 WHERE status = 'approved'
                 ORDER BY {$order_by}
                 LIMIT %d OFFSET %d",
                $query_limit,
                $offset
            );
        }

        $rows = $wpdb->get_results($sql);
        // phpcs:enable

        $rows     = is_array($rows) ? $rows : array();
        $has_more = count($rows) > $limit;
        if ($has_more) {
            $rows = array_slice($rows, 0, $limit);
        }

        // Prime attachment post caches only for the bounded page of items.
        $image_ids = array_values(array_filter(array_map('intval', wp_list_pluck($rows, 'image_id'))));
        if ($image_ids) {
            _prime_post_caches($image_ids, false, true);
        }

        // An item that is being rejected right now already has its new, private address. The
        // media may be gone if it was deleted while this plugin was not active.
        $items = array_values(array_filter($rows, function ($item) {
            return get_post($item->image_id) && !get_post_meta($item->image_id, Aisle_Album_Media::UNAPPROVED, true);
        }));

        return array(
            'items'    => $items,
            'has_more' => $has_more,
        );
    }

    /**
     * Check whether the gallery contains more than one approved media type,
     * avoiding an extra query when the current page already proves the answer.
     */
    private function has_multiple_types($items, $filter_type, $has_more, $page) {
        $types = array_values(array_unique(wp_list_pluck($items, 'file_type')));
        if (count($types) > 1) {
            return true;
        }
        if ($filter_type !== 'both' || (!$has_more && $page === 1) || !$types) {
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'aisle_album_uploads';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from $wpdb->prefix and the query checks existence of another approved file type.
        $other = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$table} WHERE status = 'approved' AND file_type != %s LIMIT 1",
                $types[0]
            )
        );
        // phpcs:enable
        return !empty($other);
    }

    /**
     * Keep the address of a rejected photo off the site's pages, for example where it was
     * chosen as the featured image of a post before. In the dashboard, moderators need it.
     */
    public function leave_out_unapproved($image, $attachment_id) {
        return !is_admin() && get_post_meta($attachment_id, Aisle_Album_Media::UNAPPROVED, true) ? false : $image;
    }
}

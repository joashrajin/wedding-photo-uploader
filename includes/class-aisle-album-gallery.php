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
    const EDITOR_SCRIPT    = 'wedding-photo-uploader-gallery-editor-script';
    const STYLE            = 'wedding-photo-uploader-gallery-style';
    const AJAX_ACTION      = 'aisle_album_gallery_page';
    const DEFAULT_PER_PAGE = 24;
    const MIN_PER_PAGE     = 6;
    const MAX_PER_PAGE     = 100;

    /**
     * Whether front-end script data has already been localized on this request.
     */
    private $script_localized = false;

    public function __construct() {
        add_action('init', array($this, 'register_block'));
        add_action('enqueue_block_editor_assets', array($this, 'add_editor_data'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_early'));
        add_action('wp_ajax_' . self::AJAX_ACTION, array($this, 'handle_gallery_page'));
        add_action('wp_ajax_nopriv_' . self::AJAX_ACTION, array($this, 'handle_gallery_page'));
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

    private function enqueue_view_script() {
        wp_enqueue_script('aisle-album-gallery-view');
        if ($this->script_localized) {
            return;
        }
        $this->script_localized = true;
        wp_localize_script('aisle-album-gallery-view', 'aisleAlbumGalleryView', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action'  => self::AJAX_ACTION,
            'i18n'    => array(
                /* translators: 1: number of loaded items, 2: total number of items */
                'showing'                   => __('Showing %1$d of %2$d', 'aisle-album'),
                'loadMore'                  => __('Load more', 'aisle-album'),
                'loading'                   => __('Loading…', 'aisle-album'),
                'loadError'                 => __('Could not load more items. Please try again.', 'aisle-album'),
                /* translators: 1: number of newly loaded items, 2: loaded count, 3: total count */
                'loadedAnnouncement'        => __('Loaded %1$d more items. Showing %2$d of %3$d.', 'aisle-album'),
                /* translators: 1: loaded count, 2: total count */
                'filteredAnnouncement'      => __('Showing %1$d of %2$d items.', 'aisle-album'),
                'emptyFilter'               => __('No matching items found.', 'aisle-album'),
                'previewUnavailable'        => __('Preview unavailable', 'aisle-album'),
                'playbackErrorTitle'        => __('This browser cannot play this video', 'aisle-album'),
                /* translators: %s: video format such as MOV or AVI */
                'playbackErrorHelper'       => __('%s videos from some phones need to be downloaded to watch on this device.', 'aisle-album'),
                'playbackErrorHelperGeneric' => __('This video needs to be downloaded to watch on this device.', 'aisle-album'),
                'downloadVideo'             => __('Download video', 'aisle-album'),
                'close'                     => __('Close', 'aisle-album'),
            ),
        ));
    }

    /**
     * Render the gallery block.
     */
    public function render_block($attributes) {
        $attributes = $this->sanitize_attributes($attributes);
        $result     = $this->get_items($attributes['filterType'], $attributes['sortBy'], 1, $attributes['perPage']);
        $items      = $result['items'];
        $total      = $result['total'];

        $this->enqueue_styles();

        if (!$items || $total === 0) {
            return '<p class="no-items wedding-gallery-empty">' . esc_html__('No approved items yet.', 'aisle-album') . '</p>';
        }

        $this->enqueue_view_script();

        $loaded        = count($items);
        $has_more      = $loaded < $total;
        $active_filter = $attributes['filterType'] === 'both' ? 'all' : $attributes['filterType'];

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
            'data-per-page'           => (string) $attributes['perPage'],
            'data-sort-by'            => $attributes['sortBy'],
            'data-image-size'         => $attributes['imageSize'],
            'data-show-uploader-info' => $attributes['showUploaderInfo'] ? '1' : '0',
            'data-filter-type'        => $active_filter,
            'data-page'               => '1',
            'data-loaded'             => (string) $loaded,
            'data-total'              => (string) $total,
        ));

        ob_start();
        ?>
        <div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes these attributes. ?>>
            <?php if ($attributes['showFilters']): ?>
                <div class="gallery-filters">
                    <button type="button" class="filter-btn<?php echo $active_filter === 'all' ? ' active' : ''; ?>" data-filter="all" aria-pressed="<?php echo $active_filter === 'all' ? 'true' : 'false'; ?>"><?php esc_html_e('All', 'aisle-album'); ?></button>
                    <button type="button" class="filter-btn<?php echo $active_filter === 'photo' ? ' active' : ''; ?>" data-filter="photo" aria-pressed="<?php echo $active_filter === 'photo' ? 'true' : 'false'; ?>"><?php esc_html_e('Photos', 'aisle-album'); ?></button>
                    <button type="button" class="filter-btn<?php echo $active_filter === 'video' ? ' active' : ''; ?>" data-filter="video" aria-pressed="<?php echo $active_filter === 'video' ? 'true' : 'false'; ?>"><?php esc_html_e('Videos', 'aisle-album'); ?></button>
                </div>
            <?php endif; ?>

            <div class="wedding-gallery columns-<?php echo esc_attr($attributes['columns']); ?>">
                <?php $this->render_items($items, $attributes); ?>
            </div>

            <div class="wedding-gallery-pagination"<?php echo $has_more ? '' : ' hidden'; ?>>
                <p class="wedding-gallery-count">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: 1: number of loaded items, 2: total number of items */
                        __('Showing %1$d of %2$d', 'aisle-album'),
                        $loaded,
                        $total
                    ));
                    ?>
                </p>
                <button type="button" class="wedding-gallery-load-more"<?php echo $has_more ? '' : ' hidden'; ?>>
                    <?php esc_html_e('Load more', 'aisle-album'); ?>
                </button>
            </div>

            <div class="wedding-gallery-status screen-reader-text" role="status" aria-live="polite"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Public AJAX endpoint returning the next batch of approved gallery items.
     */
    public function handle_gallery_page() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public read-only gallery endpoint; returns only approved items.
        $raw_page   = isset($_GET['page']) ? absint(wp_unslash($_GET['page'])) : 1;
        $raw_limit  = isset($_GET['per_page']) ? absint(wp_unslash($_GET['per_page'])) : self::DEFAULT_PER_PAGE;
        $raw_filter = isset($_GET['filter_type']) ? sanitize_key(wp_unslash($_GET['filter_type'])) : 'both';
        $raw_sort   = isset($_GET['sort_by']) ? sanitize_key(wp_unslash($_GET['sort_by'])) : 'date_desc';
        $raw_size   = isset($_GET['image_size']) ? sanitize_text_field(wp_unslash($_GET['image_size'])) : 'medium';
        $raw_info   = isset($_GET['show_uploader_info']) ? sanitize_text_field(wp_unslash($_GET['show_uploader_info'])) : '1';
        // phpcs:enable

        $page        = max(1, $raw_page);
        $per_page    = min(self::MAX_PER_PAGE, max(self::MIN_PER_PAGE, $raw_limit ?: self::DEFAULT_PER_PAGE));
        $filter_type = $raw_filter === 'all' ? 'both' : $raw_filter;
        if (!in_array($filter_type, array('both', 'photo', 'video'), true)) {
            $filter_type = 'both';
        }

        $allowed_sizes = get_intermediate_image_sizes();
        $allowed_sizes[] = 'full';
        $image_size = in_array($raw_size, $allowed_sizes, true) ? $raw_size : 'medium';

        $show_uploader_info = !in_array(strtolower($raw_info), array('0', 'false', ''), true);

        $render_attributes = array(
            'imageSize'        => $image_size,
            'showUploaderInfo' => $show_uploader_info,
        );

        $result = $this->get_items($filter_type, $raw_sort, $page, $per_page);
        $items  = $result['items'];
        $total  = $result['total'];

        ob_start();
        $this->render_items($items, $render_attributes);
        $html = ob_get_clean();

        $batch_count = count($items);
        $loaded      = min($total, (($page - 1) * $per_page) + $batch_count);
        $has_more    = $batch_count > 0 && $loaded < $total;

        wp_send_json_success(array(
            'html'    => $html,
            'page'    => $page,
            'perPage' => $per_page,
            'count'   => $batch_count,
            'loaded'  => $loaded,
            'total'   => $total,
            'hasMore' => $has_more,
        ));
    }

    private function render_items($items, $attributes) {
        foreach ($items as $item) {
            if ($item->file_type === 'video') {
                $this->render_video($item, $attributes);
            } else {
                $this->render_photo($item, $attributes);
            }
        }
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

        $date_label    = !empty($item->date_uploaded) ? mysql2date(get_option('date_format'), $item->date_uploaded) : '';
        $modal_caption = '';
        if ($attributes['showUploaderInfo']) {
            $modal_caption = $date_label ? sprintf('%1$s · %2$s', $caption, $date_label) : $caption;
        }

        $source_name = !empty($item->filename) ? $item->filename : (string) wp_parse_url($url, PHP_URL_PATH);
        $raw_ext     = strtoupper((string) pathinfo($source_name, PATHINFO_EXTENSION));
        $format      = preg_match('/^[A-Z0-9]{2,6}$/', $raw_ext) ? $raw_ext : 'VIDEO';
        $filename    = !empty($item->filename) ? $item->filename : wp_basename((string) wp_parse_url($url, PHP_URL_PATH));
        ?>
        <div class="gallery-item video-item" data-type="video">
            <div class="video-container" role="button" tabindex="0"
                 aria-label="<?php echo esc_attr($caption); ?>"
                 data-video-url="<?php echo esc_url($url); ?>"
                 data-video-format="<?php echo esc_attr($format); ?>"
                 data-video-filename="<?php echo esc_attr($filename); ?>"
                 data-caption="<?php echo esc_attr($modal_caption); ?>">
                <div class="video-thumbnail">
                    <video preload="none" data-video-src="<?php echo esc_url($url); ?>#t=0.1" muted playsinline tabindex="-1"></video>
                    <span class="video-format-badge" aria-hidden="true"><?php echo esc_html($format); ?></span>
                    <div class="video-overlay">
                        <div class="play-button">
                            <i class="dashicons dashicons-controls-play" aria-hidden="true"></i>
                        </div>
                        <span class="video-fallback-label" hidden><?php esc_html_e('Preview unavailable', 'aisle-album'); ?></span>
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
        $types = array('both', 'photo', 'video');
        $type  = $attributes['filterType'] ?? 'both';

        return array(
            'columns'          => min(6, max(1, absint($attributes['columns'] ?? 3))),
            'gutter'           => absint($attributes['gutter'] ?? 20),
            'imageSize'        => sanitize_text_field($attributes['imageSize'] ?? 'medium'),
            'showUploaderInfo' => (bool) ($attributes['showUploaderInfo'] ?? true),
            'filterType'       => in_array($type, $types, true) ? $type : 'both',
            'sortBy'           => sanitize_key($attributes['sortBy'] ?? 'date_desc'),
            'showFilters'      => (bool) ($attributes['showFilters'] ?? true),
            'perPage'          => min(self::MAX_PER_PAGE, max(self::MIN_PER_PAGE, absint($attributes['perPage'] ?? self::DEFAULT_PER_PAGE))),
            'backgroundColor'  => self::sanitize_color($attributes['backgroundColor'] ?? ''),
            'textColor'        => self::sanitize_color($attributes['textColor'] ?? ''),
            'fontSize'         => absint($attributes['fontSize'] ?? 0),
            'borderRadius'     => isset($attributes['borderRadius']) ? absint($attributes['borderRadius']) : null,
        );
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
     * Return a safe SQL ORDER BY expression for a sort key.
     */
    private static function get_order_by($sort_by) {
        $map = array(
            'date_desc'     => 'u.date_uploaded DESC, u.id DESC',
            'date_asc'      => 'u.date_uploaded ASC, u.id ASC',
            'name_asc'      => 'u.uploader_name ASC, u.id ASC',
            'name_desc'     => 'u.uploader_name DESC, u.id DESC',
            'filename_asc'  => 'u.filename ASC, u.id ASC',
            'filename_desc' => 'u.filename DESC, u.id DESC',
        );
        return $map[$sort_by] ?? $map['date_desc'];
    }

    /**
     * Get a paginated batch of approved items and the total matching count.
     *
     * @return array{items: object[], total: int}
     */
    private function get_items($type, $sort_by, $page = 1, $per_page = self::DEFAULT_PER_PAGE) {
        global $wpdb;

        $table    = $wpdb->prefix . 'aisle_album_uploads';
        $page     = max(1, absint($page));
        $per_page = min(self::MAX_PER_PAGE, max(self::MIN_PER_PAGE, absint($per_page)));
        $offset   = ($page - 1) * $per_page;
        $order_by = self::get_order_by($sort_by);

        $where  = "WHERE u.status = 'approved' AND hidden.meta_id IS NULL";
        $params = array(Aisle_Album_Media::UNAPPROVED);

        if ($type === 'photo' || $type === 'video') {
            $where   .= ' AND u.file_type = %s';
            $params[] = $type;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin's own table; $order_by and $where are fixed/allowlisted strings.
        $count_sql = "SELECT COUNT(*)
            FROM {$table} u
            LEFT JOIN {$wpdb->postmeta} hidden
                ON hidden.post_id = u.image_id AND hidden.meta_key = %s
            {$where}";
        $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $params));

        if ($total === 0) {
            return array('items' => array(), 'total' => 0);
        }

        $items_sql = "SELECT u.id, u.image_id, u.uploader_name, u.filename, u.date_uploaded, u.file_type
            FROM {$table} u
            LEFT JOIN {$wpdb->postmeta} hidden
                ON hidden.post_id = u.image_id AND hidden.meta_key = %s
            {$where}
            ORDER BY {$order_by}
            LIMIT %d OFFSET %d";
        $items_params = array_merge($params, array($per_page, $offset));
        $items        = $wpdb->get_results($wpdb->prepare($items_sql, $items_params));
        // phpcs:enable

        if (!is_array($items)) {
            $items = array();
        }

        if ($items) {
            // Prime only the attachments in this page batch.
            _prime_post_caches(array_map('intval', wp_list_pluck($items, 'image_id')), false, true);
        }

        return array(
            'items' => $items,
            'total' => $total,
        );
    }
}

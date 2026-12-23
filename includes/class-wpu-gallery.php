<?php
/**
 * The gallery block: shows approved photos and videos.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

class Wedding_Photo_Uploader_Gallery {
    public function __construct() {
        add_action('init', array($this, 'register_block'));
        add_action('enqueue_block_editor_assets', array($this, 'add_editor_data'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_early'));
    }

    /**
     * Register the gallery block and its front-end assets.
     */
    public function register_block() {
        // Bundled locally: https://github.com/andreknieriem/simplelightbox
        wp_register_style('wedding-photo-uploader-lightbox', WEDDING_PHOTO_UPLOADER_URL . 'assets/css/simple-lightbox.min.css', array(), '2.14.3');
        wp_register_script('wedding-photo-uploader-lightbox', WEDDING_PHOTO_UPLOADER_URL . 'assets/js/simple-lightbox.min.js', array(), '2.14.3', true);

        wp_register_script('wedding-photo-uploader-gallery-view', WEDDING_PHOTO_UPLOADER_URL . 'assets/js/gallery.js', array('jquery', 'wedding-photo-uploader-lightbox'), WEDDING_PHOTO_UPLOADER_VERSION, true);

        register_block_type(WEDDING_PHOTO_UPLOADER_DIR . 'blocks/gallery', array(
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
            generate_block_asset_handle('wedding-photo-uploader/gallery', 'editorScript'),
            'weddingPhotoUploaderGallery',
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
        wp_enqueue_style('wedding-photo-uploader-lightbox');
        // The block's own stylesheet; WordPress adds it by itself in most places.
        wp_enqueue_style(generate_block_asset_handle('wedding-photo-uploader/gallery', 'style'));
    }

    /**
     * Render the gallery block.
     */
    public function render_block($attributes) {
        $attributes = $this->sanitize_attributes($attributes);
        $items      = $this->get_items($attributes['filterType'], $attributes['sortBy']);

        $this->enqueue_styles();

        if (!$items) {
            return '<p class="no-items">' . esc_html__('No approved items yet.', 'wedding-photo-uploader') . '</p>';
        }

        wp_enqueue_script('wedding-photo-uploader-gallery-view');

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
            'class' => 'wedding-gallery-container',
            'style' => implode('; ', $styles) . ';',
        ));

        ob_start();
        ?>
        <div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes these attributes. ?>>
            <?php if ($attributes['showFilters']): ?>
                <div class="gallery-filters">
                    <button type="button" class="filter-btn active" data-filter="all" aria-pressed="true"><?php esc_html_e('All', 'wedding-photo-uploader'); ?></button>
                    <button type="button" class="filter-btn" data-filter="photo" aria-pressed="false"><?php esc_html_e('Photos', 'wedding-photo-uploader'); ?></button>
                    <button type="button" class="filter-btn" data-filter="video" aria-pressed="false"><?php esc_html_e('Videos', 'wedding-photo-uploader'); ?></button>
                </div>
            <?php endif; ?>

            <div class="wedding-gallery columns-<?php echo esc_attr($attributes['columns']); ?>">
                <?php
                foreach ($items as $item) {
                    if ($item->file_type === 'video') {
                        $this->render_video($item, $attributes);
                    } else {
                        $this->render_photo($item, $attributes);
                    }
                }
                ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_photo($item, $attributes) {
        $image = wp_get_attachment_image_src($item->image_id, $attributes['imageSize']);
        $full  = wp_get_attachment_image_src($item->image_id, 'full');
        if (!$image || !$full) {
            return;
        }
        if ($attributes['showUploaderInfo']) {
            /* translators: %s: Uploader's name */
            $caption = sprintf(__('Photo by %s', 'wedding-photo-uploader'), $item->uploader_name);
        } else {
            $caption = __('Wedding photo', 'wedding-photo-uploader');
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
            $caption = sprintf(__('Video by %s', 'wedding-photo-uploader'), $item->uploader_name);
        } else {
            $caption = __('Wedding video', 'wedding-photo-uploader');
        }
        ?>
        <div class="gallery-item video-item" data-type="video">
            <div class="video-container" role="button" tabindex="0"
                 aria-label="<?php echo esc_attr($caption); ?>"
                 data-video-url="<?php echo esc_url($url); ?>"
                 data-caption="<?php echo esc_attr($attributes['showUploaderInfo'] ? $caption : ''); ?>">
                <div class="video-thumbnail">
                    <video src="<?php echo esc_url($url); ?>#t=0.1" preload="metadata" muted playsinline tabindex="-1"></video>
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
     * Get approved items, filtered and sorted.
     */
    private function get_items($type, $sort_by) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; approvals must show at once.
        $items = $wpdb->get_results("SELECT id, image_id, uploader_name, filename, date_uploaded, file_type FROM {$wpdb->prefix}wedding_photos WHERE status = 'approved'");

        if ($type !== 'both') {
            $items = array_filter($items, function ($item) use ($type) {
                return $item->file_type === $type;
            });
        }

        $columns = array('date' => 'date_uploaded', 'name' => 'uploader_name', 'filename' => 'filename');
        list($field, $direction) = array_pad(explode('_', $sort_by), 2, 'desc');
        $column = $columns[$field] ?? 'date_uploaded';
        $sign   = $direction === 'asc' ? 1 : -1;
        usort($items, function ($a, $b) use ($column, $sign) {
            $order = strnatcasecmp($a->$column, $b->$column);
            return $sign * ($order ? $order : $a->id - $b->id);
        });

        // Load all attachments in one query instead of one per item.
        _prime_post_caches(array_map('intval', wp_list_pluck($items, 'image_id')), false, true);

        return $items;
    }
}

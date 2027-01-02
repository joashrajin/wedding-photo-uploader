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
    const EDITOR_SCRIPT = 'wedding-photo-uploader-gallery-editor-script';
    const STYLE         = 'wedding-photo-uploader-gallery-style';

    public function __construct() {
        add_action('init', array($this, 'register_block'));
        add_action('enqueue_block_editor_assets', array($this, 'add_editor_data'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_early'));
        add_filter('wp_get_attachment_image_src', array($this, 'leave_out_unapproved'), 10, 2);
    }

    /**
     * Register the gallery block and its front-end assets.
     */
    public function register_block() {
        wp_register_script('aisle-album-gallery-view', AISLE_ALBUM_URL . 'assets/js/gallery.js', array('jquery'), AISLE_ALBUM_VERSION, true);

        wp_localize_script(
            'aisle-album-gallery-view',
            'aisleAlbumGalleryView',
            array(
                'dialogLabel'          => __('Media viewer', 'aisle-album'),
                'close'                => __('Close', 'aisle-album'),
                'previous'             => __('Previous item', 'aisle-album'),
                'next'                 => __('Next item', 'aisle-album'),
                'download'             => __('Download', 'aisle-album'),
                /* translators: 1: current item number, 2: total items */
                'position'             => __('%1$d of %2$d', 'aisle-album'),
                /* translators: 1: current item number, 2: total items */
                'positionAnnouncement' => __('Item %1$d of %2$d', 'aisle-album'),
            )
        );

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
        // The block's own stylesheet; WordPress adds it by itself in most places.
        wp_enqueue_style(self::STYLE);
    }

    /**
     * Render the gallery block.
     */
    public function render_block($attributes) {
        $attributes = $this->sanitize_attributes($attributes);
        $items      = $this->get_items($attributes['filterType'], $attributes['sortBy']);

        $this->enqueue_styles();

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

        $renderable  = array();
        $photo_count = 0;
        $video_count = 0;

        foreach ($items as $item) {
            if ($item->file_type === 'video') {
                $url = wp_get_attachment_url($item->image_id);
                if (!$url) {
                    continue;
                }
                $renderable[] = array(
                    'type' => 'video',
                    'item' => $item,
                    'url'  => $url,
                );
                $video_count++;
            } else {
                $image = wp_get_attachment_image_src($item->image_id, $attributes['imageSize']);
                $full  = wp_get_attachment_image_src($item->image_id, 'full');
                if (!$image || !$full) {
                    continue;
                }
                $renderable[] = array(
                    'type'  => 'photo',
                    'item'  => $item,
                    'image' => $image,
                    'full'  => $full,
                );
                $photo_count++;
            }
        }

        $total_count = $photo_count + $video_count;

        if ($total_count === 0) {
            ob_start();
            ?>
            <div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes these attributes. ?>>
                <div class="no-items wedding-gallery-empty">
                    <p><?php esc_html_e('No wedding memories have been shared yet. Check back soon!', 'aisle-album'); ?></p>
                </div>
            </div>
            <?php
            return ob_get_clean();
        }

        wp_enqueue_script('aisle-album-gallery-view');

        $show_filters = $attributes['showFilters']
            && $attributes['filterType'] === 'both'
            && $photo_count > 0
            && $video_count > 0;

        ob_start();
        ?>
        <div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes these attributes. ?>>
            <?php if ($show_filters): ?>
                <div class="gallery-filters">
                    <button type="button" class="filter-btn active" data-filter="all" aria-pressed="true"><?php
                        /* translators: %d: Total number of gallery items */
                        echo esc_html(sprintf(__('All (%d)', 'aisle-album'), $total_count));
                    ?></button>
                    <button type="button" class="filter-btn" data-filter="photo" aria-pressed="false"><?php
                        /* translators: %d: Number of photos */
                        echo esc_html(sprintf(__('Photos (%d)', 'aisle-album'), $photo_count));
                    ?></button>
                    <button type="button" class="filter-btn" data-filter="video" aria-pressed="false"><?php
                        /* translators: %d: Number of videos */
                        echo esc_html(sprintf(__('Videos (%d)', 'aisle-album'), $video_count));
                    ?></button>
                </div>
            <?php endif; ?>

            <div class="wedding-gallery columns-<?php echo esc_attr($attributes['columns']); ?>">
                <?php
                foreach ($renderable as $entry) {
                    if ($entry['type'] === 'video') {
                        $this->render_video($entry['item'], $attributes, $entry['url']);
                    } else {
                        $this->render_photo($entry['item'], $attributes, $entry['image'], $entry['full']);
                    }
                }
                ?>
            </div>

            <?php if ($show_filters): ?>
                <div class="wedding-gallery-empty wedding-gallery-filter-empty" role="status" hidden>
                    <p><?php esc_html_e('No items match this filter.', 'aisle-album'); ?></p>
                    <button type="button" class="gallery-filter-reset"><?php esc_html_e('Show all', 'aisle-album'); ?></button>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_photo($item, $attributes, $image = null, $full = null) {
        if ($image === null) {
            $image = wp_get_attachment_image_src($item->image_id, $attributes['imageSize']);
        }
        if ($full === null) {
            $full = wp_get_attachment_image_src($item->image_id, 'full');
        }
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
               data-caption="<?php echo esc_attr($attributes['showUploaderInfo'] ? $caption : ''); ?>"
               data-filename="<?php echo esc_attr($item->filename ?? ''); ?>">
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

    private function render_video($item, $attributes, $url = null) {
        if ($url === null) {
            $url = wp_get_attachment_url($item->image_id);
        }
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
                 data-caption="<?php echo esc_attr($attributes['showUploaderInfo'] ? $caption : ''); ?>"
                 data-filename="<?php echo esc_attr($item->filename ?? ''); ?>">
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
        $items = $wpdb->get_results("SELECT id, image_id, uploader_name, filename, date_uploaded, file_type FROM {$wpdb->prefix}aisle_album_uploads WHERE status = 'approved'");

        if ($type !== 'both') {
            $items = array_filter($items, function ($item) use ($type) {
                return $item->file_type === $type;
            });
        }

        $columns = array('date' => 'date_uploaded', 'name' => 'uploader_name', 'filename' => 'filename');
        list($field, $direction) = array_pad(explode('_', $sort_by), 2, 'desc');
        $column = $columns[$field] ?? 'date_uploaded';
        $sign   = $direction === 'asc' ? 1 : -1;
        foreach ($items as $item) {
            // So that Élodie comes before Zoe, and анна before Борис.
            $item->sort_key = remove_accents($item->$column);
            $item->sort_key = function_exists('mb_strtolower') ? mb_strtolower($item->sort_key, 'UTF-8') : strtolower($item->sort_key);
        }
        usort($items, function ($a, $b) use ($sign) {
            $order = strnatcmp($a->sort_key, $b->sort_key);
            return $sign * ($order ? $order : $a->id - $b->id);
        });

        // Load all attachments in one query instead of one per item.
        _prime_post_caches(array_map('intval', wp_list_pluck($items, 'image_id')), false, true);

        // An item that is being rejected right now already has its new, private address. The
        // media may be gone if it was deleted while this plugin was not active.
        return array_filter($items, function ($item) {
            return get_post($item->image_id) && !get_post_meta($item->image_id, Aisle_Album_Media::UNAPPROVED, true);
        });
    }

    /**
     * Keep the address of a rejected photo off the site's pages, for example where it was
     * chosen as the featured image of a post before. In the dashboard, moderators need it.
     */
    public function leave_out_unapproved($image, $attachment_id) {
        return !is_admin() && get_post_meta($attachment_id, Aisle_Album_Media::UNAPPROVED, true) ? false : $image;
    }
}

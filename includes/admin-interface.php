<?php
/**
 * Moderation screen. Included by Aisle_Album_Admin::render_admin_page(),
 * which checks permissions; actions are handled earlier, on admin_init.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

global $wpdb;

$aisle_album_tabs = array(
    'pending'  => array('label' => __('Pending', 'aisle-album'), 'empty' => __('Nothing is waiting for review.', 'aisle-album')),
    'approved' => array('label' => __('Approved', 'aisle-album'), 'empty' => __('No approved media.', 'aisle-album')),
    'rejected' => array('label' => __('Rejected', 'aisle-album'), 'empty' => __('No rejected media.', 'aisle-album')),
);

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view filters and pagination.
$aisle_album_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
if (!isset($aisle_album_tabs[$aisle_album_tab])) {
    $aisle_album_tab = 'pending';
}

$aisle_album_media_type = isset($_GET['media_type']) ? sanitize_key(wp_unslash($_GET['media_type'])) : '';
if (!in_array($aisle_album_media_type, array('photo', 'video'), true)) {
    $aisle_album_media_type = '';
}

$aisle_album_search = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
$aisle_album_paged  = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
// phpcs:enable

$aisle_album_per_page = (int) apply_filters('aisle_album_per_page', self::PER_PAGE);
if ($aisle_album_per_page < 1) {
    $aisle_album_per_page = self::PER_PAGE;
}

$aisle_album_where  = array('status = %s');
$aisle_album_params = array($aisle_album_tab);

if ($aisle_album_media_type !== '') {
    $aisle_album_where[]  = 'file_type = %s';
    $aisle_album_params[] = $aisle_album_media_type;
}

if ($aisle_album_search !== '') {
    $aisle_album_like     = '%' . $wpdb->esc_like($aisle_album_search) . '%';
    $aisle_album_where[]  = '(uploader_name LIKE %s OR filename LIKE %s)';
    $aisle_album_params[] = $aisle_album_like;
    $aisle_album_params[] = $aisle_album_like;
}

$aisle_album_where_sql = implode(' AND ', $aisle_album_where);

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The plugin's own table; all dynamic values are prepared.
$aisle_album_counts      = $this->get_status_counts();
$aisle_album_total_items = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$wpdb->prefix}aisle_album_uploads WHERE {$aisle_album_where_sql}",
    $aisle_album_params
));
$aisle_album_total_pages = max(1, (int) ceil($aisle_album_total_items / $aisle_album_per_page));
$aisle_album_paged       = min($aisle_album_paged, $aisle_album_total_pages);
$aisle_album_offset      = ($aisle_album_paged - 1) * $aisle_album_per_page;

$aisle_album_item_params   = $aisle_album_params;
$aisle_album_item_params[] = $aisle_album_per_page;
$aisle_album_item_params[] = $aisle_album_offset;
$aisle_album_items         = $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}aisle_album_uploads WHERE {$aisle_album_where_sql} ORDER BY date_uploaded DESC, id DESC LIMIT %d OFFSET %d",
    $aisle_album_item_params
));
// phpcs:enable

// Load all attachments in one query instead of one per item.
_prime_post_caches(array_map('intval', wp_list_pluck($aisle_album_items, 'image_id')), false, true);

$aisle_album_has_filters = ($aisle_album_media_type !== '' || $aisle_album_search !== '');
$aisle_album_base_args   = array(
    'page' => self::PAGE,
    'tab'  => $aisle_album_tab,
);
if ($aisle_album_media_type !== '') {
    $aisle_album_base_args['media_type'] = $aisle_album_media_type;
}
if ($aisle_album_search !== '') {
    $aisle_album_base_args['s'] = $aisle_album_search;
}
$aisle_album_state_args = $aisle_album_base_args;
if ($aisle_album_paged > 1) {
    $aisle_album_state_args['paged'] = $aisle_album_paged;
}

$aisle_album_prev_url = $aisle_album_paged > 1
    ? add_query_arg(array_merge($aisle_album_base_args, $aisle_album_paged > 2 ? array('paged' => $aisle_album_paged - 1) : array()), admin_url('admin.php'))
    : '';
$aisle_album_next_url = $aisle_album_paged < $aisle_album_total_pages
    ? add_query_arg(array_merge($aisle_album_base_args, array('paged' => $aisle_album_paged + 1)), admin_url('admin.php'))
    : '';
?>

<div class="wrap wpu-moderation-page" data-current-tab="<?php echo esc_attr($aisle_album_tab); ?>" data-has-filters="<?php echo $aisle_album_has_filters ? '1' : '0'; ?>">
    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

    <?php $this->render_result_notice(); ?>
    <div id="wpu-ajax-notices" class="wpu-ajax-notices" role="status" aria-live="polite"></div>

    <nav class="nav-tab-wrapper">
        <?php foreach ($aisle_album_tabs as $aisle_album_key => $aisle_album_info): ?>
            <?php
            $aisle_album_tab_args = array(
                'page' => self::PAGE,
                'tab'  => $aisle_album_key,
            );
            if ($aisle_album_media_type !== '') {
                $aisle_album_tab_args['media_type'] = $aisle_album_media_type;
            }
            if ($aisle_album_search !== '') {
                $aisle_album_tab_args['s'] = $aisle_album_search;
            }
            ?>
            <a href="<?php echo esc_url(add_query_arg($aisle_album_tab_args, admin_url('admin.php'))); ?>"
               data-tab="<?php echo esc_attr($aisle_album_key); ?>"
               class="nav-tab <?php echo $aisle_album_tab === $aisle_album_key ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($aisle_album_info['label']); ?>
                <span class="count" data-count-tab="<?php echo esc_attr($aisle_album_key); ?>">(<?php echo absint($aisle_album_counts[$aisle_album_key] ?? 0); ?>)</span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="tab-content">
        <?php if ($aisle_album_tab === 'rejected'): ?>
            <p><?php esc_html_e('Rejected files are kept privately, so you can still approve them. They count towards the upload limits until you delete them.', 'aisle-album'); ?></p>
        <?php endif; ?>

        <div class="wpu-queue-toolbar">
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="wpu-filter-form" id="wpu-filter-form">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                <input type="hidden" name="tab" value="<?php echo esc_attr($aisle_album_tab); ?>">

                <label for="wpu-media-type-filter" class="screen-reader-text"><?php esc_html_e('Filter by media type', 'aisle-album'); ?></label>
                <select name="media_type" id="wpu-media-type-filter" aria-label="<?php esc_attr_e('Media type filter', 'aisle-album'); ?>">
                    <option value="" <?php selected($aisle_album_media_type, ''); ?>><?php esc_html_e('All media', 'aisle-album'); ?></option>
                    <option value="photo" <?php selected($aisle_album_media_type, 'photo'); ?>><?php esc_html_e('Photos', 'aisle-album'); ?></option>
                    <option value="video" <?php selected($aisle_album_media_type, 'video'); ?>><?php esc_html_e('Videos', 'aisle-album'); ?></option>
                </select>

                <label for="wpu-search-input" class="screen-reader-text"><?php esc_html_e('Search uploader or filename', 'aisle-album'); ?></label>
                <div class="wpu-search-wrap">
                    <span class="dashicons dashicons-search" aria-hidden="true"></span>
                    <input type="search" id="wpu-search-input" name="s" value="<?php echo esc_attr($aisle_album_search); ?>"
                           placeholder="<?php esc_attr_e('Search uploader or filename', 'aisle-album'); ?>">
                </div>

                <button type="submit" class="button"><?php esc_html_e('Filter', 'aisle-album'); ?></button>

                <?php if ($aisle_album_has_filters): ?>
                    <a href="<?php echo esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => $aisle_album_tab), admin_url('admin.php'))); ?>" class="button-link wpu-reset-filters">
                        <?php esc_html_e('Reset', 'aisle-album'); ?>
                    </a>
                <?php endif; ?>
            </form>

            <div class="wpu-pagination" aria-label="<?php esc_attr_e('Queue pagination', 'aisle-album'); ?>">
                <span class="wpu-pagination-status">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: 1: current page number, 2: total pages */
                        __('Page %1$d of %2$d', 'aisle-album'),
                        $aisle_album_paged,
                        $aisle_album_total_pages
                    ));
                    ?>
                </span>
                <?php if ($aisle_album_prev_url): ?>
                    <a class="button wpu-page-btn" href="<?php echo esc_url($aisle_album_prev_url); ?>" aria-label="<?php esc_attr_e('Previous page', 'aisle-album'); ?>">
                        <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                        <span class="screen-reader-text"><?php esc_html_e('Previous', 'aisle-album'); ?></span>
                    </a>
                <?php else: ?>
                    <span class="button wpu-page-btn disabled" aria-disabled="true" aria-label="<?php esc_attr_e('Previous page', 'aisle-album'); ?>">
                        <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                    </span>
                <?php endif; ?>

                <?php if ($aisle_album_next_url): ?>
                    <a class="button wpu-page-btn" href="<?php echo esc_url($aisle_album_next_url); ?>" aria-label="<?php esc_attr_e('Next page', 'aisle-album'); ?>">
                        <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                        <span class="screen-reader-text"><?php esc_html_e('Next', 'aisle-album'); ?></span>
                    </a>
                <?php else: ?>
                    <span class="button wpu-page-btn disabled" aria-disabled="true" aria-label="<?php esc_attr_e('Next page', 'aisle-album'); ?>">
                        <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                    </span>
                <?php endif; ?>
            </div>
        </div>
        <?php if (empty($aisle_album_items)): ?>
            <div class="wpu-empty-state">
                <p>
                    <?php
                    echo esc_html($aisle_album_has_filters
                        ? __('No media matches your current filters.', 'aisle-album')
                        : $aisle_album_tabs[$aisle_album_tab]['empty']);
                    ?>
                </p>
            </div>
        <?php else: ?>
            <form method="post" action="" id="wpu-bulk-form">
                <?php wp_nonce_field('aisle_album_bulk', 'bulk_nonce'); ?>
                <input type="hidden" name="current_tab" value="<?php echo esc_attr($aisle_album_tab); ?>">
                <input type="hidden" name="media_type" value="<?php echo esc_attr($aisle_album_media_type); ?>">
                <input type="hidden" name="s" value="<?php echo esc_attr($aisle_album_search); ?>">
                <input type="hidden" name="paged" value="<?php echo esc_attr($aisle_album_paged); ?>">

                <div class="tablenav top">
                    <div class="alignleft actions bulkactions">
                        <label for="wpu-bulk-action" class="screen-reader-text"><?php esc_html_e('Select bulk action', 'aisle-album'); ?></label>
                        <select name="bulk_action" id="wpu-bulk-action">
                            <option value="-1"><?php esc_html_e('Bulk Actions', 'aisle-album'); ?></option>
                            <?php if ($aisle_album_tab !== 'approved'): ?>
                                <option value="approve"><?php esc_html_e('Approve', 'aisle-album'); ?></option>
                            <?php endif; ?>
                            <?php if ($aisle_album_tab !== 'rejected'): ?>
                                <option value="reject"><?php esc_html_e('Reject', 'aisle-album'); ?></option>
                            <?php endif; ?>
                            <option value="delete"><?php esc_html_e('Delete', 'aisle-album'); ?></option>
                        </select>
                        <input type="submit" class="button action" value="<?php esc_attr_e('Apply', 'aisle-album'); ?>">
                    </div>
                </div>

                <table class="wp-list-table widefat fixed striped" id="wpu-moderation-table">
                    <thead>
                        <tr>
                            <td class="manage-column column-cb check-column">
                                <label class="screen-reader-text" for="cb-select-all-1"><?php esc_html_e('Select all', 'aisle-album'); ?></label>
                                <input type="checkbox" id="cb-select-all-1">
                            </td>
                            <th><?php esc_html_e('Media', 'aisle-album'); ?></th>
                            <th><?php esc_html_e('Type', 'aisle-album'); ?></th>
                            <th><?php esc_html_e('Uploader', 'aisle-album'); ?></th>
                            <th><?php esc_html_e('Upload Date', 'aisle-album'); ?></th>
                            <th><?php esc_html_e('Status', 'aisle-album'); ?></th>
                            <th><?php esc_html_e('Actions', 'aisle-album'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        foreach ($aisle_album_items as $aisle_album_item):
                            $aisle_album_is_video    = $aisle_album_item->file_type === 'video';
                            $aisle_album_url         = $this->get_media_url($aisle_album_item);
                            $aisle_album_date_label  = mysql2date(get_option('date_format'), $aisle_album_item->date_uploaded);
                            $aisle_album_can_approve = ($aisle_album_tab !== 'approved');
                            $aisle_album_can_reject  = ($aisle_album_tab !== 'rejected' || Aisle_Album_Media::is_exposed($aisle_album_item->image_id));
                            ?>
                            <tr data-photo-id="<?php echo esc_attr($aisle_album_item->id); ?>"
                                data-media-url="<?php echo esc_url($aisle_album_url); ?>"
                                data-file-type="<?php echo esc_attr($aisle_album_is_video ? 'video' : 'photo'); ?>"
                                data-uploader="<?php echo esc_attr($aisle_album_item->uploader_name); ?>"
                                data-filename="<?php echo esc_attr($aisle_album_item->filename); ?>"
                                data-date="<?php echo esc_attr($aisle_album_date_label); ?>"
                                data-can-approve="<?php echo $aisle_album_can_approve ? '1' : '0'; ?>"
                                data-can-reject="<?php echo $aisle_album_can_reject ? '1' : '0'; ?>">
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="photo_ids[]" value="<?php echo esc_attr($aisle_album_item->id); ?>"
                                           aria-label="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                </th>
                                <td class="wpu-media-cell">
                                    <div class="wpu-media-cell-inner">
                                        <?php if ($aisle_album_url && $aisle_album_is_video): ?>
                                            <a href="<?php echo esc_url($aisle_album_url); ?>" class="wpu-video-preview wpu-media-preview"
                                               aria-label="<?php
                                                /* translators: %s: Video filename */
                                                echo esc_attr(sprintf(__('Preview video %s', 'aisle-album'), $aisle_album_item->filename));
                                                ?>">
                                                <video data-src="<?php echo esc_url($aisle_album_url); ?>" width="100" height="100" preload="metadata" muted playsinline>
                                                    <?php esc_html_e('Your browser does not support the video tag.', 'aisle-album'); ?>
                                                </video>
                                                <span class="wpu-video-play-badge" aria-hidden="true">
                                                    <span class="dashicons dashicons-controls-play"></span>
                                                </span>
                                            </a>
                                        <?php elseif ($aisle_album_url): ?>
                                            <a href="<?php echo esc_url($aisle_album_url); ?>" class="wpu-thumbnail-preview wpu-media-preview">
                                                <img src="<?php echo esc_url($this->get_media_url($aisle_album_item, true)); ?>" width="150" height="150" loading="lazy"
                                                     alt="<?php
                                                        /* translators: %s: Uploader's name */
                                                        echo esc_attr(sprintf(__('Photo by %s', 'aisle-album'), $aisle_album_item->uploader_name));
                                                        ?>">
                                            </a>
                                        <?php else: ?>
                                            <span class="wpu-file-missing"><?php esc_html_e('File missing', 'aisle-album'); ?></span>
                                        <?php endif; ?>
                                        <span class="wpu-media-filename" title="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                            <?php echo esc_html($aisle_album_item->filename); ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <span class="dashicons dashicons-<?php echo $aisle_album_is_video ? 'video-alt3' : 'format-image'; ?>" aria-hidden="true"></span>
                                    <?php echo $aisle_album_is_video ? esc_html__('Video', 'aisle-album') : esc_html__('Photo', 'aisle-album'); ?>
                                </td>
                                <td><?php echo esc_html($aisle_album_item->uploader_name); ?></td>
                                <td><?php echo esc_html($aisle_album_date_label); ?></td>
                                <td>
                                    <span class="status-<?php echo esc_attr($aisle_album_tab); ?>">
                                        <?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['label']); ?>
                                    </span>
                                </td>
                                <td class="wpu-actions-cell">
                                    <?php
                                    foreach (array('approve' => __('Approve', 'aisle-album'), 'reject' => __('Reject', 'aisle-album')) as $aisle_album_action => $aisle_album_label):
                                        if (($aisle_album_action === 'approve' && !$aisle_album_can_approve)
                                            || ($aisle_album_action === 'reject' && !$aisle_album_can_reject)) {
                                            continue;
                                        }
                                        $aisle_album_link = add_query_arg(array_merge($aisle_album_state_args, array(
                                            'action'   => $aisle_album_action,
                                            'photo_id' => $aisle_album_item->id,
                                        )), admin_url('admin.php'));
                                        ?>
                                        <a href="<?php echo esc_url(wp_nonce_url($aisle_album_link, 'aisle_album_item')); ?>"
                                           data-action="<?php echo esc_attr($aisle_album_action); ?>"
                                           data-photo-id="<?php echo esc_attr($aisle_album_item->id); ?>"
                                           class="button wpu-row-action <?php echo $aisle_album_action === 'approve' ? 'button-primary' : 'button-secondary'; ?>">
                                            <span class="wpu-btn-label"><?php echo esc_html($aisle_album_label); ?></span>
                                            <span class="wpu-btn-spinner" aria-hidden="true"></span>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($aisle_album_total_pages > 1): ?>
                    <div class="tablenav bottom">
                        <div class="wpu-pagination wpu-pagination-bottom" aria-label="<?php esc_attr_e('Queue pagination', 'aisle-album'); ?>">
                            <span class="wpu-pagination-status">
                                <?php
                                echo esc_html(sprintf(
                                    /* translators: 1: current page number, 2: total pages */
                                    __('Page %1$d of %2$d', 'aisle-album'),
                                    $aisle_album_paged,
                                    $aisle_album_total_pages
                                ));
                                ?>
                            </span>
                            <?php if ($aisle_album_prev_url): ?>
                                <a class="button wpu-page-btn" href="<?php echo esc_url($aisle_album_prev_url); ?>" aria-label="<?php esc_attr_e('Previous page', 'aisle-album'); ?>">
                                    <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                                    <span class="screen-reader-text"><?php esc_html_e('Previous', 'aisle-album'); ?></span>
                                </a>
                            <?php else: ?>
                                <span class="button wpu-page-btn disabled" aria-disabled="true" aria-label="<?php esc_attr_e('Previous page', 'aisle-album'); ?>">
                                    <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                                </span>
                            <?php endif; ?>

                            <?php if ($aisle_album_next_url): ?>
                                <a class="button wpu-page-btn" href="<?php echo esc_url($aisle_album_next_url); ?>" aria-label="<?php esc_attr_e('Next page', 'aisle-album'); ?>">
                                    <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                                    <span class="screen-reader-text"><?php esc_html_e('Next', 'aisle-album'); ?></span>
                                </a>
                            <?php else: ?>
                                <span class="button wpu-page-btn disabled" aria-disabled="true" aria-label="<?php esc_attr_e('Next page', 'aisle-album'); ?>">
                                    <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
</div>

<div id="wpu-photo-modal" class="wpu-modal" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Media Triage Lightbox', 'aisle-album'); ?>">
    <div class="wpu-lightbox-stage">
        <button type="button" class="wpu-modal-close" id="wpu-lightbox-close" aria-label="<?php esc_attr_e('Close Lightbox', 'aisle-album'); ?>">
            <span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
        </button>

        <div id="wpu-lightbox-notice" class="wpu-lightbox-notice" role="alert" aria-live="assertive" hidden></div>

        <div class="wpu-lightbox-viewer">
            <button type="button" class="wpu-lightbox-nav wpu-lightbox-prev" id="wpu-lightbox-prev" aria-label="<?php esc_attr_e('Previous media', 'aisle-album'); ?>">
                <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
            </button>

            <img id="wpu-modal-image" class="wpu-modal-content" alt="">
            <video id="wpu-modal-video" class="wpu-modal-video" controls playsinline hidden>
                <?php esc_html_e('Your browser does not support the video tag.', 'aisle-album'); ?>
            </video>
            <div id="wpu-modal-missing" class="wpu-modal-missing" hidden>
                <?php esc_html_e('File missing', 'aisle-album'); ?>
            </div>

            <button type="button" class="wpu-lightbox-nav wpu-lightbox-next" id="wpu-lightbox-next" aria-label="<?php esc_attr_e('Next media', 'aisle-album'); ?>">
                <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
            </button>
        </div>

        <div class="wpu-lightbox-bar">
            <div class="wpu-lightbox-meta">
                <span class="wpu-meta-uploader" id="wpu-meta-uploader"></span>
                <span class="wpu-meta-sep" aria-hidden="true">&bull;</span>
                <span class="wpu-meta-detail" id="wpu-meta-type"></span>
                <span class="wpu-meta-sep" aria-hidden="true">&bull;</span>
                <span class="wpu-meta-detail wpu-meta-filename" id="wpu-meta-filename"></span>
                <span class="wpu-meta-sep" aria-hidden="true">&bull;</span>
                <span class="wpu-meta-detail" id="wpu-meta-date"></span>
                <span class="wpu-meta-sep" aria-hidden="true">&bull;</span>
                <span class="wpu-meta-position" id="wpu-meta-position"></span>
            </div>

            <div class="wpu-lightbox-shortcuts" aria-hidden="true">
                <span><kbd>&larr;/&rarr;</kbd><?php esc_html_e('Prev / Next', 'aisle-album'); ?></span>
                <span><kbd>A</kbd><?php esc_html_e('Approve', 'aisle-album'); ?></span>
                <span><kbd>R</kbd><?php esc_html_e('Reject', 'aisle-album'); ?></span>
                <span><kbd>Esc</kbd><?php esc_html_e('Close', 'aisle-album'); ?></span>
            </div>

            <div class="wpu-lightbox-actions">
                <button type="button" class="wpu-lightbox-btn wpu-lightbox-btn-reject" id="wpu-lightbox-reject" data-action="reject">
                    <span class="wpu-btn-label"><?php esc_html_e('Reject', 'aisle-album'); ?></span>
                    <span class="wpu-btn-spinner" aria-hidden="true"></span>
                </button>
                <button type="button" class="wpu-lightbox-btn wpu-lightbox-btn-approve" id="wpu-lightbox-approve" data-action="approve">
                    <span class="wpu-btn-label"><?php esc_html_e('Approve', 'aisle-album'); ?></span>
                    <span class="wpu-btn-spinner" aria-hidden="true"></span>
                </button>
            </div>
        </div>
    </div>
</div>

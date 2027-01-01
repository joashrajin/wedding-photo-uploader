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

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only chooses which tab and page to show.
$aisle_album_tab   = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
$aisle_album_paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
// phpcs:enable
if (!isset($aisle_album_tabs[$aisle_album_tab])) {
    $aisle_album_tab = 'pending';
}

$aisle_album_per_page = self::PER_PAGE;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; moderators need current data.
$aisle_album_counts      = $wpdb->get_results("SELECT status, COUNT(*) AS total FROM {$wpdb->prefix}aisle_album_uploads GROUP BY status", OBJECT_K);
$aisle_album_total_items = absint($aisle_album_counts[$aisle_album_tab]->total ?? 0);
$aisle_album_total_pages = max(1, (int) ceil($aisle_album_total_items / $aisle_album_per_page));
$aisle_album_paged       = min($aisle_album_paged, $aisle_album_total_pages);
$aisle_album_offset      = ($aisle_album_paged - 1) * $aisle_album_per_page;
$aisle_album_items       = $aisle_album_total_items > 0
    ? $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}aisle_album_uploads WHERE status = %s ORDER BY date_uploaded DESC, id DESC LIMIT %d OFFSET %d",
        $aisle_album_tab,
        $aisle_album_per_page,
        $aisle_album_offset
    ))
    : array();
// phpcs:enable

if (!empty($aisle_album_items)) {
    // Load all attachments and their metadata for this page in one batch instead of per row.
    $aisle_album_image_ids = array_filter(array_map('intval', wp_list_pluck($aisle_album_items, 'image_id')));
    if ($aisle_album_image_ids) {
        _prime_post_caches($aisle_album_image_ids, false, true);
    }
}

$aisle_album_pagination = '';
if ($aisle_album_total_pages > 1) {
    $aisle_album_pagination = paginate_links(array(
        'base'      => add_query_arg(array(
            'page' => self::PAGE,
            'tab'  => $aisle_album_tab,
        ), admin_url('admin.php')) . '%_%',
        'format'    => '&paged=%#%',
        'prev_text' => __('&laquo;', 'aisle-album'),
        'next_text' => __('&raquo;', 'aisle-album'),
        'total'     => $aisle_album_total_pages,
        'current'   => $aisle_album_paged,
    ));
}
?>

<div class="wrap">
    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

    <?php $this->render_result_notice(); ?>

    <nav class="nav-tab-wrapper">
        <?php foreach ($aisle_album_tabs as $aisle_album_key => $aisle_album_info): ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=aisle-album&tab=' . $aisle_album_key)); ?>"
               class="nav-tab <?php echo $aisle_album_tab === $aisle_album_key ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($aisle_album_info['label']); ?>
                <span class="count">(<?php echo absint($aisle_album_counts[$aisle_album_key]->total ?? 0); ?>)</span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="tab-content">
        <?php if (empty($aisle_album_items)): ?>
            <p><?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['empty']); ?></p>
        <?php else: ?>
            <form method="post" action="" id="wpu-bulk-form">
                <?php wp_nonce_field('aisle_album_bulk', 'bulk_nonce'); ?>
                <input type="hidden" name="current_tab" value="<?php echo esc_attr($aisle_album_tab); ?>">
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
                    <?php if ($aisle_album_pagination): ?>
                        <div class="tablenav-pages">
                            <span class="displaying-num">
                                <?php
                                /* translators: %s: number of items */
                                echo esc_html(sprintf(_n('%s item', '%s items', $aisle_album_total_items, 'aisle-album'), number_format_i18n($aisle_album_total_items)));
                                ?>
                            </span>
                            <span class="pagination-links"><?php echo wp_kses_post($aisle_album_pagination); ?></span>
                        </div>
                    <?php endif; ?>
                    <br class="clear">
                </div>

                <table class="wp-list-table widefat fixed striped">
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
                        $aisle_album_preview_nonce = wp_create_nonce('aisle_album_preview');
                        foreach ($aisle_album_items as $aisle_album_item):
                            $aisle_album_is_video = $aisle_album_item->file_type === 'video';
                            $aisle_album_media    = $this->get_media_urls($aisle_album_item, $aisle_album_preview_nonce, !$aisle_album_is_video);
                            $aisle_album_url      = $aisle_album_media['url'];
                            ?>
                            <tr>
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="photo_ids[]" value="<?php echo esc_attr($aisle_album_item->id); ?>"
                                           aria-label="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                </th>
                                <td>
                                    <?php if ($aisle_album_url && $aisle_album_is_video): ?>
                                        <div class="wpu-video-preview">
                                            <video src="<?php echo esc_url($aisle_album_url); ?>" width="100" height="100" preload="metadata" controls>
                                                <?php esc_html_e('Your browser does not support the video tag.', 'aisle-album'); ?>
                                            </video>
                                        </div>
                                    <?php elseif ($aisle_album_url): ?>
                                        <a href="<?php echo esc_url($aisle_album_url); ?>" class="wpu-thumbnail-preview">
                                            <img src="<?php echo esc_url($aisle_album_media['thumbnail']); ?>" width="150" height="150" loading="lazy"
                                                 alt="<?php
                                                    /* translators: %s: Uploader's name */
                                                    echo esc_attr(sprintf(__('Photo by %s', 'aisle-album'), $aisle_album_item->uploader_name));
                                                    ?>">
                                        </a>
                                    <?php else: ?>
                                        <?php esc_html_e('File missing', 'aisle-album'); ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="dashicons dashicons-<?php echo $aisle_album_is_video ? 'video-alt3' : 'format-image'; ?>" aria-hidden="true"></span>
                                    <?php echo $aisle_album_is_video ? esc_html__('Video', 'aisle-album') : esc_html__('Photo', 'aisle-album'); ?>
                                </td>
                                <td><?php echo esc_html($aisle_album_item->uploader_name); ?></td>
                                <td><?php echo esc_html(mysql2date(get_option('date_format'), $aisle_album_item->date_uploaded)); ?></td>
                                <td>
                                    <span class="status-<?php echo esc_attr($aisle_album_tab); ?>">
                                        <?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['label']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php
                                    foreach (array('approve' => __('Approve', 'aisle-album'), 'reject' => __('Reject', 'aisle-album')) as $aisle_album_action => $aisle_album_label):
                                        if ($aisle_album_tab === ($aisle_album_action === 'approve' ? 'approved' : 'rejected')
                                            && ($aisle_album_action === 'approve' || !Aisle_Album_Media::is_exposed($aisle_album_item->image_id))) {
                                            continue;
                                        }
                                        $aisle_album_link_args = array(
                                            'page'     => self::PAGE,
                                            'tab'      => $aisle_album_tab,
                                            'action'   => $aisle_album_action,
                                            'photo_id' => $aisle_album_item->id,
                                        );
                                        if ($aisle_album_paged > 1) {
                                            $aisle_album_link_args['paged'] = $aisle_album_paged;
                                        }
                                        $aisle_album_link = add_query_arg($aisle_album_link_args, admin_url('admin.php'));
                                        ?>
                                        <a href="<?php echo esc_url(wp_nonce_url($aisle_album_link, 'aisle_album_item')); ?>"
                                           class="button <?php echo $aisle_album_action === 'approve' ? 'button-primary' : 'button-secondary'; ?>">
                                            <?php echo esc_html($aisle_album_label); ?>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <?php if ($aisle_album_pagination): ?>
                    <div class="tablenav bottom">
                        <div class="tablenav-pages">
                            <span class="displaying-num">
                                <?php
                                /* translators: %s: number of items */
                                echo esc_html(sprintf(_n('%s item', '%s items', $aisle_album_total_items, 'aisle-album'), number_format_i18n($aisle_album_total_items)));
                                ?>
                            </span>
                            <span class="pagination-links"><?php echo wp_kses_post($aisle_album_pagination); ?></span>
                        </div>
                        <br class="clear">
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
</div>

<div id="wpu-photo-modal" class="wpu-modal" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Full size photo', 'aisle-album'); ?>">
    <button type="button" class="wpu-modal-close" aria-label="<?php esc_attr_e('Close', 'aisle-album'); ?>">&times;</button>
    <img id="wpu-modal-image" class="wpu-modal-content" alt="">
</div>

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
$aisle_album_tab  = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
$aisle_album_page = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
// phpcs:enable
if (!isset($aisle_album_tabs[$aisle_album_tab])) {
    $aisle_album_tab = 'pending';
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; moderators need current data.
$aisle_album_counts = $wpdb->get_results("SELECT status, COUNT(*) AS total FROM {$wpdb->prefix}aisle_album_uploads GROUP BY status", OBJECT_K);
$aisle_album_total  = (int) ($aisle_album_counts[$aisle_album_tab]->total ?? 0);
$aisle_album_pages  = max(1, (int) ceil($aisle_album_total / self::PER_PAGE));
$aisle_album_page   = min($aisle_album_page, $aisle_album_pages); // The last page may be gone after an action.
$aisle_album_items  = $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}aisle_album_uploads WHERE status = %s ORDER BY date_uploaded DESC, id DESC LIMIT %d OFFSET %d",
    $aisle_album_tab,
    self::PER_PAGE,
    ($aisle_album_page - 1) * self::PER_PAGE
));
// phpcs:enable

// Load all attachments in one query instead of one per item.
_prime_post_caches(array_map('intval', wp_list_pluck($aisle_album_items, 'image_id')), false, true);

// paginate_links() copies the current address, which may hold the result of the last action.
$aisle_album_clean_link = function ($link) {
    return remove_query_arg(array_merge(array('result', 'count', 'exposed'), self::FAILURE_REASONS), $link);
};
add_filter('paginate_links', $aisle_album_clean_link);
$aisle_album_links = paginate_links(array(
    'base'    => admin_url('admin.php?page=aisle-album&tab=' . $aisle_album_tab . '%_%'),
    'format'  => '&paged=%#%',
    'total'   => $aisle_album_pages,
    'current' => $aisle_album_page,
));
remove_filter('paginate_links', $aisle_album_clean_link);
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
        <?php if ($aisle_album_tab === 'rejected'): ?>
            <p><?php esc_html_e('Rejected files are kept privately, so you can still approve them. They count towards the upload limits until you delete them.', 'aisle-album'); ?></p>
        <?php endif; ?>
        <?php if (empty($aisle_album_items)): ?>
            <p><?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['empty']); ?></p>
        <?php else: ?>
            <form method="post" action="" id="wpu-bulk-form">
                <?php wp_nonce_field('aisle_album_bulk', 'bulk_nonce'); ?>
                <input type="hidden" name="current_tab" value="<?php echo esc_attr($aisle_album_tab); ?>">
                <input type="hidden" name="current_page" value="<?php echo esc_attr($aisle_album_page); ?>">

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
                    <div class="tablenav-pages"><?php echo wp_kses_post($aisle_album_links); ?></div>
                </div>

                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <td class="manage-column column-cb check-column">
                                <label class="screen-reader-text" for="cb-select-all-1"><?php esc_html_e('Select all', 'aisle-album'); ?></label>
                                <input type="checkbox" id="cb-select-all-1">
                            </td>
                            <th class="wpu-col-media"><?php esc_html_e('Media', 'aisle-album'); ?></th>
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
                            $aisle_album_preview  = $this->get_preview_state($aisle_album_item);
                            $aisle_album_is_video = $aisle_album_preview['is_video'];
                            ?>
                            <tr>
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="photo_ids[]" value="<?php echo esc_attr($aisle_album_item->id); ?>"
                                           aria-label="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                </th>
                                <td class="wpu-col-media">
                                    <?php if ($aisle_album_preview['missing']): ?>
                                        <div class="wpu-preview-missing">
                                            <span class="wpu-preview-missing-title"><?php esc_html_e('File missing', 'aisle-album'); ?></span>
                                            <span class="wpu-preview-missing-detail"><?php esc_html_e('Original file not found', 'aisle-album'); ?></span>
                                        </div>
                                    <?php elseif ($aisle_album_is_video && $aisle_album_preview['can_preview']): ?>
                                        <div class="wpu-video-preview">
                                            <video data-src="<?php echo esc_url($aisle_album_preview['url']); ?>" preload="metadata" controls playsinline>
                                                <?php esc_html_e('Your browser does not support the video tag.', 'aisle-album'); ?>
                                            </video>
                                            <a href="<?php echo esc_url($aisle_album_preview['download_url']); ?>" class="wpu-media-download" download="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                                <?php esc_html_e('Download video', 'aisle-album'); ?>
                                            </a>
                                        </div>
                                    <?php elseif ($aisle_album_is_video): ?>
                                        <div class="wpu-preview-fallback-wrap">
                                            <div class="wpu-preview-fallback">
                                                <span class="dashicons dashicons-video-alt3" aria-hidden="true"></span>
                                                <span class="wpu-preview-fallback-label"><?php
                                                    /* translators: %s: uppercase video format extension such as MOV or MKV */
                                                    echo esc_html(sprintf(__('%s preview unavailable', 'aisle-album'), strtoupper($aisle_album_preview['extension'] ? $aisle_album_preview['extension'] : __('Video', 'aisle-album'))));
                                                ?></span>
                                            </div>
                                            <a href="<?php echo esc_url($aisle_album_preview['download_url']); ?>" class="wpu-media-download" download="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                                <?php esc_html_e('Download video', 'aisle-album'); ?>
                                            </a>
                                        </div>
                                    <?php elseif (!$aisle_album_preview['can_preview']): ?>
                                        <div class="wpu-preview-fallback-wrap">
                                            <div class="wpu-preview-fallback">
                                                <span class="dashicons dashicons-format-image" aria-hidden="true"></span>
                                                <span class="wpu-preview-fallback-label"><?php esc_html_e('HEIC preview unavailable', 'aisle-album'); ?></span>
                                            </div>
                                            <a href="<?php echo esc_url($aisle_album_preview['download_url']); ?>" class="wpu-media-download" download="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                                <?php esc_html_e('Download file', 'aisle-album'); ?>
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <a href="<?php echo esc_url($aisle_album_preview['url']); ?>"
                                           class="wpu-thumbnail-preview"
                                           data-download-url="<?php echo esc_url($aisle_album_preview['download_url']); ?>"
                                           data-filename="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                            <img src="<?php echo esc_url($aisle_album_preview['thumb_url']); ?>" width="100" height="100" loading="lazy"
                                                 alt="<?php
                                                    /* translators: %s: Uploader's name */
                                                    echo esc_attr(sprintf(__('Photo by %s', 'aisle-album'), $aisle_album_item->uploader_name));
                                                    ?>">
                                        </a>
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
                                        if ($aisle_album_action === 'approve' && $aisle_album_preview['missing']) {
                                            ?>
                                            <button type="button" class="button button-primary" disabled aria-disabled="true">
                                                <?php echo esc_html($aisle_album_label); ?>
                                            </button>
                                            <?php
                                            continue;
                                        }
                                        $aisle_album_link = add_query_arg(array(
                                            'page'     => 'aisle-album',
                                            'tab'      => $aisle_album_tab,
                                            'paged'    => $aisle_album_page,
                                            'action'   => $aisle_album_action,
                                            'photo_id' => $aisle_album_item->id,
                                        ), admin_url('admin.php'));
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
                <div class="tablenav bottom">
                    <div class="tablenav-pages"><?php echo wp_kses_post($aisle_album_links); ?></div>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<div id="wpu-photo-modal" class="wpu-modal" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Full size photo', 'aisle-album'); ?>" hidden>
    <button type="button" class="wpu-modal-close" aria-label="<?php esc_attr_e('Close', 'aisle-album'); ?>">&times;</button>
    <div id="wpu-modal-loading" class="wpu-modal-status" role="status" aria-live="polite" hidden>
        <span class="spinner is-active" aria-hidden="true"></span>
        <span class="wpu-modal-status-text"><?php esc_html_e('Loading preview…', 'aisle-album'); ?></span>
    </div>
    <div id="wpu-modal-error" class="wpu-modal-status wpu-modal-error" role="alert" hidden>
        <p class="wpu-modal-status-text"><?php esc_html_e('This photo could not be previewed.', 'aisle-album'); ?></p>
        <a id="wpu-modal-download" class="button button-secondary" href="#" download><?php esc_html_e('Download file', 'aisle-album'); ?></a>
    </div>
    <img id="wpu-modal-image" class="wpu-modal-content" alt="" hidden>
</div>

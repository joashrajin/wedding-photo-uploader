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

$aisle_album_total_uploads = 0;
foreach ((array) $aisle_album_counts as $aisle_album_count_row) {
    $aisle_album_total_uploads += absint($aisle_album_count_row->total ?? 0);
}
$aisle_album_setup        = $this->get_setup_state($aisle_album_total_uploads);
$aisle_album_show_setup   = $aisle_album_tab === 'pending'
    && !$aisle_album_setup['dismissed']
    && (!$aisle_album_setup['is_complete'] || $aisle_album_total_uploads === 0);
$aisle_album_settings_url = admin_url('admin.php?page=' . Aisle_Album_Admin::SETTINGS_PAGE);

// Load all attachments in one query instead of one per item.
_prime_post_caches(array_map('intval', wp_list_pluck($aisle_album_items, 'image_id')), false, true);

// paginate_links() copies the current address, which may hold the result of the last action.
$aisle_album_clean_link = function ($link) {
    return remove_query_arg(array('result', 'count', 'failed', 'exposed'), $link);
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
        <?php if ($aisle_album_show_setup): ?>
            <?php
            $aisle_album_upload_page  = $aisle_album_setup['upload_page'];
            $aisle_album_gallery_page = $aisle_album_setup['gallery_page'];
            $aisle_album_step1_done   = $aisle_album_setup['pages_ready'];
            $aisle_album_step2_done   = $aisle_album_setup['settings_reviewed'];
            $aisle_album_step3_done   = $aisle_album_setup['step3_complete'];
            $aisle_album_step3_ready  = !empty($aisle_album_upload_page);
            ?>
            <section class="wpu-setup-card" id="wpu-setup-card" aria-labelledby="wpu-setup-heading">
                <div class="wpu-setup-header">
                    <h2 id="wpu-setup-heading"><?php esc_html_e('Get your wedding gallery live in 2 minutes', 'aisle-album'); ?></h2>
                    <div class="wpu-setup-header-actions">
                        <span class="wpu-setup-progress">
                            <?php
                            echo esc_html(sprintf(
                                /* translators: 1: completed steps count, 2: total steps count */
                                __('%1$d of %2$d steps complete', 'aisle-album'),
                                $aisle_album_setup['completed_steps'],
                                $aisle_album_setup['total_steps']
                            ));
                            ?>
                        </span>
                        <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=' . Aisle_Album_Admin::PAGE)); ?>" class="wpu-setup-dismiss-form">
                            <?php wp_nonce_field('aisle_album_dismiss_setup', 'aisle_album_dismiss_nonce'); ?>
                            <input type="hidden" name="aisle_album_setup_action" value="dismiss_setup">
                            <button type="submit" class="wpu-setup-dismiss"><?php esc_html_e('Dismiss', 'aisle-album'); ?></button>
                        </form>
                    </div>
                </div>

                <ol class="wpu-setup-steps">
                    <li class="wpu-setup-step <?php echo $aisle_album_step1_done ? 'is-complete' : 'is-active'; ?>">
                        <span class="wpu-step-badge" aria-hidden="true">
                            <?php if ($aisle_album_step1_done): ?>
                                <span class="dashicons dashicons-yes"></span>
                            <?php else: ?>
                                1
                            <?php endif; ?>
                        </span>
                        <div class="wpu-step-body">
                            <h3 class="wpu-step-title"><?php esc_html_e('Create your Upload and Gallery pages', 'aisle-album'); ?></h3>
                            <?php if (!$aisle_album_step1_done): ?>
                                <p class="wpu-step-desc"><?php esc_html_e('Publishes Share Wedding Photos and Wedding Photo Gallery pages pre-configured with both blocks.', 'aisle-album'); ?></p>
                            <?php endif; ?>

                            <?php if ($aisle_album_upload_page || $aisle_album_gallery_page): ?>
                                <ul class="wpu-linked-pages">
                                    <?php if ($aisle_album_upload_page): ?>
                                        <li>
                                            <strong><?php esc_html_e('Upload page:', 'aisle-album'); ?></strong>
                                            <span><?php echo esc_html($aisle_album_upload_page['title']); ?></span>
                                            <span class="wpu-page-actions">
                                                <a href="<?php echo esc_url($aisle_album_upload_page['view_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View', 'aisle-album'); ?></a>
                                                &middot;
                                                <a href="<?php echo esc_url($aisle_album_upload_page['edit_url']); ?>"><?php esc_html_e('Edit', 'aisle-album'); ?></a>
                                            </span>
                                        </li>
                                    <?php endif; ?>
                                    <?php if ($aisle_album_gallery_page): ?>
                                        <li>
                                            <strong><?php esc_html_e('Gallery page:', 'aisle-album'); ?></strong>
                                            <span><?php echo esc_html($aisle_album_gallery_page['title']); ?></span>
                                            <span class="wpu-page-actions">
                                                <a href="<?php echo esc_url($aisle_album_gallery_page['view_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View', 'aisle-album'); ?></a>
                                                &middot;
                                                <a href="<?php echo esc_url($aisle_album_gallery_page['edit_url']); ?>"><?php esc_html_e('Edit', 'aisle-album'); ?></a>
                                            </span>
                                        </li>
                                    <?php endif; ?>
                                </ul>
                            <?php endif; ?>

                            <div class="wpu-step-actions">
                                <?php if (!$aisle_album_step1_done): ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=' . Aisle_Album_Admin::PAGE)); ?>" class="wpu-inline-form">
                                        <?php wp_nonce_field('aisle_album_create_starter_pages', 'aisle_album_setup_nonce'); ?>
                                        <input type="hidden" name="aisle_album_setup_action" value="create_starter_pages">
                                        <button type="submit" class="button button-primary"><?php esc_html_e('Create Starter Pages', 'aisle-album'); ?></button>
                                    </form>
                                    <a class="wpu-step-link" href="<?php echo esc_url($aisle_album_settings_url . '#aisle-album-pages'); ?>"><?php esc_html_e('Link existing pages', 'aisle-album'); ?></a>
                                <?php else: ?>
                                    <a class="wpu-step-link" href="<?php echo esc_url($aisle_album_settings_url . '#aisle-album-pages'); ?>"><?php esc_html_e('Change linked pages', 'aisle-album'); ?></a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </li>

                    <li class="wpu-setup-step wpu-setup-step-row <?php echo $aisle_album_step2_done ? 'is-complete' : ($aisle_album_step1_done ? 'is-active' : ''); ?>">
                        <div class="wpu-step-main">
                            <span class="wpu-step-badge" aria-hidden="true">
                                <?php if ($aisle_album_step2_done): ?>
                                    <span class="dashicons dashicons-yes"></span>
                                <?php else: ?>
                                    2
                                <?php endif; ?>
                            </span>
                            <div class="wpu-step-body">
                                <h3 class="wpu-step-title"><?php esc_html_e('Review notification email and event access code', 'aisle-album'); ?></h3>
                                <p class="wpu-step-desc">
                                    <?php
                                    echo esc_html(sprintf(
                                        /* translators: 1: notification email address, 2: access code status (on/off) */
                                        __('Notifications go to %1$s · Access code %2$s', 'aisle-album'),
                                        $aisle_album_setup['notification_email'],
                                        $aisle_album_setup['access_code_enabled'] ? __('on', 'aisle-album') : __('off', 'aisle-album')
                                    ));
                                    ?>
                                </p>
                            </div>
                        </div>
                        <a class="button wpu-step-cta" href="<?php echo esc_url($aisle_album_settings_url); ?>"><?php esc_html_e('Open Settings', 'aisle-album'); ?></a>
                    </li>

                    <li class="wpu-setup-step <?php echo $aisle_album_step3_done ? 'is-complete' : ($aisle_album_step3_ready ? 'is-active' : 'is-waiting'); ?>">
                        <span class="wpu-step-badge" aria-hidden="true">
                            <?php if ($aisle_album_step3_done): ?>
                                <span class="dashicons dashicons-yes"></span>
                            <?php else: ?>
                                3
                            <?php endif; ?>
                        </span>
                        <div class="wpu-step-body">
                            <h3 class="wpu-step-title"><?php esc_html_e('Share your upload link with guests', 'aisle-album'); ?></h3>
                            <?php if ($aisle_album_step3_ready): ?>
                                <p class="wpu-step-desc"><?php esc_html_e('Send this link to wedding guests so they can upload photos and videos for review.', 'aisle-album'); ?></p>
                                <div class="wpu-share-row">
                                    <input type="url" class="wpu-share-url" value="<?php echo esc_url($aisle_album_upload_page['view_url']); ?>" readonly aria-label="<?php esc_attr_e('Guest upload page URL', 'aisle-album'); ?>">
                                    <button type="button" class="button button-secondary wpu-copy-link-btn" data-copy-url="<?php echo esc_url($aisle_album_upload_page['view_url']); ?>"><?php esc_html_e('Copy Link', 'aisle-album'); ?></button>
                                    <a class="button button-secondary" href="<?php echo esc_url($aisle_album_upload_page['view_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View', 'aisle-album'); ?></a>
                                    <a class="wpu-step-link" href="<?php echo esc_url($aisle_album_upload_page['edit_url']); ?>"><?php esc_html_e('Edit', 'aisle-album'); ?></a>
                                </div>
                            <?php else: ?>
                                <p class="wpu-step-desc"><?php esc_html_e('Your shareable guest upload URL will appear here once the upload page is ready.', 'aisle-album'); ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                </ol>
            </section>
        <?php endif; ?>

        <?php if ($aisle_album_tab === 'rejected'): ?>
            <p><?php esc_html_e('Rejected files are kept privately, so you can still approve them. They count towards the upload limits until you delete them.', 'aisle-album'); ?></p>
        <?php endif; ?>
        <?php if (empty($aisle_album_items)): ?>
            <?php if (!$aisle_album_show_setup): ?>
                <p><?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['empty']); ?></p>
            <?php endif; ?>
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
                            $aisle_album_is_video = $aisle_album_item->file_type === 'video';
                            $aisle_album_url      = $this->get_media_url($aisle_album_item);
                            ?>
                            <tr>
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="photo_ids[]" value="<?php echo esc_attr($aisle_album_item->id); ?>"
                                           aria-label="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                </th>
                                <td>
                                    <?php if ($aisle_album_url && $aisle_album_is_video): ?>
                                        <div class="wpu-video-preview">
                                            <video data-src="<?php echo esc_url($aisle_album_url); ?>" width="100" height="100" preload="metadata" controls>
                                                <?php esc_html_e('Your browser does not support the video tag.', 'aisle-album'); ?>
                                            </video>
                                        </div>
                                    <?php elseif ($aisle_album_url): ?>
                                        <a href="<?php echo esc_url($aisle_album_url); ?>" class="wpu-thumbnail-preview">
                                            <img src="<?php echo esc_url($this->get_media_url($aisle_album_item, true)); ?>" width="150" height="150" loading="lazy"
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

<div id="wpu-photo-modal" class="wpu-modal" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Full size photo', 'aisle-album'); ?>">
    <button type="button" class="wpu-modal-close" aria-label="<?php esc_attr_e('Close', 'aisle-album'); ?>">&times;</button>
    <img id="wpu-modal-image" class="wpu-modal-content" alt="">
</div>

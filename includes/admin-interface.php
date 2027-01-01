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

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which tab to show.
$aisle_album_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
if (!isset($aisle_album_tabs[$aisle_album_tab])) {
    $aisle_album_tab = 'pending';
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; moderators need current data.
$aisle_album_counts = $wpdb->get_results("SELECT status, COUNT(*) AS total FROM {$wpdb->prefix}aisle_album_uploads GROUP BY status", OBJECT_K);
$aisle_album_items  = $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}aisle_album_uploads WHERE status = %s ORDER BY date_uploaded DESC, id DESC",
    $aisle_album_tab
));
// phpcs:enable

$aisle_album_total = 0;
if (!empty($aisle_album_counts)) {
    foreach ($aisle_album_counts as $aisle_album_count_row) {
        $aisle_album_total += absint($aisle_album_count_row->total);
    }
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
            <?php if ($aisle_album_tab === 'pending' && $aisle_album_total === 0): ?>
                <section class="wpu-getting-started-card" aria-labelledby="wpu-getting-started-heading">
                    <div class="wpu-getting-started-header">
                        <h2 id="wpu-getting-started-heading"><?php esc_html_e('Get started with Wedding Media', 'aisle-album'); ?></h2>
                        <p><?php esc_html_e('No guest uploads yet. Publish your upload and gallery pages in three quick steps.', 'aisle-album'); ?></p>
                    </div>
                    <ol class="wpu-getting-started-steps">
                        <li class="wpu-getting-started-step">
                            <span class="wpu-getting-started-step-number" aria-hidden="true">1</span>
                            <div class="wpu-getting-started-step-body">
                                <h3><?php esc_html_e('Add the guest upload form', 'aisle-album'); ?></h3>
                                <p><?php esc_html_e('Create a page and insert the Wedding Media Uploader block from the Media category.', 'aisle-album'); ?></p>
                            </div>
                        </li>
                        <li class="wpu-getting-started-step">
                            <span class="wpu-getting-started-step-number" aria-hidden="true">2</span>
                            <div class="wpu-getting-started-step-body">
                                <h3><?php esc_html_e('Add the approved gallery', 'aisle-album'); ?></h3>
                                <p><?php esc_html_e('Create a second page and insert the Wedding Media Gallery block to show approved photos and videos.', 'aisle-album'); ?></p>
                            </div>
                        </li>
                        <li class="wpu-getting-started-step">
                            <span class="wpu-getting-started-step-number" aria-hidden="true">3</span>
                            <div class="wpu-getting-started-step-body">
                                <h3><?php esc_html_e('Review limits and privacy', 'aisle-album'); ?></h3>
                                <p><?php esc_html_e('Check your notification email, file size limits, and optional Event Access Code.', 'aisle-album'); ?></p>
                            </div>
                        </li>
                    </ol>
                    <div class="wpu-getting-started-actions">
                        <?php if (current_user_can('edit_pages')): ?>
                            <a href="<?php echo esc_url(admin_url('post-new.php?post_type=page')); ?>" class="button button-primary">
                                <?php esc_html_e('Create a Page', 'aisle-album'); ?>
                            </a>
                        <?php endif; ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=' . Aisle_Album_Admin::SETTINGS_PAGE)); ?>" class="button button-secondary">
                            <?php esc_html_e('Open Settings', 'aisle-album'); ?>
                        </a>
                    </div>
                </section>
            <?php elseif ($aisle_album_tab === 'pending'): ?>
                <p class="wpu-empty-state">
                    <?php esc_html_e('You’re all caught up — nothing is waiting for review.', 'aisle-album'); ?>
                    <a class="wpu-empty-settings-link" href="<?php echo esc_url(admin_url('admin.php?page=' . Aisle_Album_Admin::SETTINGS_PAGE)); ?>">
                        <?php esc_html_e('Settings', 'aisle-album'); ?>
                    </a>
                </p>
            <?php else: ?>
                <p><?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['empty']); ?></p>
            <?php endif; ?>
        <?php else: ?>
            <form method="post" action="" id="wpu-bulk-form">
                <?php wp_nonce_field('aisle_album_bulk', 'bulk_nonce'); ?>
                <input type="hidden" name="current_tab" value="<?php echo esc_attr($aisle_album_tab); ?>">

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
                                            <video src="<?php echo esc_url($aisle_album_url); ?>" width="100" height="100" preload="metadata" controls>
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
            </form>
        <?php endif; ?>
    </div>
</div>

<div id="wpu-photo-modal" class="wpu-modal" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Full size photo', 'aisle-album'); ?>">
    <button type="button" class="wpu-modal-close" aria-label="<?php esc_attr_e('Close', 'aisle-album'); ?>">&times;</button>
    <img id="wpu-modal-image" class="wpu-modal-content" alt="">
</div>

<?php
/**
 * Moderation screen. Included by Wedding_Photo_Uploader_Admin::render_admin_page(),
 * which checks permissions; actions are handled earlier, on admin_init.
 *
 * @package Wedding_Photo_Uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

global $wpdb;

$wedding_photo_uploader_tabs = array(
    'pending'  => array('label' => __('Pending', 'wedding-photo-uploader'), 'empty' => __('Nothing is waiting for review.', 'wedding-photo-uploader')),
    'approved' => array('label' => __('Approved', 'wedding-photo-uploader'), 'empty' => __('No approved media.', 'wedding-photo-uploader')),
    'rejected' => array('label' => __('Rejected', 'wedding-photo-uploader'), 'empty' => __('No rejected media.', 'wedding-photo-uploader')),
);

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which tab to show.
$wedding_photo_uploader_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'pending';
if (!isset($wedding_photo_uploader_tabs[$wedding_photo_uploader_tab])) {
    $wedding_photo_uploader_tab = 'pending';
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; moderators need current data.
$wedding_photo_uploader_counts = $wpdb->get_results("SELECT status, COUNT(*) AS total FROM {$wpdb->prefix}wedding_photos GROUP BY status", OBJECT_K);
$wedding_photo_uploader_items  = $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}wedding_photos WHERE status = %s ORDER BY date_uploaded DESC, id DESC",
    $wedding_photo_uploader_tab
));
// phpcs:enable
?>

<div class="wrap">
    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

    <?php $this->render_result_notice(); ?>

    <nav class="nav-tab-wrapper">
        <?php foreach ($wedding_photo_uploader_tabs as $wedding_photo_uploader_key => $wedding_photo_uploader_info): ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=wedding-photo-uploader&tab=' . $wedding_photo_uploader_key)); ?>"
               class="nav-tab <?php echo $wedding_photo_uploader_tab === $wedding_photo_uploader_key ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($wedding_photo_uploader_info['label']); ?>
                <span class="count">(<?php echo absint($wedding_photo_uploader_counts[$wedding_photo_uploader_key]->total ?? 0); ?>)</span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="tab-content">
        <?php if (empty($wedding_photo_uploader_items)): ?>
            <p><?php echo esc_html($wedding_photo_uploader_tabs[$wedding_photo_uploader_tab]['empty']); ?></p>
        <?php else: ?>
            <form method="post" action="" id="wpu-bulk-form">
                <?php wp_nonce_field('wedding_photo_uploader_bulk', 'bulk_nonce'); ?>
                <input type="hidden" name="current_tab" value="<?php echo esc_attr($wedding_photo_uploader_tab); ?>">

                <div class="tablenav top">
                    <div class="alignleft actions bulkactions">
                        <label for="wpu-bulk-action" class="screen-reader-text"><?php esc_html_e('Select bulk action', 'wedding-photo-uploader'); ?></label>
                        <select name="bulk_action" id="wpu-bulk-action">
                            <option value="-1"><?php esc_html_e('Bulk Actions', 'wedding-photo-uploader'); ?></option>
                            <?php if ($wedding_photo_uploader_tab !== 'approved'): ?>
                                <option value="approve"><?php esc_html_e('Approve', 'wedding-photo-uploader'); ?></option>
                            <?php endif; ?>
                            <?php if ($wedding_photo_uploader_tab !== 'rejected'): ?>
                                <option value="reject"><?php esc_html_e('Reject', 'wedding-photo-uploader'); ?></option>
                            <?php endif; ?>
                            <option value="delete"><?php esc_html_e('Delete', 'wedding-photo-uploader'); ?></option>
                        </select>
                        <input type="submit" class="button action" value="<?php esc_attr_e('Apply', 'wedding-photo-uploader'); ?>">
                    </div>
                </div>

                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <td class="manage-column column-cb check-column">
                                <label class="screen-reader-text" for="cb-select-all-1"><?php esc_html_e('Select all', 'wedding-photo-uploader'); ?></label>
                                <input type="checkbox" id="cb-select-all-1">
                            </td>
                            <th><?php esc_html_e('Media', 'wedding-photo-uploader'); ?></th>
                            <th><?php esc_html_e('Type', 'wedding-photo-uploader'); ?></th>
                            <th><?php esc_html_e('Uploader', 'wedding-photo-uploader'); ?></th>
                            <th><?php esc_html_e('Upload Date', 'wedding-photo-uploader'); ?></th>
                            <th><?php esc_html_e('Status', 'wedding-photo-uploader'); ?></th>
                            <th><?php esc_html_e('Actions', 'wedding-photo-uploader'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        foreach ($wedding_photo_uploader_items as $wedding_photo_uploader_item):
                            $wedding_photo_uploader_is_video = $wedding_photo_uploader_item->file_type === 'video';
                            $wedding_photo_uploader_url      = $this->get_media_url($wedding_photo_uploader_item);
                            ?>
                            <tr>
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="photo_ids[]" value="<?php echo esc_attr($wedding_photo_uploader_item->id); ?>"
                                           aria-label="<?php echo esc_attr($wedding_photo_uploader_item->filename); ?>">
                                </th>
                                <td>
                                    <?php if ($wedding_photo_uploader_url && $wedding_photo_uploader_is_video): ?>
                                        <div class="wpu-video-preview">
                                            <video src="<?php echo esc_url($wedding_photo_uploader_url); ?>" width="100" height="100" preload="metadata" controls>
                                                <?php esc_html_e('Your browser does not support the video tag.', 'wedding-photo-uploader'); ?>
                                            </video>
                                        </div>
                                    <?php elseif ($wedding_photo_uploader_url): ?>
                                        <a href="<?php echo esc_url($wedding_photo_uploader_url); ?>" class="wpu-thumbnail-preview">
                                            <img src="<?php echo esc_url($this->get_media_url($wedding_photo_uploader_item, true)); ?>" width="150" height="150" loading="lazy"
                                                 alt="<?php
                                                    /* translators: %s: Uploader's name */
                                                    echo esc_attr(sprintf(__('Photo by %s', 'wedding-photo-uploader'), $wedding_photo_uploader_item->uploader_name));
                                                    ?>">
                                        </a>
                                    <?php else: ?>
                                        <?php esc_html_e('File missing', 'wedding-photo-uploader'); ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="dashicons dashicons-<?php echo $wedding_photo_uploader_is_video ? 'video-alt3' : 'format-image'; ?>" aria-hidden="true"></span>
                                    <?php echo $wedding_photo_uploader_is_video ? esc_html__('Video', 'wedding-photo-uploader') : esc_html__('Photo', 'wedding-photo-uploader'); ?>
                                </td>
                                <td><?php echo esc_html($wedding_photo_uploader_item->uploader_name); ?></td>
                                <td><?php echo esc_html(mysql2date(get_option('date_format'), $wedding_photo_uploader_item->date_uploaded)); ?></td>
                                <td>
                                    <span class="status-<?php echo esc_attr($wedding_photo_uploader_tab); ?>">
                                        <?php echo esc_html($wedding_photo_uploader_tabs[$wedding_photo_uploader_tab]['label']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php
                                    foreach (array('approve' => __('Approve', 'wedding-photo-uploader'), 'reject' => __('Reject', 'wedding-photo-uploader')) as $wedding_photo_uploader_action => $wedding_photo_uploader_label):
                                        if ($wedding_photo_uploader_tab === ($wedding_photo_uploader_action === 'approve' ? 'approved' : 'rejected')
                                            && ($wedding_photo_uploader_action === 'approve' || !Wedding_Photo_Uploader_Media::is_exposed($wedding_photo_uploader_item->image_id))) {
                                            continue;
                                        }
                                        $wedding_photo_uploader_link = add_query_arg(array(
                                            'page'     => 'wedding-photo-uploader',
                                            'tab'      => $wedding_photo_uploader_tab,
                                            'action'   => $wedding_photo_uploader_action,
                                            'photo_id' => $wedding_photo_uploader_item->id,
                                        ), admin_url('admin.php'));
                                        ?>
                                        <a href="<?php echo esc_url(wp_nonce_url($wedding_photo_uploader_link, 'wedding_photo_uploader_item')); ?>"
                                           class="button <?php echo $wedding_photo_uploader_action === 'approve' ? 'button-primary' : 'button-secondary'; ?>">
                                            <?php echo esc_html($wedding_photo_uploader_label); ?>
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

<div id="wpu-photo-modal" class="wpu-modal" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e('Full size photo', 'wedding-photo-uploader'); ?>">
    <button type="button" class="wpu-modal-close" aria-label="<?php esc_attr_e('Close', 'wedding-photo-uploader'); ?>">&times;</button>
    <img id="wpu-modal-image" class="wpu-modal-content" alt="">
</div>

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
                            $aisle_album_captions = $aisle_album_is_video ? Aisle_Album_Video::get_captions($aisle_album_item->image_id) : null;
                            $aisle_album_track    = ($aisle_album_captions && $aisle_album_captions['has_captions'])
                                ? Aisle_Album_Video::get_track_url($aisle_album_item->id, true, $aisle_album_captions['version'])
                                : '';
                            ?>
                            <tr data-photo-id="<?php echo esc_attr($aisle_album_item->id); ?>">
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="photo_ids[]" value="<?php echo esc_attr($aisle_album_item->id); ?>"
                                           aria-label="<?php echo esc_attr($aisle_album_item->filename); ?>">
                                </th>
                                <td>
                                    <?php if ($aisle_album_url && $aisle_album_is_video): ?>
                                        <div class="wpu-video-preview" data-photo-id="<?php echo esc_attr($aisle_album_item->id); ?>">
                                            <?php
                                            echo Aisle_Album_Video::render_player(array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside render_player().
                                                'video_url'   => $aisle_album_url,
                                                'track_url'   => $aisle_album_track,
                                                'track_lang'  => $aisle_album_captions['lang'],
                                                'track_label' => $aisle_album_captions['label'],
                                                'transcript'  => $aisle_album_captions['transcript'],
                                                'width'       => 200,
                                                'height'      => 120,
                                                'preload'     => 'metadata',
                                                'lazy'        => true,
                                            ));
                                            ?>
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
                                    <?php if ($aisle_album_is_video): ?>
                                        <div class="wpu-caption-meta">
                                            <span class="wpu-caption-status <?php echo $aisle_album_captions['has_captions'] ? 'wpu-caption-status--captioned' : 'wpu-caption-status--missing'; ?>">
                                                <?php echo $aisle_album_captions['has_captions'] ? esc_html__('Captioned', 'aisle-album') : esc_html__('No captions', 'aisle-album'); ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html($aisle_album_item->uploader_name); ?></td>
                                <td><?php echo esc_html(mysql2date(get_option('date_format'), $aisle_album_item->date_uploaded)); ?></td>
                                <td>
                                    <span class="status-<?php echo esc_attr($aisle_album_tab); ?>">
                                        <?php echo esc_html($aisle_album_tabs[$aisle_album_tab]['label']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($aisle_album_is_video): ?>
                                        <button type="button"
                                                class="button button-secondary wpu-captions-btn"
                                                data-photo-id="<?php echo esc_attr($aisle_album_item->id); ?>"
                                                data-filename="<?php echo esc_attr($aisle_album_item->filename); ?>"
                                                data-uploader="<?php echo esc_attr($aisle_album_item->uploader_name); ?>">
                                            <?php esc_html_e('Captions', 'aisle-album'); ?>
                                        </button>
                                    <?php endif; ?>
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
                                    <?php if ($aisle_album_is_video && $aisle_album_tab !== 'approved'): ?>
                                        <p class="wpu-a11y-reminder"<?php echo $aisle_album_captions['has_captions'] ? ' hidden' : ''; ?>>
                                            <?php
                                            printf(
                                                /* translators: 1: WCAG 2.2 SC 1.2.2 link, 2: WCAG Common Failure F8 link */
                                                esc_html__('Accessibility reminder: Add WebVTT captions covering spoken dialogue and important sound effects before approving (%1$s, %2$s).', 'aisle-album'),
                                                '<a href="https://www.w3.org/TR/WCAG22/#captions-prerecorded" target="_blank" rel="noopener noreferrer">' . esc_html__('WCAG 2.2 SC 1.2.2', 'aisle-album') . '</a>',
                                                '<a href="https://www.w3.org/WAI/WCAG22/Techniques/failures/F8" target="_blank" rel="noopener noreferrer">' . esc_html__('Common Failure F8', 'aisle-album') . '</a>'
                                            );
                                            ?>
                                        </p>
                                    <?php endif; ?>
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

<div id="wpu-captions-modal" class="wpu-captions-modal" role="dialog" aria-modal="true" aria-labelledby="wpu-captions-modal-title" hidden>
    <div class="wpu-captions-dialog">
        <div class="wpu-captions-header">
            <h2 id="wpu-captions-modal-title"><?php esc_html_e('Video Captions & Transcript', 'aisle-album'); ?></h2>
            <button type="button" class="wpu-captions-close" aria-label="<?php esc_attr_e('Close captions editor', 'aisle-album'); ?>">&times;</button>
        </div>
        <p id="wpu-captions-subtitle" class="wpu-captions-subtitle"></p>
        <div id="wpu-captions-error" class="wpu-captions-error" role="alert" hidden></div>
        <form id="wpu-captions-form" class="wpu-captions-form">
            <input type="hidden" id="wpu-captions-photo-id" name="photo_id" value="">

            <div class="wpu-captions-row">
                <label for="wpu-captions-file"><?php esc_html_e('Upload WebVTT (.vtt) file', 'aisle-album'); ?></label>
                <input type="file" id="wpu-captions-file" accept=".vtt,text/vtt">
                <p class="description"><?php esc_html_e('Choosing a .vtt file loads its cues into the editor below so you can review or edit them before saving.', 'aisle-album'); ?></p>
            </div>

            <div class="wpu-captions-row">
                <label for="wpu-captions-lang"><?php esc_html_e('Caption language (BCP 47)', 'aisle-album'); ?></label>
                <input type="text" id="wpu-captions-lang" name="lang" list="wpu-captions-lang-list" class="regular-text"
                       value="<?php echo esc_attr(Aisle_Album_Video::get_default_language()); ?>"
                       placeholder="en-US">
                <datalist id="wpu-captions-lang-list">
                    <?php foreach (Aisle_Album_Video::get_supported_languages() as $aisle_album_code => $aisle_album_lang_label): ?>
                        <option value="<?php echo esc_attr($aisle_album_code); ?>"><?php echo esc_html($aisle_album_lang_label); ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="wpu-captions-row">
                <label for="wpu-captions-vtt"><?php esc_html_e('WebVTT captions', 'aisle-album'); ?></label>
                <textarea id="wpu-captions-vtt" name="vtt" rows="9" class="large-text code"
                          placeholder="<?php echo esc_attr("WEBVTT\n\n00:00:01.000 --> 00:00:04.500\nWelcome everyone to our wedding!\n\n00:00:05.000 --> 00:00:07.500\n[cheering and applause]"); ?>"></textarea>
                <p class="description"><?php esc_html_e('Must begin with WEBVTT and include at least one timestamp cue (HH:MM:SS.mmm --> HH:MM:SS.mmm or MM:SS.mmm --> MM:SS.mmm). Leave empty to remove captions.', 'aisle-album'); ?></p>
            </div>

            <div class="wpu-captions-row">
                <label for="wpu-captions-transcript"><?php esc_html_e('Full transcript (optional)', 'aisle-album'); ?></label>
                <textarea id="wpu-captions-transcript" name="transcript" rows="5" class="large-text"
                          placeholder="<?php esc_attr_e('Optional plain-text transcript shown in an expandable panel below the video player.', 'aisle-album'); ?>"></textarea>
            </div>

            <div class="wpu-captions-actions">
                <button type="submit" id="wpu-captions-save" class="button button-primary"><?php esc_html_e('Save Captions', 'aisle-album'); ?></button>
                <button type="button" class="button button-secondary wpu-captions-cancel"><?php esc_html_e('Cancel', 'aisle-album'); ?></button>
            </div>
        </form>
    </div>
</div>

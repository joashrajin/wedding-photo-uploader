<?php
/**
 * Shared video player rendering and WebVTT caption/transcript storage.
 *
 * Stores WebVTT captions, BCP 47 language codes, and optional plain-text
 * transcripts in WordPress attachment post meta, and renders consistent
 * accessible <video> markup for both the admin moderation screen and the
 * public gallery.
 *
 * @package Aisle_Album
 */

if (!defined('ABSPATH')) {
    exit;
}

class Aisle_Album_Video {
    /**
     * Post meta key storing the sanitized WebVTT text on a video attachment.
     */
    const META_VTT = '_aisle_album_captions_vtt';

    /**
     * Post meta key storing the BCP 47 language code for the WebVTT track.
     */
    const META_LANG = '_aisle_album_captions_lang';

    /**
     * Post meta key storing an optional plain-text transcript.
     */
    const META_TRANSCRIPT = '_aisle_album_captions_transcript';

    /**
     * Maximum byte length allowed for stored WebVTT or transcript text (512 KB).
     */
    const MAX_BYTES = 524288;

    /**
     * Default BCP 47 language code derived from the site locale.
     *
     * @return string
     */
    public static function get_default_language() {
        $locale = function_exists('get_locale') ? (string) get_locale() : 'en';
        $lang   = str_replace('_', '-', trim($locale));
        if (preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/', $lang)) {
            return $lang;
        }
        return 'en';
    }

    /**
     * Common BCP 47 language tags and human-readable labels.
     *
     * @return array<string, string>
     */
    public static function get_supported_languages() {
        return array(
            'en'    => __('English', 'aisle-album'),
            'en-US' => __('English (US)', 'aisle-album'),
            'en-GB' => __('English (UK)', 'aisle-album'),
            'es'    => __('Spanish', 'aisle-album'),
            'fr'    => __('French', 'aisle-album'),
            'de'    => __('German', 'aisle-album'),
            'it'    => __('Italian', 'aisle-album'),
            'pt'    => __('Portuguese', 'aisle-album'),
            'pt-BR' => __('Portuguese (Brazil)', 'aisle-album'),
            'nl'    => __('Dutch', 'aisle-album'),
            'pl'    => __('Polish', 'aisle-album'),
            'zh-CN' => __('Chinese (Simplified)', 'aisle-album'),
            'zh-TW' => __('Chinese (Traditional)', 'aisle-album'),
            'ja'    => __('Japanese', 'aisle-album'),
            'ko'    => __('Korean', 'aisle-album'),
            'hi'    => __('Hindi', 'aisle-album'),
            'ar'    => __('Arabic', 'aisle-album'),
        );
    }

    /**
     * Sanitize a BCP 47 language code, falling back to the site locale.
     *
     * @param string $lang Raw language tag.
     * @return string
     */
    public static function sanitize_language($lang) {
        $lang = str_replace('_', '-', trim((string) $lang));
        if (preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/', $lang)) {
            $parts    = explode('-', $lang);
            $parts[0] = strtolower($parts[0]);
            for ($i = 1, $count = count($parts); $i < $count; $i++) {
                if (strlen($parts[$i]) === 2) {
                    $parts[$i] = strtoupper($parts[$i]);
                } elseif (strlen($parts[$i]) === 4) {
                    $parts[$i] = ucfirst(strtolower($parts[$i]));
                } else {
                    $parts[$i] = strtolower($parts[$i]);
                }
            }
            return implode('-', $parts);
        }
        return self::get_default_language();
    }

    /**
     * Human-readable track label for a BCP 47 language tag.
     *
     * @param string $lang BCP 47 language tag.
     * @return string
     */
    public static function get_language_label($lang) {
        $lang      = self::sanitize_language($lang);
        $languages = self::get_supported_languages();
        if (isset($languages[$lang])) {
            return $languages[$lang];
        }
        $primary = explode('-', $lang)[0];
        if (isset($languages[$primary])) {
            return sprintf('%s (%s)', $languages[$primary], $lang);
        }
        return $lang;
    }

    /**
     * Validate and sanitize WebVTT text.
     *
     * Strips raw HTML tags, normalizes line endings, enforces the 512 KB cap,
     * requires a leading WEBVTT header, and requires at least one valid
     * HH:MM:SS.mmm --> HH:MM:SS.mmm or MM:SS.mmm --> MM:SS.mmm cue timestamp.
     *
     * @param string $raw Raw WebVTT text.
     * @return string|WP_Error Sanitized WebVTT text or WP_Error on failure.
     */
    public static function validate_and_sanitize_vtt($raw) {
        $vtt = (string) $raw;
        // Strip UTF-8 BOM if present.
        if (substr($vtt, 0, 3) === "\xEF\xBB\xBF") {
            $vtt = substr($vtt, 3);
        }
        $vtt = str_replace(array("\r\n", "\r"), "\n", $vtt);
        $vtt = trim(wp_strip_all_tags($vtt));

        if ($vtt === '') {
            return '';
        }

        if (strlen($vtt) > self::MAX_BYTES) {
            return new WP_Error(
                'aisle_album_vtt_too_large',
                __('Captions exceed the 512 KB size limit.', 'aisle-album')
            );
        }

        if (!preg_match('/^WEBVTT(?:[ \t][^\n]*)?(?:\n|$)/', $vtt)) {
            return new WP_Error(
                'aisle_album_vtt_missing_header',
                __('WebVTT captions must begin with a "WEBVTT" header on the first line.', 'aisle-album')
            );
        }

        $cue_pattern = '/^(?:\d{2,}:)?[0-5]\d:[0-5]\d\.\d{3}[ \t]+-->[ \t]+(?:\d{2,}:)?[0-5]\d:[0-5]\d\.\d{3}(?:[ \t]+[^\n]*)?$/m';
        if (!preg_match($cue_pattern, $vtt)) {
            return new WP_Error(
                'aisle_album_vtt_missing_cue',
                __('WebVTT captions must include at least one valid timestamp cue (for example, 00:00:01.000 --> 00:00:04.500 or 00:01.000 --> 00:04.500).', 'aisle-album')
            );
        }

        return $vtt . "\n";
    }

    /**
     * Sanitize an optional plain-text transcript.
     *
     * @param string $raw Raw transcript text.
     * @return string|WP_Error Sanitized transcript or WP_Error if over size cap.
     */
    public static function sanitize_transcript($raw) {
        $text = str_replace(array("\r\n", "\r"), "\n", (string) $raw);
        $text = trim(wp_strip_all_tags($text));

        if (strlen($text) > self::MAX_BYTES) {
            return new WP_Error(
                'aisle_album_transcript_too_large',
                __('Transcript exceeds the 512 KB size limit.', 'aisle-album')
            );
        }

        return $text;
    }

    /**
     * Read caption and transcript metadata for a video attachment.
     *
     * @param int $attachment_id WordPress attachment ID.
     * @return array{
     *     vtt: string,
     *     lang: string,
     *     label: string,
     *     transcript: string,
     *     has_captions: bool,
     *     has_transcript: bool,
     *     version: string
     * }
     */
    public static function get_captions($attachment_id) {
        $attachment_id = absint($attachment_id);
        $vtt           = $attachment_id ? (string) get_post_meta($attachment_id, self::META_VTT, true) : '';
        $stored_lang   = $attachment_id ? (string) get_post_meta($attachment_id, self::META_LANG, true) : '';
        $transcript    = $attachment_id ? (string) get_post_meta($attachment_id, self::META_TRANSCRIPT, true) : '';
        $lang          = self::sanitize_language($stored_lang);
        $has_captions  = trim($vtt) !== '';

        return array(
            'vtt'            => $vtt,
            'lang'           => $lang,
            'label'          => self::get_language_label($lang),
            'transcript'     => $transcript,
            'has_captions'   => $has_captions,
            'has_transcript' => trim($transcript) !== '',
            'version'        => $has_captions ? substr(md5($vtt), 0, 8) : '',
        );
    }

    /**
     * Validate and save captions and optional transcript to attachment post meta.
     * Does not modify existing metadata if validation fails.
     *
     * @param int    $attachment_id WordPress attachment ID.
     * @param string $raw_vtt       Raw WebVTT text (empty string clears captions).
     * @param string $raw_lang      BCP 47 language code.
     * @param string $raw_transcript Optional plain-text transcript.
     * @return array|WP_Error Updated caption data or WP_Error on validation failure.
     */
    public static function save_captions($attachment_id, $raw_vtt, $raw_lang, $raw_transcript = '') {
        $attachment_id = absint($attachment_id);
        if (!$attachment_id) {
            return new WP_Error('aisle_album_invalid_attachment', __('Invalid video attachment.', 'aisle-album'));
        }

        $vtt = self::validate_and_sanitize_vtt($raw_vtt);
        if (is_wp_error($vtt)) {
            return $vtt;
        }

        $transcript = self::sanitize_transcript($raw_transcript);
        if (is_wp_error($transcript)) {
            return $transcript;
        }

        $lang = self::sanitize_language($raw_lang);

        if ($vtt !== '') {
            update_post_meta($attachment_id, self::META_VTT, wp_slash($vtt));
            update_post_meta($attachment_id, self::META_LANG, $lang);
        } else {
            delete_post_meta($attachment_id, self::META_VTT);
            delete_post_meta($attachment_id, self::META_LANG);
        }

        if ($transcript !== '') {
            update_post_meta($attachment_id, self::META_TRANSCRIPT, wp_slash($transcript));
        } else {
            delete_post_meta($attachment_id, self::META_TRANSCRIPT);
        }

        return self::get_captions($attachment_id);
    }

    /**
     * Delete all caption and transcript metadata for an attachment.
     *
     * @param int $attachment_id WordPress attachment ID.
     */
    public static function delete_captions($attachment_id) {
        $attachment_id = absint($attachment_id);
        if (!$attachment_id) {
            return;
        }
        delete_post_meta($attachment_id, self::META_VTT);
        delete_post_meta($attachment_id, self::META_LANG);
        delete_post_meta($attachment_id, self::META_TRANSCRIPT);
    }

    /**
     * Build the same-origin WebVTT delivery URL for a video upload row.
     *
     * @param int    $item_id       Row ID in aisle_album_uploads.
     * @param bool   $include_nonce Whether to include the admin nonce (required for unapproved videos).
     * @param string $version       Optional cache-busting hash.
     * @return string
     */
    public static function get_track_url($item_id, $include_nonce = false, $version = '') {
        $args = array(
            'action'   => 'aisle_album_captions',
            'photo_id' => absint($item_id),
        );
        if ($include_nonce) {
            $args['_ajax_nonce'] = wp_create_nonce('aisle_album_captions');
        }
        if ($version !== '') {
            $args['v'] = sanitize_key($version);
        }
        return add_query_arg($args, admin_url('admin-ajax.php'));
    }

    /**
     * Build standardized HTML data-* attributes for gallery video tiles.
     *
     * @param object $item      Upload row from aisle_album_uploads.
     * @param string $video_url Public video URL.
     * @param string $caption   Uploader credit caption (or empty string).
     * @return array<string, string>
     */
    public static function get_gallery_data_attributes($item, $video_url, $caption = '') {
        $captions = self::get_captions($item->image_id);
        $attrs    = array(
            'data-video-url' => esc_url($video_url),
            'data-caption'   => $caption,
        );

        if ($captions['has_captions']) {
            $attrs['data-track-url']   = esc_url(self::get_track_url($item->id, false, $captions['version']));
            $attrs['data-track-lang']  = $captions['lang'];
            $attrs['data-track-label'] = $captions['label'];
        }

        if ($captions['has_transcript']) {
            $attrs['data-transcript'] = $captions['transcript'];
        }

        return $attrs;
    }

    /**
     * Render a shared, accessible HTML5 video player with optional WebVTT
     * captions track and expandable transcript disclosure panel.
     *
     * @param array $args {
     *     Player options.
     *
     *     @type string $video_url    Video source URL.
     *     @type string $track_url    Optional WebVTT track URL. Omitted if empty.
     *     @type string $track_lang   BCP 47 language code for the track.
     *     @type string $track_label  Human-readable label for the track.
     *     @type string $transcript   Optional plain-text transcript.
     *     @type string $preload      Preload attribute ('metadata', 'none', 'auto'). Default 'metadata'.
     *     @type int    $width        Optional width attribute.
     *     @type int    $height       Optional height attribute.
     *     @type string $video_class  Optional CSS class for the <video> element.
     *     @type bool   $show_transcript Whether to render the <details> transcript panel. Default true.
     *     @type bool   $lazy         Whether to emit data-src instead of src for IntersectionObserver lazy loading. Default false.
     * }
     * @return string Rendered HTML.
     */
    public static function render_player($args) {
        $defaults = array(
            'video_url'       => '',
            'track_url'       => '',
            'track_lang'      => self::get_default_language(),
            'track_label'     => '',
            'transcript'      => '',
            'preload'         => 'metadata',
            'width'           => 0,
            'height'          => 0,
            'video_class'     => '',
            'show_transcript' => true,
            'lazy'            => false,
        );
        $args = array_merge($defaults, is_array($args) ? $args : array());

        $lang  = self::sanitize_language($args['track_lang']);
        $label = $args['track_label'] !== '' ? (string) $args['track_label'] : self::get_language_label($lang);

        $video_attrs = array();
        if ($args['video_class'] !== '') {
            $video_attrs[] = 'class="' . esc_attr($args['video_class']) . '"';
        }
        if ($args['video_url'] !== '') {
            $src_attr      = !empty($args['lazy']) ? 'data-src' : 'src';
            $video_attrs[] = $src_attr . '="' . esc_url($args['video_url']) . '"';
        }
        if (!empty($args['width'])) {
            $video_attrs[] = 'width="' . absint($args['width']) . '"';
        }
        if (!empty($args['height'])) {
            $video_attrs[] = 'height="' . absint($args['height']) . '"';
        }
        if ($args['preload'] !== '') {
            $video_attrs[] = 'preload="' . esc_attr($args['preload']) . '"';
        }
        $video_attrs[] = 'controls';
        $video_attrs[] = 'playsinline';

        ob_start();
        ?>
        <video <?php echo implode(' ', $video_attrs); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute is escaped above. ?>>
            <?php if ($args['track_url'] !== ''): ?>
                <track kind="captions"
                       src="<?php echo esc_url($args['track_url']); ?>"
                       srclang="<?php echo esc_attr($lang); ?>"
                       label="<?php echo esc_attr($label); ?>"
                       default>
            <?php endif; ?>
            <?php esc_html_e('Your browser does not support the video tag.', 'aisle-album'); ?>
        </video>
        <?php if ($args['show_transcript']): ?>
            <details class="wpu-video-transcript"<?php echo trim((string) $args['transcript']) === '' ? ' hidden' : ''; ?>>
                <summary><?php esc_html_e('Transcript', 'aisle-album'); ?></summary>
                <div class="wpu-video-transcript-body"><?php echo esc_html((string) $args['transcript']); ?></div>
            </details>
        <?php endif; ?>
        <?php
        return trim(ob_get_clean());
    }
}

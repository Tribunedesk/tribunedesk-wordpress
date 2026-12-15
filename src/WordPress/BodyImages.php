<?php
declare(strict_types=1);

namespace TribuneDesk\WordPress;

use TribuneDesk\Protocol\BodyFigures;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turns `<figure>` blocks with a library photo into what "Insert into post" gives in the classic
 * editor: `[caption]<img class="size-full wp-image-N">…[/caption]` or a bare `<img>`. Finding and
 * replacing the figures is `Protocol\BodyFigures` (plain PHP); this class holds the WordPress part.
 */
final class BodyImages
{
    /**
     * Seconds for all image downloads inside one delivery: body photos first, then the featured
     * image in what is left (2.7.1; before, 10 s here and 15 s more for the featured image).
     */
    public const DELIVERY_BUDGET = 12;
    public const RETRY_HOOK      = 'tribunedesk_body_images_retry';

    /**
     * @param bool $hinted_only retry mode: touch only figures carrying `data-td-asset-id`
     * @return array{html: string, pending: bool, created: int[]}
     *         pending = a figure with `data-td-asset-id` was left unconverted (budget, failure);
     *         created = IDs of attachments created by this call
     */
    public static function convert(string $html, int $post_id, float $budget_seconds, bool $hinted_only = false): array
    {
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $deadline = microtime(true) + $budget_seconds;
        $pending  = false;
        $created  = [];

        $out = BodyFigures::replace(
            $html,
            static function (array $figure) use ($post_id, $deadline, $hinted_only, &$pending, &$created): ?string {
                return self::convert_figure($figure, $post_id, $deadline, $hinted_only, $pending, $created);
            }
        );

        return ['html' => $out, 'pending' => $pending, 'created' => $created];
    }

    /**
     * @param array{src: string, alt: string, caption: string, align: string, asset_id: string, cms_media_id: string} $figure
     * @param int[] $created
     * @return string|null null = leave the figure as it is
     */
    private static function convert_figure(array $figure, int $post_id, float $deadline, bool $hinted_only, bool &$pending, array &$created): ?string
    {
        $src      = $figure['src'];
        $alt      = $figure['alt'];
        $caption  = $figure['caption'];
        $asset_id = $figure['asset_id'];
        $cms_id   = ctype_digit($figure['cms_media_id']) ? (int) $figure['cms_media_id'] : 0;
        $hinted   = $asset_id !== '';

        if ($hinted_only && !$hinted) {
            return null;
        }

        $id = null;
        if ($hinted) {
            $hints = ['asset_id' => $asset_id];
            if ($cms_id > 0) {
                $hints['cms_attachment_id'] = $cms_id;
            }
            // The texts go only into an attachment created for a file already in uploads (2.8.3).
            $id = MediaHandler::find_existing($src, $hints, self::texts($alt, $caption));
        } elseif ($src !== '') {
            // No hint: only an attachment that already exists — never a new one for a file nobody pointed at.
            $id = MediaHandler::find_by_url_only($src);
        }

        if ($id !== null) {
            if ($hinted) {
                update_post_meta($id, MediaHandler::META_ASSET_ID, $asset_id);
            }
        } elseif ($hinted) {
            if (!ImageHosts::allows($src, ImageHosts::current())) {
                // A refused host fails the same way on every retry: log it once, do not schedule one.
                self::log_failure($src, $post_id);

                return null;
            }
            $id = self::download($src, $alt, $caption, $asset_id, $post_id, $deadline);
            if ($id === null) {
                $pending = true;
                self::log_failure($src, $post_id);

                return null;
            }
            $created[] = $id;
        } else {
            return null;
        }

        $result = get_image_send_to_editor($id, $caption, '', $figure['align'], '', false, 'full', $alt);

        return is_string($result) && $result !== '' ? $result : null;
    }

    private static function download(string $src, string $alt, string $caption, string $asset_id, int $post_id, float $deadline): ?int
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0 || $src === '') {
            return null;
        }

        $id = MediaHandler::sideload_from_url(
            $src,
            MediaHandler::file_name('', $alt, $src),
            $post_id,
            null,
            null,
            max(1, (int) ceil($remaining))
        );
        if ($id === null) {
            return null;
        }

        add_post_meta($id, '_source_url', $src);
        update_post_meta($id, MediaHandler::META_FROM_TD, 1);
        update_post_meta($id, MediaHandler::META_ASSET_ID, $asset_id);
        MediaHandler::apply_metadata_to_attachment($id, self::texts($alt, $caption));

        return $id;
    }

    /** Posts read per query by fill_missing_texts(). */
    private const FILL_BATCH = 200;

    /**
     * One-off repair (2.8.3; 2.8.4 one pass): attachments that 2.5.0–2.8.2 created for a file
     * already in uploads (meta `_hf_from_td` without `_source_url`) got no alt and no caption,
     * although the post shows both. Their empty fields are filled from the oldest Tribune Desk
     * post (meta `_aw_article_id`) that shows the attachment (`wp-image-N`); a field that holds
     * anything is left alone. Only those posts are read, once: a query per attachment over every
     * post did not finish in 5 minutes on a site with 870 000 posts. $apply = false only reports.
     *
     * @return list<array{id: int, post_id: int, alt?: string, caption?: string}> attachments filled (or to fill)
     */
    public static function fill_missing_texts(bool $apply): array
    {
        global $wpdb;

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} td ON td.post_id = p.ID AND td.meta_key = %s
             LEFT JOIN {$wpdb->postmeta} src ON src.post_id = p.ID AND src.meta_key = '_source_url'
             WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND src.meta_id IS NULL
             ORDER BY p.ID ASC",
            MediaHandler::META_FROM_TD,
            'image/%'
        ));

        $missing = [];
        foreach (array_map('intval', is_array($ids) ? $ids : []) as $id) {
            $fields = [
                'alt'     => trim((string) get_post_meta($id, MediaMetaSync::META_ALT, true)) === '',
                'caption' => trim((string) get_post_field('post_excerpt', $id)) === '',
            ];
            if ($fields['alt'] || $fields['caption']) {
                $missing[$id] = $fields;
            }
        }
        $found = $missing === [] ? [] : self::texts_in_td_posts($missing);

        $out = [];
        foreach ($missing as $id => $fields) {
            if (!isset($found[$id])) {
                continue;
            }
            $texts = [];
            foreach ($fields as $field => $empty) {
                if ($empty && $found[$id][$field] !== '') {
                    $texts[$field] = $found[$id][$field];
                }
            }
            if ($texts === []) {
                continue;
            }
            if ($apply) {
                MediaHandler::apply_metadata_to_attachment($id, $texts);
            }
            $out[] = ['id' => $id, 'post_id' => $found[$id]['post_id']] + $texts;
        }

        return $out;
    }

    /**
     * Alt and caption of the wanted attachments in the oldest Tribune Desk post showing each.
     *
     * @param array<int, mixed> $wanted attachment id => anything
     * @return array<int, array{post_id: int, alt: string, caption: string}>
     */
    private static function texts_in_td_posts(array $wanted): array
    {
        global $wpdb;

        $found = [];
        $after = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_content FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = %s
                 WHERE p.post_type NOT IN ('attachment', 'revision') AND p.ID > %d
                 ORDER BY p.ID ASC LIMIT %d",
                PostWriter::META_ARTICLE_ID,
                $after,
                self::FILL_BATCH
            ));
            $rows = is_array($rows) ? $rows : [];
            foreach ($rows as $row) {
                $after = (int) $row->ID;
                foreach (self::images_in($wanted, (string) $row->post_content) as $id => $texts) {
                    $found[$id] ??= ['post_id' => $after] + $texts;
                }
            }
        } while (count($rows) === self::FILL_BATCH && count($found) < count($wanted));

        return $found;
    }

    /**
     * @param array<int, mixed> $wanted
     * @return array<int, array{alt: string, caption: string}> wanted attachments shown in $content
     */
    private static function images_in(array $wanted, string $content): array
    {
        if (strpos($content, 'wp-image-') === false) {
            return [];
        }
        $out = [];
        // A [caption] block first: its image takes the caption text after it.
        preg_match_all('#\[caption\b[^\]]*\]\s*(?:<a\b[^>]*>\s*)?(<img\b[^>]*>)(.*?)\[/caption\]#is', $content, $blocks, PREG_SET_ORDER);
        foreach ($blocks as $m) {
            $id = self::image_id($m[1]);
            if ($id !== null && isset($wanted[$id]) && !isset($out[$id])) {
                $out[$id] = [
                    'alt'     => self::alt_of($m[1]),
                    'caption' => trim(html_entity_decode(wp_strip_all_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                ];
            }
        }
        preg_match_all('#<img\b[^>]*>#i', $content, $tags);
        foreach ($tags[0] as $tag) {
            $id = self::image_id($tag);
            if ($id !== null && isset($wanted[$id]) && !isset($out[$id])) {
                $out[$id] = ['alt' => self::alt_of($tag), 'caption' => ''];
            }
        }

        return $out;
    }

    private static function image_id(string $tag): ?int
    {
        return preg_match('/\bwp-image-(\d+)(?!\d)/', $tag, $m) === 1 ? (int) $m[1] : null;
    }

    private static function alt_of(string $tag): string
    {
        return preg_match('/\balt\s*=\s*"([^"]*)"/i', $tag, $a) === 1
            ? trim(html_entity_decode($a[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            : '';
    }

    /** @return array{alt: string, caption: string} texts of a figure for its attachment */
    private static function texts(string $alt, string $caption): array
    {
        return ['alt' => $alt, 'caption' => wp_strip_all_tags($caption)];
    }

    private static function log_failure(string $src, int $post_id): void
    {
        DeliveriesLog::record(
            'body_images',
            $post_id > 0 ? $post_id : null,
            'error',
            sprintf(
                /* translators: %s: image host name */
                __('body image not imported (host outside image_hosts, download error or time budget used up): %s', 'tribune-desk'),
                (string) wp_parse_url($src, PHP_URL_HOST)
            ),
            DeliveriesLog::KIND_MEDIA
        );
    }
}

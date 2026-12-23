<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if (!defined('WP_CLI') || !WP_CLI) return;

/**
 * Henkan image conversion from the command line.
 */
class Henkan_CLI {

    /**
     * Counts the media-library images that still need converting.
     *
     * ## EXAMPLES
     *     wp henkan scan
     */
    public function scan($args, $assoc_args) {
        $settings = henkan_get_settings();
        $only_missing = $settings['bulk_only_unconverted'];
        WP_CLI::line( __( 'Starting scan...', 'henkan-webp-avif-converter' ) );
        $items = $this->get_items_to_process(!$only_missing, -1, 0);
        /* translators: %d: Number of images found */
        WP_CLI::success( sprintf( __( 'Found: %d images.', 'henkan-webp-avif-converter' ), count($items) ) );
    }

    /**
     * Converts media-library images.
     *
     * ## OPTIONS
     *
     * [--force]
     * : Re-encode images that are already converted (needs the original JPEG/PNG).
     *
     * [--limit=<number>]
     * : Max. number of images (default 100, -1 = all).
     *
     * [--after-id=<id>]
     * : Start after this attachment ID.
     *
     * [--ids=<ids>]
     * : Comma-separated attachment IDs; ignores --limit and --after-id.
     *
     * [--format=<format>]
     * : Only create this format (webp, avif or jxl), even if it is not enabled in the settings.
     *
     * [--quality=<quality>]
     * : Quality for this run (1-100); re-encodes like --force.
     *
     * [--dry-run]
     * : Only list the images that would be converted.
     *
     * [--workers=<number>]
     * : Convert in this many parallel processes (1-8, default 1). For large imports.
     *
     * [--worker]
     * : Internal: used by --workers for the child processes.
     *
     * ## EXAMPLES
     *     wp henkan convert
     *     wp henkan convert --limit=-1 --force
     *     wp henkan convert --ids=12,34 --format=avif
     *     wp henkan convert --limit=-1 --workers=4
     */
    public function convert($args, $assoc_args) {
        $force    = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'force', false);
        $limit    = (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'limit', 100);
        $after_id = (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'after-id', 0);
        $dry_run  = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'dry-run', false);
        $quality  = (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'quality', 0);
        $format   = strtolower((string) \WP_CLI\Utils\get_flag_value($assoc_args, 'format', ''));
        $workers  = max(1, min(8, (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'workers', 1)));
        $is_child = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'worker', false);
        if ($is_child) {
            $workers = 1;
            $GLOBALS['henkan_defer_stats']  = true;
            $GLOBALS['henkan_stats_buffer'] = [];
        }

        if ($quality < 0 || $quality > 100) WP_CLI::error( __( '--quality must be 1-100.', 'henkan-webp-avif-converter' ) );
        if ($format !== '') {
            if (!in_array($format, ['webp', 'avif', 'jxl'], true)) WP_CLI::error( __( '--format must be webp, avif or jxl.', 'henkan-webp-avif-converter' ) );
            // Only this format for this run
            add_filter('henkan_settings', function ($s) use ($format) {
                foreach (['webp', 'avif', 'jxl'] as $f) $s['enable_' . $f] = ($f === $format) ? 1 : 0;
                return $s;
            });
        }

        $settings = henkan_get_settings();
        $process_all = ($force || $quality > 0) ? true : !$settings['bulk_only_unconverted'];

        $ids = $this->parse_ids($assoc_args);
        $items = $ids !== null ? $ids : $this->get_items_to_process($process_all, $limit, $after_id);
        $total = count($items);

        if ($total === 0) {
            WP_CLI::success( __( 'No images to process.', 'henkan-webp-avif-converter' ) );
            return;
        }

        if ($dry_run) {
            foreach ($items as $id) WP_CLI::line($id . "\t" . (string) get_attached_file($id));
            /* translators: %d: Number of images */
            WP_CLI::success( sprintf( __( 'Dry run: %d images would be converted.', 'henkan-webp-avif-converter' ), $total ) );
            return;
        }

        if ($workers > 1 && $total > 1) {
            $this->run_workers($items, $workers, $assoc_args, $settings);
            return;
        }

        $progress = $is_child ? null : \WP_CLI\Utils\make_progress_bar( __( 'Processing images...', 'henkan-webp-avif-converter' ), $total );
        $ok = 0; $skipped = 0; $failed = 0;
        foreach ($items as $id) {
            $res = henkan_convert_attachment($id, ['force' => $force, 'quality' => $quality]);
            if (!empty($res['success'])) $ok++;
            elseif (!empty($res['skipped']) && empty($res['failed'])) $skipped++;
            else { $failed++; WP_CLI::debug('ID ' . $id . ': ' . implode(', ', $res['failed']), 'henkan'); }
            if ($progress) $progress->tick();
        }
        if ($progress) $progress->finish();

        if ($is_child) {
            // Machine-readable result for the parent process (no cache purge here, the parent does it once)
            $buf = $GLOBALS['henkan_stats_buffer'] ?? [];
            WP_CLI::line('HENKAN_WORKER ' . wp_json_encode(['ok' => $ok, 'skipped' => $skipped, 'failed' => $failed, 'bytes' => (int) ($buf['bytes'] ?? 0), 'files' => (int) ($buf['files'] ?? 0)]));
            return;
        }

        if(!empty($settings['auto_clear_cache'])) {
            henkan_trigger_cache_clear();
            WP_CLI::line( __( 'Cache cleared.', 'henkan-webp-avif-converter' ) );
        }
        /* translators: 1: Converted, 2: Kept as original, 3: Failed */
        $summary = sprintf( __( 'Done. Converted: %1$d, original kept (not smaller): %2$d, failed: %3$d.', 'henkan-webp-avif-converter' ), $ok, $skipped, $failed );
        $failed ? WP_CLI::warning($summary . ' ' . __( 'Run with --debug=henkan for details.', 'henkan-webp-avif-converter' )) : WP_CLI::success($summary);
    }

    /**
     * Deletes converted WebP/AVIF/JXL files (only where the original JPEG/PNG still exists).
     *
     * ## OPTIONS
     *
     * [--ids=<ids>]
     * : Comma-separated attachment IDs.
     *
     * [--all]
     * : Revert every converted media-library image.
     *
     * [--yes]
     * : Do not ask for confirmation with --all.
     *
     * [--dry-run]
     * : Only list what would be reverted.
     *
     * ## EXAMPLES
     *     wp henkan revert --ids=12,34
     *     wp henkan revert --all --yes
     */
    public function revert($args, $assoc_args) {
        $all     = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'all', false);
        $dry_run = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'dry-run', false);
        $ids     = $this->parse_ids($assoc_args);
        if ($ids === null && !$all) WP_CLI::error( __( 'Use --ids=<ids> or --all.', 'henkan-webp-avif-converter' ) );

        if ($ids === null) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table (CLI)
            $ids = array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT attachment_id FROM %i ORDER BY attachment_id ASC', $wpdb->prefix . 'henkan_data')));
        }
        if (empty($ids)) { WP_CLI::success( __( 'Nothing to revert.', 'henkan-webp-avif-converter' ) ); return; }

        if ($dry_run) {
            foreach ($ids as $id) WP_CLI::line($id . "\t" . (henkan_attachment_has_original($id) ? 'revert' : 'skip (original deleted)'));
            return;
        }
        if ($all) {
            /* translators: %d: Number of images */
            WP_CLI::confirm( sprintf( __( 'Delete the converted files of %d images?', 'henkan-webp-avif-converter' ), count($ids) ), $assoc_args );
        }

        $done = 0; $skip = 0; $files = 0;
        $progress = \WP_CLI\Utils\make_progress_bar( __( 'Reverting...', 'henkan-webp-avif-converter' ), count($ids) );
        foreach ($ids as $id) {
            $r = henkan_revert_attachment($id);
            if ($r['ok']) { $done++; $files += $r['removed']; } else { $skip++; }
            $progress->tick();
        }
        $progress->finish();
        if (!empty(henkan_get_settings()['auto_clear_cache'])) henkan_trigger_cache_clear();
        /* translators: 1: Reverted images, 2: Deleted files, 3: Skipped images */
        WP_CLI::success( sprintf( __( 'Reverted %1$d images (%2$d files deleted), skipped %3$d (original deleted).', 'henkan-webp-avif-converter' ), $done, $files, $skip ) );
    }

    /**
     * Shows conversion statistics.
     *
     * ## OPTIONS
     *
     * [--recalculate]
     * : Measure the saved space from the files on disk and store the result.
     *
     * [--months=<number>]
     * : Also show space saved and converted images per month (last N months, max. 24).
     *
     * ## EXAMPLES
     *     wp henkan stats
     */
    public function stats($args, $assoc_args) {
        global $wpdb;
        $table = $wpdb->prefix . 'henkan_data';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table (CLI)
        $converted = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count by post meta (CLI)
        $skipped = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_henkan_state', 'skipped'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count by post meta (CLI)
        $failed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_henkan_state', 'failed'));

        if (\WP_CLI\Utils\get_flag_value($assoc_args, 'recalculate', false)) {
            update_option('henkan_total_savings_bytes', $this->measure_savings(), false);
        }

        $rows = [
            ['key' => __( 'Converted images', 'henkan-webp-avif-converter' ), 'value' => $converted],
            ['key' => __( 'Original kept (not smaller)', 'henkan-webp-avif-converter' ), 'value' => $skipped],
            ['key' => __( 'Failed', 'henkan-webp-avif-converter' ), 'value' => $failed],
            ['key' => __( 'Space saved', 'henkan-webp-avif-converter' ), 'value' => size_format((int) get_option('henkan_total_savings_bytes', 0)) ?: '0 B'],
        ];
        \WP_CLI\Utils\format_items('table', $rows, ['key', 'value']);

        $months = (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'months', 0);
        if ($months > 0) {
            $mrows = [];
            foreach (henkan_get_monthly_stats(min(24, $months)) as $month => $m) {
                $mrows[] = ['month' => $month, 'saved' => size_format((int) ($m['bytes'] ?? 0)) ?: '0 B', 'images' => (int) ($m['files'] ?? 0)];
            }
            $mrows ? \WP_CLI\Utils\format_items('table', $mrows, ['month', 'saved', 'images']) : WP_CLI::line( __( 'No monthly statistics yet (collected since Henkan 2.7.0).', 'henkan-webp-avif-converter' ) );
        }
    }

    /**
     * Lists identical or similar images in the media library (report only, nothing is changed).
     *
     * Needs "Duplicate Detection" in the Smart Options.
     *
     * ## OPTIONS
     *
     * [--scan]
     * : First compute missing fingerprints for all images of the media library.
     *
     * [--similar]
     * : List similar images (same picture in another size or compression) instead of identical ones.
     *
     * [--limit=<number>]
     * : Max. number of groups (default 50).
     *
     * [--format=<format>]
     * : table, csv or json (default table).
     *
     * ## EXAMPLES
     *     wp henkan duplicates --scan
     *     wp henkan duplicates --similar
     *     wp henkan duplicates --format=csv
     */
    public function duplicates($args, $assoc_args) {
        $settings = henkan_get_settings();
        if (empty($settings['duplicate_detection'])) {
            WP_CLI::error( __( 'Turn on "Duplicate Detection" in the Henkan Smart Options first.', 'henkan-webp-avif-converter' ) );
        }
        if (\WP_CLI\Utils\get_flag_value($assoc_args, 'scan', false)) {
            global $wpdb;
            $last = 0; $done = 0;
            WP_CLI::line( __( 'Computing missing fingerprints...', 'henkan-webp-avif-converter' ) );
            do {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- keyset paging over image attachments without fingerprint (CLI)
                $ids = $wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.ID > %d AND p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND m.meta_id IS NULL ORDER BY p.ID ASC LIMIT 500", '_henkan_hash', $last, 'image/%'));
                foreach ($ids as $id) { $last = (int) $id; henkan_store_hash($last, $settings); $done++; }
                if ($done && $done % 5000 === 0) WP_CLI::line( (string) $done );
            } while (count($ids) === 500);
            // Visual fingerprints of images whose SHA-1 was stored before 2.7.1
            if (henkan_install_visual_hash()) {
                $last = 0; $seen = 0;
                do {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table, keyset paging (CLI)
                    $ids = $wpdb->get_col($wpdb->prepare('SELECT attachment_id FROM %i WHERE attachment_id > %d AND visual_hash IS NULL ORDER BY attachment_id ASC LIMIT 500', $wpdb->prefix . 'henkan_data', $last));
                    foreach ($ids as $id) {
                        $last = (int) $id; $seen++;
                        $file = get_attached_file($last);
                        if ($file && file_exists($file)) henkan_store_visual_hash($last, $file);
                        if ($seen % 5000 === 0) WP_CLI::line( (string) $seen );
                    }
                    wp_cache_flush_runtime();
                } while (count($ids) === 500);
            }
            /* translators: %d: Number of images */
            WP_CLI::line( sprintf( __( '%d fingerprints added.', 'henkan-webp-avif-converter' ), $done ) );
        }

        $limit  = max(1, (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'limit', 50));
        $format = (string) \WP_CLI\Utils\get_flag_value($assoc_args, 'format', 'table');
        $rows = [];
        $similar = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'similar', false);
        foreach ($similar ? henkan_find_similar($limit) : henkan_find_duplicates($limit) as $g) {
            $rows[] = ['count' => $g['count'], 'ids' => implode(',', $g['ids']), 'hash' => substr($g['hash'], 0, 12)];
        }
        if (!$rows) { WP_CLI::success( __( 'No duplicates found.', 'henkan-webp-avif-converter' ) ); return; }
        \WP_CLI\Utils\format_items(in_array($format, ['table', 'csv', 'json'], true) ? $format : 'table', $rows, ['count', 'ids', 'hash']);
    }

    /**
     * Checks the converted files on disk (report only, nothing is changed or deleted).
     *
     * Finds missing, incomplete and unreadable WebP/AVIF/JXL files. Where the original JPEG/PNG
     * still exists, the pictures are compared as well.
     *
     * ## OPTIONS
     *
     * [--limit=<number>]
     * : Max. number of images (default 1000, -1 = all).
     *
     * [--after-id=<id>]
     * : Start after this attachment ID (not a number of images). The command prints the ID for the
     *   next step.
     *
     * [--ids=<ids>]
     * : Comma-separated attachment IDs; ignores --limit and --after-id.
     *
     * [--shared]
     * : Instead, list converted files that are the main file of more than one attachment. This is
     *   the trace of uploads with the same name before Henkan 2.7.1. Translation plugins share
     *   files on purpose.
     *
     * [--format=<format>]
     * : table, csv or json (default table).
     *
     * ## EXAMPLES
     *     wp henkan verify
     *     wp henkan verify --limit=-1 --format=csv > report.csv
     *     wp henkan verify --shared
     */
    public function verify($args, $assoc_args) {
        global $wpdb;
        $format = (string) \WP_CLI\Utils\get_flag_value($assoc_args, 'format', 'table');
        if (!in_array($format, ['table', 'csv', 'json'], true)) $format = 'table';
        $rows = [];

        if (\WP_CLI\Utils\get_flag_value($assoc_args, 'shared', false)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- on-demand report (CLI)
            $found = $wpdb->get_results("SELECT meta_value AS f, COUNT(*) AS c, SUBSTRING_INDEX(GROUP_CONCAT(post_id ORDER BY post_id), ',', 40) AS ids FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND (meta_value LIKE '%.webp' OR meta_value LIKE '%.avif' OR meta_value LIKE '%.jxl') GROUP BY BINARY meta_value, meta_value HAVING c > 1 ORDER BY c DESC");
            foreach ((array) $found as $r) $rows[] = ['count' => (int) $r->c, 'ids' => $r->ids, 'file' => $r->f];
            if (!$rows) { WP_CLI::success( __( 'No shared files found.', 'henkan-webp-avif-converter' ) ); return; }
            \WP_CLI\Utils\format_items($format, $rows, ['count', 'ids', 'file']);
            if ($format === 'table') WP_CLI::warning( __( 'Do not delete one of these attachments: WordPress then deletes the file for all of them. Upload the missing image again under another name instead.', 'henkan-webp-avif-converter' ) );
            return;
        }

        $ids   = $this->parse_ids($assoc_args);
        $limit = (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'limit', 1000);
        $last  = max(0, (int) \WP_CLI\Utils\get_flag_value($assoc_args, 'after-id', 0));
        $images = 0; $files = 0; $more = false; $unchecked = 0;
        do {
            $batch = $ids !== null ? $ids : [];
            if ($ids === null) {
                $size = $limit < 0 ? 500 : min(500, $limit - $images);
                if ($size <= 0) { $more = true; break; }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- keyset paging over image attachments (CLI)
                $batch = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'attachment' AND post_mime_type LIKE %s ORDER BY ID ASC LIMIT %d", $last, 'image/%', $size));
            }
            foreach ($batch as $id) {
                $last = (int) $id; $images++;
                if (henkan_is_offloaded($last)) continue;
                $main = get_attached_file($last);
                if (!$main) continue;
                $dir   = dirname($main);
                $names = [basename($main)];
                $meta  = wp_get_attachment_metadata($last);
                foreach (is_array($meta) && !empty($meta['sizes']) ? (array) $meta['sizes'] : [] as $d) if (!empty($d['file'])) $names[] = basename($d['file']);
                foreach ((array) henkan_get_data($last) as $list) {
                    foreach (is_array($list) ? $list : [] as $n) if (is_string($n) && $n !== '') $names[] = basename($n);
                }
                foreach (array_unique($names) as $name) {
                    if (!preg_match('/\.(webp|avif|jxl)$/i', $name)) continue;
                    $files++;
                    $source = '';
                    foreach ($names as $n) {
                        if (preg_match('/\.(jpe?g|png|gif)$/i', $n) && pathinfo($n, PATHINFO_FILENAME) === pathinfo($name, PATHINFO_FILENAME)) $source = $dir . '/' . $n;
                    }
                    // CMYK originals cannot be compared directly, their converted copy is sRGB
                    if ($source !== '' && file_exists($source) && henkan_icc_kind(henkan_read_icc($source)) !== 'srgb') $source = '';
                    $reason = henkan_check_output($dir . '/' . $name, $source, true);
                    if (henkan_is_unchecked($reason)) $unchecked++;
                    elseif ($reason !== '') $rows[] = ['id' => $last, 'file' => $name, 'problem' => $reason];
                }
            }
            wp_cache_flush_runtime();
        } while ($ids === null && count($batch) === $size);

        if ($rows) \WP_CLI\Utils\format_items($format, $rows, ['id', 'file', 'problem']);
        if ($unchecked) {
            /* translators: %d: Number of files */
            WP_CLI::warning( sprintf( __( '%d files could not be checked: this server cannot open them (missing GD/Imagick support or decoder, or image too large).', 'henkan-webp-avif-converter' ), $unchecked ) );
        }
        if ($format !== 'table') return; // keep csv/json output clean
        if ($more) {
            /* translators: %d: Attachment ID */
            WP_CLI::line( sprintf( __( 'Continue with: --after-id=%d', 'henkan-webp-avif-converter' ), $last ) );
        }
        /* translators: 1: Number of files, 2: Number of images, 3: Number of problems */
        $summary = sprintf( __( 'Checked %1$d converted files of %2$d images, problems: %3$d.', 'henkan-webp-avif-converter' ), $files, $images, count($rows) );
        $rows ? WP_CLI::warning($summary) : WP_CLI::success($summary);
    }

    /**
     * Splits the IDs over parallel child processes ("wp henkan convert --worker --ids=...").
     * The children run as the same user with the same WP-CLI, PHP and --path.
     */
    private function run_workers($items, $workers, $assoc_args, $settings) {
        if (!function_exists('proc_open') || !is_callable('proc_open')) {
            WP_CLI::error( __( '--workers needs proc_open().', 'henkan-webp-avif-converter' ) );
        }
        $runner = [\WP_CLI\Utils\get_php_binary(), class_exists('Phar') && \Phar::running(false) !== '' ? \Phar::running(false) : $GLOBALS['argv'][0]];
        $chunks = array_chunk($items, (int) ceil(count($items) / $workers));
        $procs  = [];
        foreach ($chunks as $n => $chunk) {
            $cmd = array_merge($runner, ['henkan', 'convert', '--worker', '--ids=' . implode(',', $chunk), '--path=' . untrailingslashit(ABSPATH)]);
            if (is_multisite()) $cmd[] = '--url=' . home_url('/');
            if (\WP_CLI\Utils\get_flag_value($assoc_args, 'force', false)) $cmd[] = '--force';
            foreach (['format', 'quality'] as $flag) {
                $v = (string) \WP_CLI\Utils\get_flag_value($assoc_args, $flag, '');
                if ($v !== '' && $v !== '0') $cmd[] = '--' . $flag . '=' . $v;
            }
            $pipes = [];
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- WP-CLI child processes, array form without shell
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) WP_CLI::error( __( 'Could not start a worker process.', 'henkan-webp-avif-converter' ) );
            fclose($pipes[0]); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- process pipe
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $procs[$n] = ['proc' => $proc, 'pipes' => $pipes, 'out' => '', 'count' => count($chunk), 'done' => false];
        }
        /* translators: 1: Number of processes, 2: Number of images */
        WP_CLI::line( sprintf( __( 'Started %1$d worker processes for %2$d images...', 'henkan-webp-avif-converter' ), count($procs), count($items) ) );

        $sum = ['ok' => 0, 'skipped' => 0, 'failed' => 0, 'bytes' => 0, 'files' => 0];
        $running = count($procs);
        while ($running > 0) {
            $read = [];
            foreach ($procs as $p) if (!$p['done']) { $read[] = $p['pipes'][1]; $read[] = $p['pipes'][2]; }
            $w = null; $e = null;
            if ($read) @stream_select($read, $w, $e, 1);
            foreach ($procs as $n => &$p) {
                if ($p['done']) continue;
                $p['out'] .= (string) stream_get_contents($p['pipes'][1]) . (string) stream_get_contents($p['pipes'][2]); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- process pipe
                $status = proc_get_status($p['proc']);
                if ($status['running']) continue;
                $p['out'] .= (string) stream_get_contents($p['pipes'][1]) . (string) stream_get_contents($p['pipes'][2]);
                fclose($p['pipes'][1]); fclose($p['pipes'][2]); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- process pipes
                proc_close($p['proc']);
                $p['done'] = true; $running--;
                $result = null;
                foreach (preg_split('/\R/', $p['out']) as $line) {
                    if (strpos($line, 'HENKAN_WORKER ') === 0) { $result = json_decode(substr($line, 14), true); continue; }
                    if (trim($line) !== '') WP_CLI::line('[' . ($n + 1) . '] ' . $line);
                }
                if (is_array($result)) {
                    foreach ($sum as $k => $v) $sum[$k] += (int) ($result[$k] ?? 0);
                    /* translators: 1: Worker number, 2: Converted, 3: Kept as original, 4: Failed */
                    WP_CLI::line( sprintf( __( '[%1$d] finished: %2$d converted, %3$d original kept, %4$d failed.', 'henkan-webp-avif-converter' ), $n + 1, (int) $result['ok'], (int) $result['skipped'], (int) $result['failed'] ) );
                } else {
                    $sum['failed'] += $p['count'];
                    /* translators: %d: Worker number */
                    WP_CLI::warning( sprintf( __( '[%d] ended without a result.', 'henkan-webp-avif-converter' ), $n + 1 ) );
                }
            }
            unset($p);
        }

        // Statistics once, in this process (no lost updates between the workers)
        henkan_add_savings($sum['bytes']);
        henkan_add_monthly_stat('files', $sum['files']);
        if (!empty($settings['auto_clear_cache'])) {
            henkan_trigger_cache_clear();
            WP_CLI::line( __( 'Cache cleared.', 'henkan-webp-avif-converter' ) );
        }
        /* translators: 1: Converted, 2: Kept as original, 3: Failed */
        $summary = sprintf( __( 'Done. Converted: %1$d, original kept (not smaller): %2$d, failed: %3$d.', 'henkan-webp-avif-converter' ), $sum['ok'], $sum['skipped'], $sum['failed'] );
        $sum['failed'] ? WP_CLI::warning($summary . ' ' . __( 'Run with --debug=henkan for details.', 'henkan-webp-avif-converter' )) : WP_CLI::success($summary);
    }

    /**
     * Repairs thumbnails broken by bulk conversions of older versions ("Keep original" off).
     *
     * ## EXAMPLES
     *     wp henkan repair
     */
    public function repair($args, $assoc_args) {
        global $wpdb;
        $last = 0; $fixed = 0; $checked = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- keyset paging over attachments (CLI)
            $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type='attachment' AND post_mime_type IN ('image/webp','image/avif','image/jxl') ORDER BY ID ASC LIMIT 500", $last));
            foreach ($ids as $id) { $last = (int) $id; $checked++; if (henkan_repair_attachment_metadata($last)) $fixed++; }
        } while (count($ids) === 500);
        /* translators: 1: Number of repaired attachments, 2: Number of checked attachments */
        WP_CLI::success( sprintf( __( 'Repaired %1$d of %2$d converted attachments.', 'henkan-webp-avif-converter' ), $fixed, $checked ) );
    }

    /** @return int[]|null IDs from --ids, or null if not given. */
    private function parse_ids($assoc_args) {
        $raw = \WP_CLI\Utils\get_flag_value($assoc_args, 'ids', null);
        if ($raw === null || $raw === '') return null;
        return array_values(array_unique(array_filter(array_map('absint', explode(',', (string) $raw)))));
    }

    /**
     * Saved bytes measured on disk: per source file (original and sizes), original size minus
     * the smallest converted file next to it.
     */
    private function measure_savings() {
        global $wpdb;
        $table = $wpdb->prefix . 'henkan_data';
        $total = 0; $last = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table, keyset paging (CLI)
            $ids = $wpdb->get_col($wpdb->prepare('SELECT attachment_id FROM %i WHERE attachment_id > %d ORDER BY attachment_id ASC LIMIT 500', $table, $last));
            foreach ($ids as $id) {
                $last = (int) $id;
                $file = get_attached_file($last);
                if (!$file) continue;
                $dir = dirname($file);
                $sources = [basename($file)];
                $meta = wp_get_attachment_metadata($last);
                if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
                    foreach ($meta['sizes'] as $d) if (!empty($d['file'])) $sources[] = basename($d['file']);
                }
                foreach (array_unique($sources) as $name) {
                    if (!preg_match('/\.(jpe?g|png|gif)$/i', $name) || !file_exists($dir . '/' . $name)) continue;
                    $stem = $dir . '/' . pathinfo($name, PATHINFO_FILENAME);
                    $conv = [];
                    foreach (['webp', 'avif', 'jxl'] as $f) if (file_exists($stem . '.' . $f)) $conv[] = (int) filesize($stem . '.' . $f);
                    if ($conv) $total += max(0, (int) filesize($dir . '/' . $name) - min($conv));
                }
            }
        } while (count($ids) === 500);
        return $total;
    }

    /**
     * @param int $limit Max. attachments; -1 = all (used by "scan", which counts everything).
     */
    private function get_items_to_process($process_all = false, $limit = 100, $after_id = 0) {
        $todo = []; $after_id = max(0, (int)$after_id);
        $all = ((int) $limit) < 0;
        $batch = $all ? 500 : min(500, max(1, (int)$limit));
        $settings = henkan_get_settings();
        do {
            $ids = henkan_query_source_ids($after_id, $batch, $settings);
            foreach($ids as $id){
                $id=(int)$id; $after_id=$id;
                $file = get_attached_file($id);
                if ($file && henkan_is_file_excluded($file)) continue;
                // Same file check as the bulk optimizer (missing formats, ignoring "not smaller" skips)
                if($process_all || henkan_attachment_needs_conversion($id, $settings)) $todo[]=$id;
            }
        } while (($all || count($todo) < (int) $limit) && count($ids) === $batch);
        return $all ? $todo : array_slice($todo, 0, max(1, (int) $limit));
    }
}
WP_CLI::add_command('henkan', 'Henkan_CLI');

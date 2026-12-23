<?php
/**
 * Image helpers (2.7.1): file names, color profiles, checks before an original is deleted,
 * visual fingerprints and the optional resizing of uploaded WebP images.
 */
defined( 'ABSPATH' ) || exit;

// ============================================================
// File names: photo.jpg and photo.png both become photo.webp
// ============================================================

/** Existing file "$stem.$ext" (lower or upper case extension), or ''. */
function henkan_sibling( $stem, $ext ) {
    foreach ( [ $ext, strtoupper( $ext ) ] as $e ) {
        if ( file_exists( $stem . '.' . $e ) ) return $stem . '.' . $e;
    }
    return '';
}

/**
 * WordPress only looks for the same name with the same extension. With "Keep Originals" off,
 * photo.jpg is free again after the conversion, although photo.webp is still in use. A new
 * upload therefore gets the next free number (photo-1.jpg).
 */
add_filter( 'wp_unique_filename', 'henkan_unique_filename', 10, 6 );
function henkan_unique_filename( $filename, $ext, $dir, $callback = null, $alt_filenames = [], $number = '' ) {
    // Sub-sizes sideloaded by the browser must keep the names WordPress gave them
    if ( ! empty( $GLOBALS['henkan_sideload_request'] ) ) return $filename;
    $settings = henkan_get_settings();
    $targets  = henkan_target_formats( $settings );
    if ( empty( $targets ) ) return $filename;

    $e       = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
    $sources = henkan_source_exts( $settings );
    if ( in_array( $e, $sources, true ) ) {
        $look = array_merge( $targets, array_diff( $sources, [ $e ] ) );
    } elseif ( in_array( $e, $targets, true ) ) {
        $look = $sources;
    } else {
        return $filename;
    }

    $dir   = untrailingslashit( $dir );
    $taken = static function ( $stem ) use ( $dir, $look ) {
        foreach ( $look as $x ) {
            if ( henkan_sibling( $dir . '/' . $stem, $x ) !== '' ) return true;
        }
        return false;
    };

    $stem = pathinfo( $filename, PATHINFO_FILENAME );
    if ( ! $taken( $stem ) ) return $filename;

    $suffix = substr( $filename, strlen( $stem ) );
    $n      = (int) $number;
    if ( $n > 0 && str_ends_with( $stem, '-' . $n ) ) $stem = substr( $stem, 0, -strlen( '-' . $n ) );
    do {
        $n++;
        $new = $stem . '-' . $n;
    } while ( $taken( $new ) || henkan_sibling( $dir . '/' . $new, $e ) !== '' );
    return $new . $suffix;
}

/** True if any attachment has a WebP/AVIF/JXL main file, i.e. a converted file can be an only copy. */
function henkan_has_modern_attachments() {
    static $yes = false;
    if ( $yes ) return true;
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cheap existence check, stops at the first hit
    $yes = (bool) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/webp', 'image/avif', 'image/jxl') LIMIT 1" );
    return $yes;
}

/**
 * IDs of other attachments whose main file has the same name with another extension, e.g.
 * photo.webp or photo.jpg for photo.png. They use the same names for their converted files.
 *
 * The database is only asked if such a file exists on disk (there is no index for this search).
 *
 * @param bool $modern_only Only attachments with a WebP/AVIF/JXL main file, read once per upload
 *                          folder and process (for runs over the whole library).
 * @return int[]
 */
function henkan_name_twins( $id, $modern_only = false ) {
    $rel  = (string) get_post_meta( $id, '_wp_attached_file', true );
    $file = (string) get_attached_file( $id );
    if ( $rel === '' || $file === '' ) return [];
    $dir  = dirname( $file ) . '/';
    $sub  = strpos( $rel, '/' ) !== false ? dirname( $rel ) . '/' : '';
    $stem = preg_replace( '/-(scaled|rotated)$/', '', pathinfo( $rel, PATHINFO_FILENAME ) );
    $names = [];
    foreach ( [ '', '-scaled', '-rotated' ] as $suffix ) {
        foreach ( [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'jxl' ] as $e ) {
            $found = henkan_sibling( $dir . $stem . $suffix, $e );
            if ( $found === '' || basename( $found ) === basename( $rel ) ) continue;
            if ( in_array( $e, [ 'webp', 'avif', 'jxl' ], true ) && ! henkan_has_modern_attachments() ) continue;
            $names[] = $sub . basename( $found );
        }
    }
    if ( empty( $names ) ) return [];

    global $wpdb;
    if ( $modern_only ) {
        static $folder = null, $mains = [];
        if ( ! henkan_has_modern_attachments() ) return [];
        if ( $folder !== $sub ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one search per upload folder
            $rows   = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )", $wpdb->esc_like( $sub ) . '%', '%.webp', '%.avif', '%.jxl' ) );
            $folder = $sub;
            $mains  = [];
            foreach ( (array) $rows as $r ) $mains[ $r->meta_value ][] = (int) $r->post_id;
        }
        $ids = [];
        foreach ( $names as $name ) $ids = array_merge( $ids, $mains[ $name ] ?? [] );
        return array_values( array_diff( array_unique( $ids ), [ (int) $id ] ) );
    }

    $in = implode( ',', array_fill( 0, count( $names ), '%s' ) );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only runs if files with the same name exist; $in only holds %s placeholders
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ($in) AND post_id <> %d", array_merge( $names, [ (int) $id ] ) ) );
    $ids = [];
    foreach ( (array) $rows as $r ) {
        // The database ignores upper/lower case, file systems usually do not
        if ( in_array( $r->meta_value, $names, true ) ) $ids[] = (int) $r->post_id;
    }
    return array_values( array_unique( $ids ) );
}

/** File names WordPress itself uses for an attachment: main file and sizes, no Henkan extras. */
function henkan_attachment_files( $id ) {
    $names = [ basename( (string) get_attached_file( $id ) ) ];
    $meta  = wp_get_attachment_metadata( $id );
    if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
        foreach ( $meta['sizes'] as $size ) if ( ! empty( $size['file'] ) ) $names[] = basename( $size['file'] );
    }
    return $names;
}

/** True if WordPress uses the converted file $path for one of the attachments $twins: their original is gone. */
function henkan_is_only_copy( $path, $twins ) {
    foreach ( $twins as $twin ) {
        if ( in_array( basename( $path ), henkan_attachment_files( $twin ), true ) ) return true;
    }
    return false;
}

/**
 * True if one of the attachments $twins still needs the converted file $path: it is their only
 * copy, or it shows the picture of THEIR original. For deleting an attachment, whose own original
 * may be gone. If the pictures cannot be compared, the file counts as needed.
 */
function henkan_is_needed_by( $path, $twins ) {
    if ( henkan_is_only_copy( $path, $twins ) ) return true;
    foreach ( $twins as $twin ) {
        foreach ( henkan_attachment_files( $twin ) as $name ) {
            if ( pathinfo( $name, PATHINFO_FILENAME ) !== pathinfo( $path, PATHINFO_FILENAME ) ) continue;
            $source = dirname( $path ) . '/' . $name;
            if ( ! file_exists( $source ) ) continue;
            $reason = henkan_check_output( $path, $source, true );
            if ( $reason === '' || henkan_is_unchecked( $reason ) ) return true;
        }
    }
    return false;
}

/** True if henkan_check_output() found no fault, but could not finish the check either. */
function henkan_is_unchecked( $reason ) {
    return str_starts_with( $reason, 'not checked' );
}

/** True if this server can open files of a format, which is needed to check them. */
function henkan_can_open( $fmt ) {
    $gd   = [ 'webp' => 'imagecreatefromwebp', 'avif' => 'imagecreatefromavif' ];
    $bins = [ 'webp' => 'dwebp', 'avif' => 'avifdec', 'jxl' => 'djxl' ];
    return ( isset( $gd[ $fmt ] ) && function_exists( $gd[ $fmt ] ) )
        || henkan_imagick_supports( $fmt )
        || henkan_binary_available( $bins[ $fmt ], $fmt === 'webp' ? '-version' : '--version' );
}

/** Content (or the first $length bytes) of a local file, '' on failure. */
function henkan_read_file( $file, $length = null ) {
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local image file
    return (string) @file_get_contents( $file, false, null, 0, $length );
}

/** Unguessable temp file name with extension (avoids symlink attacks in shared temp dirs). */
function henkan_temp_file( $ext ) {
    if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
    $base = wp_tempnam( 'henkan' );
    wp_delete_file( $base );
    return $base . '.' . $ext;
}

// ============================================================
// Color profiles
// ============================================================
// Browsers treat an image without a profile as sRGB. Dropping an Adobe RGB, Display P3 or CMYK
// profile therefore changes the colors. Such images are converted to sRGB first; if the server
// cannot do that, an RGB profile stays in the converted file.

/** Embedded ICC profile of a JPEG, PNG or WebP file, or ''. */
function henkan_read_icc( $file ) {
    $d = henkan_read_file( $file, 4194304 );
    $n = strlen( $d );

    if ( strncmp( $d, "\xFF\xD8", 2 ) === 0 ) {
        $parts = [];
        $p     = 2;
        while ( $p + 4 <= $n && $d[ $p ] === "\xFF" ) {
            $m = ord( $d[ $p + 1 ] );
            if ( $m === 0xFF ) { $p++; continue; }
            if ( $m === 0xDA || $m === 0xD9 ) break;
            if ( $m === 0x01 || ( $m >= 0xD0 && $m <= 0xD7 ) ) { $p += 2; continue; }
            $len = unpack( 'n', $d, $p + 2 )[1];
            if ( $m === 0xE2 && $len > 16 && substr( $d, $p + 4, 12 ) === "ICC_PROFILE\0" ) {
                $parts[ ord( $d[ $p + 16 ] ?? "\0" ) ] = substr( $d, $p + 18, $len - 16 );
            }
            $p += 2 + $len;
        }
        ksort( $parts );
        return implode( '', $parts );
    }

    if ( strncmp( $d, "\x89PNG", 4 ) === 0 ) {
        $p = 8;
        while ( $p + 12 <= $n ) {
            $len  = unpack( 'N', $d, $p )[1];
            $type = substr( $d, $p + 4, 4 );
            if ( $type === 'IDAT' ) break;
            if ( $type === 'iCCP' ) {
                $body = substr( $d, $p + 8, $len );
                $zero = strpos( $body, "\0" );
                return $zero === false ? '' : (string) @gzuncompress( substr( $body, $zero + 2 ), 4194304 );
            }
            $p += 12 + $len;
        }
        return '';
    }

    foreach ( henkan_webp_chunks( $d ) as $chunk ) {
        if ( $chunk[0] === 'ICCP' ) return $chunk[1];
    }
    return '';
}

/** Chunks of a WebP file: list of [ name, data ]. */
function henkan_webp_chunks( $d ) {
    if ( substr( $d, 0, 4 ) !== 'RIFF' || substr( $d, 8, 4 ) !== 'WEBP' ) return [];
    $out = [];
    $p   = 12;
    $n   = strlen( $d );
    while ( $p + 8 <= $n ) {
        $len   = unpack( 'V', $d, $p + 4 )[1];
        $out[] = [ substr( $d, $p, 4 ), substr( $d, $p + 8, $len ) ];
        $p    += 8 + $len + ( $len & 1 );
    }
    return $out;
}

/**
 * Kind of a profile: 'srgb' (nothing to do, also for unreadable profiles), or the color space
 * of a profile that looks different from sRGB: 'rgb', 'cmyk' or 'gray'.
 */
function henkan_icc_kind( $icc ) {
    if ( strlen( $icc ) < 132 || substr( $icc, 36, 4 ) !== 'acsp' ) return 'srgb';
    $space = substr( $icc, 16, 4 );
    if ( $space === 'CMYK' ) return 'cmyk';
    if ( $space !== 'RGB ' && $space !== 'GRAY' ) return 'srgb';

    $tags  = [];
    $count = min( 100, unpack( 'N', $icc, 128 )[1] );
    for ( $i = 0; $i < $count && 144 + $i * 12 <= strlen( $icc ); $i++ ) {
        $t = unpack( 'Noff/Nlen', $icc, 136 + $i * 12 );
        $tags[ substr( $icc, 132 + $i * 12, 4 ) ] = substr( $icc, $t['off'], $t['len'] );
    }

    // Tone curve: sRGB maps 0.5 to about 0.214, a plain gamma of 2.2 is close enough
    $curve   = $tags[ $space === 'GRAY' ? 'kTRC' : 'gTRC' ] ?? '';
    $like_22 = false;
    if ( substr( $curve, 0, 4 ) === 'curv' && strlen( $curve ) >= 14 ) {
        $c = unpack( 'N', $curve, 8 )[1];
        if ( $c === 1 ) {
            $like_22 = abs( unpack( 'n', $curve, 12 )[1] / 256 - 2.2 ) < 0.1;
        } elseif ( $c > 1 && strlen( $curve ) >= 12 + 2 * $c ) {
            $like_22 = abs( unpack( 'n', $curve, 12 + 2 * intdiv( $c, 2 ) )[1] / 65535 - 0.214 ) < 0.02;
        }
    } elseif ( substr( $curve, 0, 4 ) === 'para' && strlen( $curve ) >= 16 ) {
        $g       = unpack( 'N', $curve, 12 )[1] / 65536;
        $like_22 = unpack( 'n', $curve, 8 )[1] === 0 ? abs( $g - 2.2 ) < 0.1 : abs( $g - 2.4 ) < 0.05;
    }
    if ( $space === 'GRAY' ) return $like_22 ? 'srgb' : 'gray';

    // Primaries of sRGB (adapted to D50, as stored in profiles)
    $srgb = [ 'rXYZ' => [ 0.4361, 0.2225, 0.0139 ], 'gXYZ' => [ 0.3851, 0.7169, 0.0971 ], 'bXYZ' => [ 0.1431, 0.0606, 0.7141 ] ];
    foreach ( $srgb as $tag => $want ) {
        if ( strlen( $tags[ $tag ] ?? '' ) < 20 ) return 'rgb'; // table based profile
        foreach ( array_values( unpack( 'N3', $tags[ $tag ], 8 ) ) as $i => $v ) {
            if ( $v >= 0x80000000 ) $v -= 0x100000000;
            if ( abs( $v / 65536 - $want[ $i ] ) > 0.01 ) return 'rgb';
        }
    }
    return $like_22 ? 'srgb' : 'rgb';
}

/** Small sRGB profile (ICC v4), the target of the conversion. */
function henkan_srgb_icc() {
    $fix  = static fn( $v ) => pack( 'N', (int) round( $v * 65536 ) & 0xFFFFFFFF );
    $xyz  = static fn( $x, $y, $z ) => "XYZ \0\0\0\0" . $fix( $x ) . $fix( $y ) . $fix( $z );
    $text = static fn( $s ) => "mluc\0\0\0\0" . pack( 'NN', 1, 12 ) . 'enUS' . pack( 'NN', 2 * strlen( $s ), 28 ) . "\0" . implode( "\0", str_split( $s ) );
    $trc  = "para\0\0\0\0" . pack( 'nn', 3, 0 ) . $fix( 2.4 ) . $fix( 1 / 1.055 ) . $fix( 0.055 / 1.055 ) . $fix( 1 / 12.92 ) . $fix( 0.04045 );
    $tags = [
        'desc' => $text( 'sRGB' ),
        'cprt' => $text( 'CC0' ),
        'wtpt' => $xyz( 0.9642, 1.0, 0.8249 ),
        'rXYZ' => $xyz( 0.43607, 0.22249, 0.01392 ),
        'gXYZ' => $xyz( 0.38515, 0.71687, 0.09708 ),
        'bXYZ' => $xyz( 0.14307, 0.06061, 0.71410 ),
        'rTRC' => $trc,
        'gTRC' => $trc,
        'bTRC' => $trc,
    ];
    $table = pack( 'N', count( $tags ) );
    $data  = '';
    $off   = 132 + 12 * count( $tags );
    foreach ( $tags as $name => $body ) {
        $table .= $name . pack( 'NN', $off + strlen( $data ), strlen( $body ) );
        $data  .= str_pad( $body, (int) ( ceil( strlen( $body ) / 4 ) * 4 ), "\0" );
    }
    $head = "\0\0\0\0" . pack( 'N', 0x04200000 ) . 'mntrRGB XYZ ' . pack( 'n6', 2026, 1, 1, 0, 0, 0 ) . 'acsp' . str_repeat( "\0", 28 )
          . $fix( 0.9642 ) . $fix( 1.0 ) . $fix( 0.8249 );
    return pack( 'N', $off + strlen( $data ) ) . str_pad( $head, 124, "\0" ) . $table . $data;
}

/** Converts an image with a foreign profile to sRGB. Returns a temp PNG, or '' if not possible. */
function henkan_to_srgb( $source ) {
    if ( ! class_exists( 'Imagick' ) ) return '';
    $tmp = henkan_temp_file( 'png' );
    try {
        $im = new Imagick();
        $im->readImage( $source );
        $im->profileImage( 'icc', henkan_srgb_icc() );
        $im->removeImageProfile( 'icc' );
        $im->setImageDepth( 8 );
        $im->setImageFormat( 'PNG' );
        $im->setOption( 'png:compression-level', '1' );
        $im->writeImage( 'png:' . $tmp );
        $im->clear();
    } catch ( \Throwable $e ) {
        henkan_log( 'sRGB conversion failed: ' . $e->getMessage() );
        if ( file_exists( $tmp ) ) wp_delete_file( $tmp );
        return '';
    }
    clearstatcache( true, $tmp );
    return file_exists( $tmp ) && filesize( $tmp ) > 0 ? $tmp : '';
}

/** Writes an ICC profile into a JPEG, PNG or WebP file that has none. */
function henkan_embed_icc( $file, $icc ) {
    if ( $icc === '' || henkan_read_icc( $file ) !== '' ) return false;
    $d = henkan_read_file( $file );

    if ( strncmp( $d, "\xFF\xD8", 2 ) === 0 ) {
        $parts = str_split( $icc, 65519 );
        $seg   = '';
        foreach ( $parts as $i => $part ) {
            $seg .= "\xFF\xE2" . pack( 'n', strlen( $part ) + 16 ) . "ICC_PROFILE\0" . chr( $i + 1 ) . chr( count( $parts ) ) . $part;
        }
        // Behind the JFIF header, if there is one
        $at  = substr( $d, 2, 2 ) === "\xFF\xE0" ? 4 + unpack( 'n', $d, 4 )[1] : 2;
        $out = substr( $d, 0, $at ) . $seg . substr( $d, $at );
    } elseif ( strncmp( $d, "\x89PNG", 4 ) === 0 ) {
        $body = "iCCPicc\0\0" . gzcompress( $icc );
        $out  = substr( $d, 0, 33 ) . pack( 'N', strlen( $body ) - 4 ) . $body . pack( 'N', crc32( $body ) ) . substr( $d, 33 );
    } else {
        $chunks = henkan_webp_chunks( $d );
        if ( empty( $chunks ) ) return false;
        if ( $chunks[0][0] === 'VP8X' ) {
            $x    = $chunks[0][1];
            $x[0] = chr( ord( $x[0] ) | 0x20 );
            $chunks[0][1] = $x;
        } else {
            $dim = @getimagesize( $file );
            if ( ! $dim ) return false;
            $alpha = $chunks[0][0] === 'VP8L' && ( ord( $chunks[0][1][4] ?? "\0" ) & 0x10 );
            $x     = chr( 0x20 | ( $alpha ? 0x10 : 0 ) ) . "\0\0\0" . substr( pack( 'V', $dim[0] - 1 ), 0, 3 ) . substr( pack( 'V', $dim[1] - 1 ), 0, 3 );
            array_unshift( $chunks, [ 'VP8X', $x ] );
        }
        array_splice( $chunks, 1, 0, [ [ 'ICCP', $icc ] ] );
        $body = 'WEBP';
        foreach ( $chunks as $c ) $body .= $c[0] . pack( 'V', strlen( $c[1] ) ) . $c[1] . ( strlen( $c[1] ) & 1 ? "\0" : '' );
        $out = 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- own output or temp file
    return @file_put_contents( $file, $out ) === strlen( $out );
}

// ============================================================
// Checks before an original is deleted
// ============================================================

/** True if an image of this size can be decoded by GD within the PHP memory limit. */
function henkan_memory_fits( $w, $h ) {
    wp_raise_memory_limit( 'image' );
    $limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
    return $limit <= 0 || ( $w * $h * 5 + 16777216 ) < ( $limit - memory_get_usage( true ) );
}

/** True for animated WebP files (GD cannot read them). */
function henkan_is_animated_webp( $file ) {
    $d = henkan_read_file( $file, 32 );
    return substr( $d, 8, 8 ) === 'WEBPVP8X' && ( ord( $d[20] ?? "\0" ) & 0x02 );
}

/** Opens an image with GD. Returns null if GD cannot be used for it, false if it is broken. */
function henkan_gd_open( $file ) {
    $dim = @getimagesize( $file );
    if ( ! $dim || empty( $dim[0] ) ) return null;
    $loaders = [ IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_GIF => 'imagecreatefromgif', IMAGETYPE_WEBP => 'imagecreatefromwebp', IMAGETYPE_AVIF => 'imagecreatefromavif' ];
    $load    = $loaders[ $dim[2] ] ?? '';
    if ( $load === '' || ! function_exists( $load ) ) return null;
    if ( $dim[2] === IMAGETYPE_WEBP && henkan_is_animated_webp( $file ) ) return null;
    if ( ! henkan_memory_fits( $dim[0], $dim[1] ) ) return null;
    return @$load( $file );
}

/**
 * Colors of an image scaled down to $w x $h (transparency on gray).
 *
 * @return int[]|false|null List r,g,b,r,g,b...; false = the image cannot be opened;
 *                          null = this server has no decoder for it.
 */
function henkan_pixels( $file, $w, $h, $use_binaries = true ) {
    $tried = false;

    $img = henkan_gd_open( $file );
    if ( $img ) {
        $small = imagecreatetruecolor( $w, $h );
        imagefill( $small, 0, 0, imagecolorallocate( $small, 128, 128, 128 ) );
        if ( ! imageistruecolor( $img ) ) imagepalettetotruecolor( $img );
        imagecopyresampled( $small, $img, 0, 0, 0, 0, $w, $h, imagesx( $img ), imagesy( $img ) );
        $out = [];
        for ( $y = 0; $y < $h; $y++ ) {
            for ( $x = 0; $x < $w; $x++ ) {
                $c = imagecolorat( $small, $x, $y );
                array_push( $out, ( $c >> 16 ) & 255, ( $c >> 8 ) & 255, $c & 255 );
            }
        }
        return $out;
    }
    if ( $img === false ) $tried = true;

    $ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
    if ( henkan_imagick_supports( $ext === 'jpg' ? 'jpeg' : $ext ) ) {
        try {
            $im = new Imagick();
            $im->readImage( $file );
            $im->setIteratorIndex( 0 );
            $im->setImageBackgroundColor( 'rgb(128,128,128)' );
            $im->setImageAlphaChannel( Imagick::ALPHACHANNEL_REMOVE );
            if ( $im->getImageColorspace() !== Imagick::COLORSPACE_SRGB ) $im->transformImageColorspace( Imagick::COLORSPACE_SRGB );
            $im->resizeImage( $w, $h, Imagick::FILTER_BOX, 1 );
            $out = $im->exportImagePixels( 0, 0, $w, $h, 'RGB', Imagick::PIXEL_CHAR );
            $im->clear();
            return array_map( 'intval', $out );
        } catch ( \Throwable $e ) {
            $tried = true;
        }
    }

    // Decoder that comes with the command line converter
    $bins = [ 'webp' => 'dwebp', 'avif' => 'avifdec', 'jxl' => 'djxl' ];
    if ( $use_binaries && isset( $bins[ $ext ] ) && henkan_binary_available( $bins[ $ext ], $ext === 'webp' ? '-version' : '--version' ) ) {
        $tmp = henkan_temp_file( 'png' );
        $cmd = $ext === 'webp' ? [ 'dwebp', '-quiet', $file, '-o', $tmp ] : [ $bins[ $ext ], $file, $tmp ];
        $ok  = henkan_run_cmd( $cmd ) === 0 && file_exists( $tmp );
        $out = $ok ? henkan_pixels( $tmp, $w, $h, false ) : false;
        if ( file_exists( $tmp ) ) wp_delete_file( $tmp );
        if ( $ok ) return is_array( $out ) ? $out : null; // decoded, only the comparison is missing
        $tried = true;
    }
    return $tried ? false : null;
}

/**
 * Checks a converted file: complete, can be opened, same size and same picture as its source.
 *
 * @param string $file   Converted file.
 * @param string $source Image it was made from; '' = only check the file itself.
 * @param bool   $loose  Only compare the aspect ratio (the file may be from a run with another
 *                       "Max Output Width").
 * @return string '' only if everything was checked and is fine, otherwise the reason. If the server
 *                cannot open or compare the files, it starts with "not checked", see henkan_is_unchecked().
 */
function henkan_check_output( $file, $source = '', $loose = false ) {
    clearstatcache( true, $file );
    if ( ! file_exists( $file ) || filesize( $file ) <= 0 ) return 'file missing or empty';

    $head = henkan_read_file( $file, 16 );
    $ext  = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
    if ( $ext === 'webp' ) {
        if ( substr( $head, 0, 4 ) !== 'RIFF' || substr( $head, 8, 4 ) !== 'WEBP' ) return 'not a WebP file';
        if ( unpack( 'V', $head, 4 )[1] + 8 > filesize( $file ) ) return 'file incomplete';
    } elseif ( $ext === 'avif' ) {
        if ( substr( $head, 4, 4 ) !== 'ftyp' ) return 'not an AVIF file';
    } elseif ( $ext === 'jxl' ) {
        if ( strncmp( $head, "\xFF\x0A", 2 ) !== 0 && strncmp( $head, "\x00\x00\x00\x0CJXL ", 8 ) !== 0 ) return 'not a JPEG XL file';
    }

    $b = henkan_pixels( $file, 16, 16 );
    if ( $b === false ) return 'file cannot be opened';
    if ( $b === null ) return 'not checked: this server cannot open ' . strtoupper( $ext ) . ' files of this size';
    if ( $source === '' ) return '';
    if ( ! file_exists( $source ) ) return 'not checked: original missing';

    // AVIF/JXL encoders may apply the EXIF rotation of a photo: then the picture may be turned
    $ds     = @getimagesize( $source );
    $turned = false;
    if ( $ext !== 'webp' && function_exists( 'exif_read_data' ) && $ds && $ds[2] === IMAGETYPE_JPEG ) {
        $exif   = @exif_read_data( $source );
        $turned = ! empty( $exif['Orientation'] ) && (int) $exif['Orientation'] > 1;
    }

    $df = @getimagesize( $file );
    if ( $ds && $df && ! empty( $df[0] ) && ! empty( $df[1] ) ) {
        if ( $turned && ( $ds[0] > $ds[1] ) !== ( $df[0] > $df[1] ) ) $ds = [ $ds[1], $ds[0] ];
        if ( $loose ) {
            // 2 % or 2 pixels (rounding of small sizes)
            $same = abs( ( $ds[0] / $ds[1] ) / ( $df[0] / $df[1] ) - 1 ) < 0.02 || abs( $df[1] - $ds[1] * $df[0] / $ds[0] ) < 2;
        } else {
            $same = abs( $ds[0] - $df[0] ) <= 1 && abs( $ds[1] - $df[1] ) <= 1;
        }
        if ( ! $same ) return 'image size differs from the original';
    }

    $a = henkan_pixels( $source, 16, 16 );
    if ( ! is_array( $a ) || count( $a ) !== count( $b ) ) return 'not checked: this server cannot open the original for the comparison';

    // Average difference per color value; turned photos match in one of the 8 orientations
    $best = 255;
    for ( $o = 0; $o < ( $turned ? 8 : 1 ); $o++ ) {
        $sum = 0;
        for ( $y = 0; $y < 16; $y++ ) {
            for ( $x = 0; $x < 16; $x++ ) {
                $u = $o & 1 ? 15 - $x : $x;
                $v = $o & 2 ? 15 - $y : $y;
                if ( $o & 4 ) [ $u, $v ] = [ $v, $u ];
                $p = ( $y * 16 + $x ) * 3;
                $q = ( $v * 16 + $u ) * 3;
                for ( $c = 0; $c < 3; $c++ ) $sum += abs( $a[ $q + $c ] - $b[ $p + $c ] );
            }
        }
        $best = min( $best, $sum / 768 );
    }
    return $best > 8 ? 'picture differs from the original' : '';
}

// ============================================================
// Similar images: visual fingerprint in the Henkan table
// ============================================================

/** 64-bit difference hash as decimal string, or '' (not readable, or a plain area). */
function henkan_visual_hash( $file ) {
    $px = henkan_pixels( $file, 9, 8 );
    if ( ! is_array( $px ) ) return '';
    $gray = [];
    for ( $i = 0; $i < 72; $i++ ) $gray[] = 0.299 * $px[ $i * 3 ] + 0.587 * $px[ $i * 3 + 1 ] + 0.114 * $px[ $i * 3 + 2 ];
    if ( max( $gray ) - min( $gray ) < 8 ) return ''; // nearly one color: would match unrelated images
    $hash = 0;
    for ( $y = 0; $y < 8; $y++ ) {
        for ( $x = 0; $x < 8; $x++ ) {
            $hash = ( $hash << 1 ) | ( $gray[ $y * 9 + $x ] > $gray[ $y * 9 + $x + 1 ] ? 1 : 0 );
        }
    }
    return sprintf( '%u', $hash );
}

/**
 * Adds the fingerprint column to the existing Henkan table of older installations. Never runs in
 * a visitor's request: only from WP-Cron or WP-CLI (large tables take a moment).
 *
 * @return bool True if the column exists.
 */
function henkan_install_visual_hash() {
    if ( get_option( 'henkan_visual_hash_ready' ) ) return true;
    if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) return false;
    global $wpdb;
    $table = $wpdb->prefix . 'henkan_data';
    $lock  = 'henkan_visual_hash_lock';
    if ( ! add_option( $lock, time(), '', false ) ) {
        if ( time() - (int) get_option( $lock ) < 3600 ) return false;
        update_option( $lock, time(), false );
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-time change of the plugin's own table
    if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'visual_hash' ) ) ) {
        $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN visual_hash bigint(20) unsigned DEFAULT NULL, ADD KEY visual_hash (visual_hash)', $table ) );
    }
    $ok = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'visual_hash' ) );
    // phpcs:enable
    if ( $ok ) update_option( 'henkan_visual_hash_ready', 1 );
    delete_option( $lock );
    return $ok;
}
add_action( 'henkan_visual_hash_event', 'henkan_install_visual_hash' );

// Duplicate detection is on, but the column is missing: add it in the background
add_action( 'admin_init', function () {
    if ( get_option( 'henkan_visual_hash_ready' ) || empty( henkan_get_settings()['duplicate_detection'] ) ) return;
    if ( ! wp_next_scheduled( 'henkan_visual_hash_event' ) ) wp_schedule_single_event( time() + 5, 'henkan_visual_hash_event' );
} );

/** Stores the visual fingerprint of a converted image (it needs a row in the Henkan table). */
function henkan_store_visual_hash( $id, $file ) {
    if ( ! get_option( 'henkan_visual_hash_ready' ) ) return;
    $hash = henkan_visual_hash( $file );
    if ( $hash === '' ) return;
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET visual_hash = %s WHERE attachment_id = %d', $wpdb->prefix . 'henkan_data', $hash, (int) $id ) );
}

/**
 * Groups of converted images with the same visual fingerprint: the same picture in another size
 * or compression. Groups of byte-identical files are left out (see henkan_find_duplicates()).
 *
 * @return array<int,array{hash:string,count:int,ids:int[]}>
 */
function henkan_find_similar( $limit = 50 ) {
    if ( ! get_option( 'henkan_visual_hash_ready' ) ) return [];
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- on-demand report, grouped in SQL
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT d.visual_hash AS h, COUNT(*) AS c, SUBSTRING_INDEX(GROUP_CONCAT(d.attachment_id ORDER BY d.attachment_id), ',', 40) AS ids
        FROM %i d LEFT JOIN {$wpdb->postmeta} m ON m.post_id = d.attachment_id AND m.meta_key = '_henkan_hash'
        WHERE d.visual_hash IS NOT NULL
        GROUP BY d.visual_hash
        HAVING c > 1 AND COUNT(DISTINCT IFNULL(m.meta_value, d.attachment_id)) > 1
        ORDER BY c DESC LIMIT %d",
        $wpdb->prefix . 'henkan_data',
        (int) $limit
    ) );
    $out = [];
    foreach ( (array) $rows as $r ) {
        $out[] = [ 'hash' => (string) $r->h, 'count' => (int) $r->c, 'ids' => array_map( 'intval', explode( ',', (string) $r->ids ) ) ];
    }
    return $out;
}

// ============================================================
// Uploaded WebP images wider than "Max Output Width" (optional)
// ============================================================

add_filter( 'wp_generate_attachment_metadata', 'henkan_resize_uploaded_webp', 9, 3 );
function henkan_resize_uploaded_webp( $metadata, $id, $context = 'create' ) {
    $s = henkan_get_settings();
    if ( empty( $s['resize_webp'] ) || empty( $s['max_width_enabled'] ) || ! is_array( $metadata ) || empty( $metadata['file'] ) ) return $metadata;
    // Client-side upload: wait for the final 'update' pass (see henkan_detect_client_side_upload())
    if ( 'create' === $context && ! empty( $GLOBALS['henkan_client_side_upload'] ) ) return $metadata;
    if ( henkan_is_offloaded( $id ) ) return $metadata;

    $file = get_attached_file( $id );
    $max  = max( 100, (int) $s['max_width_px'] );
    if ( ! $file || strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) !== 'webp' || ! file_exists( $file ) || henkan_is_file_excluded( $file ) ) return $metadata;
    // Only real WebP uploads, never a file Henkan converted itself
    if ( henkan_get_data( $id ) ) return $metadata;
    $dim = @getimagesize( $file );
    if ( ! $dim || $dim[2] !== IMAGETYPE_WEBP || $dim[0] <= $max || henkan_is_animated_webp( $file ) ) return $metadata;

    $img = henkan_gd_open( $file );
    if ( ! $img ) return $metadata;
    $w     = $max;
    $h     = max( 1, (int) round( $dim[1] * $max / $dim[0] ) );
    $small = imagecreatetruecolor( $w, $h );
    imagealphablending( $small, false );
    imagesavealpha( $small, true );
    imagecopyresampled( $small, $img, 0, 0, 0, 0, $w, $h, $dim[0], $dim[1] );
    $png = henkan_temp_file( 'png' );
    $ok  = imagepng( $small, $png, 1 );
    unset( $img, $small );

    // Encode with the normal converter chain, lossless files stay lossless
    $chunks = henkan_webp_chunks( henkan_read_file( $file ) );
    $icc    = henkan_read_icc( $file );
    $s['png_lossless'] = in_array( 'VP8L', array_column( $chunks, 0 ), true ) ? 1 : 0;
    $s['png_auto']     = 0;
    $s['skip_larger']  = 1;
    $s['_icc']         = henkan_icc_kind( $icc ) === 'rgb' ? $icc : '';
    $new = henkan_temp_file( 'webp' );
    $ok  = $ok && henkan_create_image( $png, $new, (int) $s['quality'], 'png', $s, $file );
    if ( $ok ) {
        $reason = henkan_check_output( $new, $png );
        if ( $reason !== '' ) { henkan_log( 'WebP not resized: ' . $reason ); $ok = false; }
    }

    if ( $ok ) {
        $before = (int) filesize( $file );
        $target = $file;
        if ( ! empty( $s['keep_original'] ) && empty( $metadata['original_image'] ) ) {
            // Same convention as WordPress: the upload stays as "original_image", photo-scaled.webp is used
            $base   = dirname( $file ) . '/' . pathinfo( $file, PATHINFO_FILENAME );
            $target = $base . '-scaled.webp';
            for ( $n = 1; file_exists( $target ); $n++ ) $target = $base . '-scaled-' . $n . '.webp';
        }
        // Copy next to the target first, so the switch itself is a single rename
        $part = $target . '.henkan-part';
        if ( @copy( $new, $part ) && @rename( $part, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same directory, own temp file
            $perms = fileperms( dirname( $target ) );
            if ( $perms ) @chmod( $target, $perms & 0000666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- same rule as WordPress uploads
            clearstatcache( true, $target );
            if ( $target !== $file ) {
                $metadata['original_image'] = basename( $file );
                update_attached_file( $id, $target );
                $metadata['file'] = _wp_relative_upload_path( $target );
            }
            $metadata['width']    = $w;
            $metadata['height']   = $h;
            $metadata['filesize'] = (int) filesize( $target );
            if ( $target === $file ) henkan_add_savings( max( 0, $before - $metadata['filesize'] ) );
        } elseif ( file_exists( $part ) ) {
            wp_delete_file( $part );
        }
    }
    foreach ( [ $png, $new ] as $t ) if ( file_exists( $t ) ) wp_delete_file( $t );
    return $metadata;
}

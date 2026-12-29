<?php
/**
 * Reads a PDF just far enough to swap its JPEG images for smaller ones.
 *
 * Everything else — text, fonts, vector art, links, forms — is copied byte
 * for byte, and a new cross-reference section is added at the end. Only plain
 * JPEG images (RGB or grey) are touched; anything unusual is left as it is.
 * Encrypted and digitally signed files are never changed.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class ISXM_Pdf_File {

    const SPACE = "\0\t\n\f\r ";
    const DELIM = "\0\t\n\f\r ()<>[]{}/%";

    /** Largest decoded cross-reference or object stream. */
    const MAX_STREAM = 67108864;

    private $bytes;

    /** Object number => [ offset, generation ]. */
    private $at = [];

    /** Object number => [ object stream number, index ]. */
    private $packed = [];

    /** Trailer keys => raw values, newest first. */
    private $trailer = [];

    private $known   = [];
    private $streams = [];

    /** True when the time ran out before every image was looked at. */
    public $partial = false;

    /** @throws RuntimeException when the file cannot be read safely. */
    public function __construct( $bytes ) {
        $this->bytes = $bytes;
        $tail        = strrpos( $bytes, 'startxref' );
        if ( strncmp( $bytes, '%PDF-', 5 ) !== 0 || $tail === false || ! preg_match( '/startxref\s+(\d+)/A', $bytes, $m, 0, $tail ) ) {
            self::fail( 'no cross-reference' );
        }
        $queue = [ (int) $m[1] ];
        $seen  = [];
        while ( $queue ) {
            $offset = array_shift( $queue );
            if ( isset( $seen[ $offset ] ) ) continue;
            $seen[ $offset ] = true;
            $section         = $this->read_section( $offset );
            $this->trailer  += $section;
            // Hybrid files: the stream belongs to this section, so before /Prev.
            foreach ( [ '/XRefStm', '/Prev' ] as $key ) {
                if ( isset( $section[ $key ] ) ) $queue[] = (int) $section[ $key ];
            }
        }
        if ( empty( $this->trailer['/Root'] ) ) self::fail( 'no document root' );
        foreach ( $this->at as $number => $entry ) {
            if ( ! preg_match( '/\s*' . $number . '\s+' . $entry[1] . '\s+obj\b/A', $bytes, $m, 0, $entry[0] ) ) self::fail( "object $number is not where it should be" );
        }
    }

    /** Encrypted or signed: changing any byte would break it. */
    public function is_locked() {
        return isset( $this->trailer['/Encrypt'] ) || strpos( $this->bytes, '/ByteRange' ) !== false;
    }

    /**
     * Writes the file with its JPEG images scaled to $dpi.
     *
     * @param string $out      File to write.
     * @param int    $dpi      Resolution to keep.
     * @param int    $quality  JPEG quality.
     * @param float  $deadline microtime() after which the remaining images are copied unchanged.
     * @return int Images replaced.
     */
    public function write_shrunk( $out, $dpi, $quality, $deadline ) {
        // ponytail: an image is assumed to fill the longest page side, so a small
        // picture on a page keeps more pixels than it needs. Reading the page
        // drawing commands would give its real size.
        $longest = (int) ceil( $this->longest_page_side() / 72 * $dpi );
        $images  = [];
        $masks   = [];
        foreach ( $this->at as $number => $entry ) {
            $image = $this->image( $number );
            if ( ! $image ) continue;
            $images[ $number ] = $image;
            if ( preg_match( '/^(\d+)/', $image['dict']['/SMask'] ?? '', $m ) ) $masks[ (int) $m[1] ] = true;
        }
        $changes = [];
        foreach ( array_diff_key( $images, $masks ) as $image ) { // a soft mask must stay grey
            if ( microtime( true ) >= $deadline ) {
                $this->partial = true;
                break;
            }
            $new = $this->shrink_image( $image, $longest, $quality );
            if ( $new !== null ) $changes[ $image['start'] ] = [ $image['end'], $new ];
        }
        ksort( $changes );
        $this->write( $out, $changes );
        return count( $changes );
    }

    // ------------------------------------------------------------- reading

    private static function fail( $why ) {
        throw new RuntimeException( $why );
    }

    /** Position of the next token at or after $p. */
    private static function token( $s, $p ) {
        for ( ;; ) {
            $p += strspn( $s, self::SPACE, $p );
            if ( ( $s[ $p ] ?? '' ) !== '%' ) return $p;
            $p += strcspn( $s, "\r\n", $p );
        }
    }

    /** Position just after the value that starts at $p. */
    private static function skip( $s, $p, $depth = 0 ) {
        if ( $depth > 50 ) self::fail( 'nested too deep' );
        $p = self::token( $s, $p );
        $c = $s[ $p ] ?? '';
        if ( $c === '(' ) {
            for ( $open = 1, $p++; $open > 0; $p++ ) {
                $p += strcspn( $s, '\\()', $p );
                $c  = $s[ $p ] ?? '';
                if ( $c === '' ) self::fail( 'unfinished string' );
                if ( $c === '\\' ) $p++;
                elseif ( $c === '(' ) $open++;
                else $open--;
            }
            return $p;
        }
        if ( $c === '[' || substr( $s, $p, 2 ) === '<<' ) {
            $close = $c === '[' ? ']' : '>>';
            $p    += strlen( $close );
            for ( ;; ) {
                $p = self::token( $s, $p );
                if ( substr( $s, $p, strlen( $close ) ) === $close ) return $p + strlen( $close );
                $p = self::skip( $s, $p, $depth + 1 );
            }
        }
        if ( $c === '<' ) {
            $end = strpos( $s, '>', $p );
            if ( $end === false ) self::fail( 'unfinished string' );
            return $end + 1;
        }
        if ( preg_match( '/\d+\s+\d+\s+R\b/A', $s, $m, 0, $p ) ) return $p + strlen( $m[0] );
        $length = $c === '/' ? 1 + strcspn( $s, self::DELIM, $p + 1 ) : strcspn( $s, self::DELIM, $p );
        if ( $c === '' || $length === 0 ) self::fail( 'unexpected data' );
        return $p + $length;
    }

    /**
     * The dictionary at $p as key => raw value; $p moves past it.
     *
     * @return array|null null when there is no dictionary at $p.
     */
    private static function dict( $s, &$p ) {
        $p = self::token( $s, $p );
        if ( substr( $s, $p, 2 ) !== '<<' ) return null;
        $p   += 2;
        $dict = [];
        for ( ;; ) {
            $p = self::token( $s, $p );
            if ( substr( $s, $p, 2 ) === '>>' ) {
                $p += 2;
                return $dict;
            }
            $end   = self::skip( $s, $p );
            $key   = substr( $s, $p, $end - $p );
            $p     = self::token( $s, $end );
            $end   = self::skip( $s, $p );
            $dict += [ $key => substr( $s, $p, $end - $p ) ];
            $p     = $end;
        }
    }

    /** Raw value, following one reference. */
    private function resolve( $raw ) {
        if ( ! preg_match( '/^(\d+)\s+\d+\s+R$/', (string) $raw, $m ) ) return (string) $raw;
        $number = (int) $m[1];
        if ( isset( $this->at[ $number ] ) ) {
            $s = $this->bytes;
            $p = strpos( $s, 'obj', $this->at[ $number ][0] ) + 3;
        } elseif ( isset( $this->packed[ $number ] ) ) {
            list( $s, $offsets ) = $this->object_stream( $this->packed[ $number ][0] );
            if ( ! isset( $offsets[ $number ] ) ) return '';
            $p = $offsets[ $number ];
        } else {
            return '';
        }
        $p = self::token( $s, $p );
        return substr( $s, $p, self::skip( $s, $p ) - $p );
    }

    /** Dictionary and data range of the stream whose value starts at $p, or null. */
    private function stream( $p ) {
        $start = self::token( $this->bytes, $p );
        $dict  = self::dict( $this->bytes, $p );
        if ( ! $dict || ! preg_match( '/\s*stream\r?\n/A', $this->bytes, $m, 0, $p ) ) return null;
        $data   = $p + strlen( $m[0] );
        $length = $this->resolve( $dict['/Length'] ?? '' );
        if ( ! ctype_digit( $length ) || ! preg_match( '/\s*endstream/A', $this->bytes, $m, 0, $data + (int) $length ) ) return null;
        return [ 'dict' => $dict, 'start' => $start, 'data' => $data, 'length' => (int) $length, 'end' => $data + (int) $length + strlen( $m[0] ) ];
    }

    /** Decoded cross-reference or object stream. */
    private function decode( array $stream ) {
        $data   = substr( $this->bytes, $stream['data'], $stream['length'] );
        $filter = trim( $stream['dict']['/Filter'] ?? '', "[] \r\n\t" );
        if ( $filter === '' ) return $data;
        $data = $filter === '/FlateDecode' ? @gzuncompress( $data, self::MAX_STREAM ) : false;
        if ( $data === false ) self::fail( 'unknown stream encoding' );
        $parms     = $stream['dict']['/DecodeParms'] ?? '';
        $predictor = preg_match( '/\/Predictor\s+(\d+)/', $parms, $m ) ? (int) $m[1] : 1;
        if ( $predictor === 1 ) return $data;
        if ( $predictor < 10 || preg_match( '/\/(Colors|BitsPerComponent)\b/', $parms ) && ! preg_match( '/\/Colors\s+1\b/', $parms ) ) self::fail( 'unknown predictor' );
        $columns = preg_match( '/\/Columns\s+(\d+)/', $parms, $m ) ? (int) $m[1] : 1;
        $above   = array_fill( 0, $columns + 1, 0 );
        $out     = '';
        foreach ( str_split( $data, $columns + 1 ) as $row ) {
            $row  = array_values( unpack( 'C*', $row ) );
            $line = [ 0 ]; // one zero to the left of the first byte
            for ( $i = 1, $n = count( $row ); $i < $n; $i++ ) {
                $left = $line[ $i - 1 ];
                $up   = $above[ $i ];
                switch ( $row[0] ) {
                    case 0: $add = 0; break;
                    case 1: $add = $left; break;
                    case 2: $add = $up; break;
                    case 3: $add = ( $left + $up ) >> 1; break;
                    default:
                        $corner = $above[ $i - 1 ];
                        $guess  = $left + $up - $corner;
                        $a = abs( $guess - $left ); $b = abs( $guess - $up ); $c = abs( $guess - $corner );
                        $add = $a <= $b && $a <= $c ? $left : ( $b <= $c ? $up : $corner );
                }
                $line[ $i ] = ( $row[ $i ] + $add ) & 255;
            }
            $above = $line;
            $out  .= pack( 'C*', ...array_slice( $line, 1 ) );
        }
        return $out;
    }

    /** @return array [ decoded data, object number => position in it ] */
    private function object_stream( $number ) {
        if ( isset( $this->streams[ $number ] ) ) return $this->streams[ $number ];
        $stream = isset( $this->at[ $number ] ) ? $this->stream( strpos( $this->bytes, 'obj', $this->at[ $number ][0] ) + 3 ) : null;
        if ( ! $stream ) self::fail( "object stream $number is missing" );
        $data    = $this->decode( $stream );
        $first   = (int) ( $stream['dict']['/First'] ?? 0 );
        $header  = preg_split( '/\s+/', trim( substr( $data, 0, $first ) ) );
        $offsets = [];
        for ( $i = 0; $i + 1 < count( $header ); $i += 2 ) $offsets[ (int) $header[ $i ] ] = $first + (int) $header[ $i + 1 ];
        return $this->streams[ $number ] = [ $data, $offsets ];
    }

    /** Reads one cross-reference section; entries already known are newer and win. */
    private function read_section( $offset ) {
        $s = $this->bytes;
        $p = self::token( $s, $offset );
        if ( substr( $s, $p, 4 ) === 'xref' ) {
            $p += 4;
            while ( preg_match( '/\s*(\d+)\s+(\d+)\s*/A', $s, $m, 0, $p ) ) {
                $p     += strlen( $m[0] );
                $number = (int) $m[1];
                for ( $end = $number + (int) $m[2]; $number < $end; $number++ ) {
                    if ( ! preg_match( '/(\d{10}) (\d{5}) ([nf])\s*/A', $s, $m, 0, $p ) ) self::fail( 'bad cross-reference table' );
                    $p += strlen( $m[0] );
                    $this->add_entry( $number, $m[3] === 'n' ? 1 : 0, (int) $m[1], (int) $m[2] );
                }
            }
            $p = self::token( $s, $p );
            if ( substr( $s, $p, 7 ) !== 'trailer' ) self::fail( 'no trailer' );
            $p   += 7;
            $dict = self::dict( $s, $p );
            if ( $dict === null ) self::fail( 'no trailer' );
            return $dict;
        }
        if ( ! preg_match( '/\d+\s+\d+\s+obj\b/A', $s, $m, 0, $p ) ) self::fail( 'no cross-reference' );
        $stream = $this->stream( $p + strlen( $m[0] ) );
        if ( ! $stream || ( $stream['dict']['/Type'] ?? '' ) !== '/XRef' ) self::fail( 'no cross-reference' );
        $data  = $this->decode( $stream );
        $width = array_map( 'intval', preg_split( '/\s+/', trim( $stream['dict']['/W'] ?? '', "[] \r\n\t" ) ) );
        $size  = array_sum( $width );
        if ( count( $width ) !== 3 || $size < 1 || max( $width ) > 7 ) self::fail( 'bad cross-reference stream' );
        $index = isset( $stream['dict']['/Index'] ) ? preg_split( '/\s+/', trim( $stream['dict']['/Index'], "[] \r\n\t" ) ) : [ 0, (int) ( $stream['dict']['/Size'] ?? 0 ) ];
        $p     = 0;
        foreach ( array_chunk( $index, 2 ) as $range ) {
            for ( $number = (int) $range[0], $end = $number + (int) ( $range[1] ?? 0 ); $number < $end; $number++, $p += $size ) {
                if ( $p + $size > strlen( $data ) ) return $stream['dict'];
                $field = [];
                $q     = $p;
                foreach ( $width as $w ) {
                    $field[] = $w ? (int) hexdec( bin2hex( substr( $data, $q, $w ) ) ) : null;
                    $q      += $w;
                }
                $this->add_entry( $number, $field[0] === null ? 1 : $field[0], (int) $field[1], (int) $field[2] );
            }
        }
        return $stream['dict'];
    }

    private function add_entry( $number, $type, $a, $b ) {
        if ( isset( $this->known[ $number ] ) ) return;
        $this->known[ $number ] = true;
        if ( count( $this->known ) > 2000000 || $number > 8388607 ) self::fail( 'too many objects' );
        if ( $type === 1 && $a > 0 ) $this->at[ $number ] = [ $a, $b ];
        elseif ( $type === 2 ) $this->packed[ $number ] = [ $a, $b ];
    }

    /** Longest side of the largest page, in points; A4 when no page says. */
    private function longest_page_side() {
        $texts = [ $this->bytes ];
        foreach ( array_unique( array_column( $this->packed, 0 ) ) as $number ) $texts[] = $this->object_stream( $number )[0];
        $longest = 0;
        foreach ( $texts as $text ) {
            if ( ! preg_match_all( '/\/MediaBox\s*\[\s*([-+.\d]+)\s+([-+.\d]+)\s+([-+.\d]+)\s+([-+.\d]+)\s*\]/', $text, $boxes, PREG_SET_ORDER ) ) continue;
            foreach ( $boxes as $box ) $longest = max( $longest, abs( $box[3] - $box[1] ), abs( $box[4] - $box[2] ) );
        }
        return $longest > 0 ? $longest : 842;
    }

    // -------------------------------------------------------------- images

    /** The stream of object $number when it is a JPEG image, else null. */
    private function image( $number ) {
        $p = strpos( $this->bytes, 'obj', $this->at[ $number ][0] ) + 3;
        // Cheap test first: most objects are not images.
        if ( strpos( substr( $this->bytes, $p, 4096 ), '/Image' ) === false ) return null;
        $stream = $this->stream( $p );
        return $stream && ( $stream['dict']['/Subtype'] ?? '' ) === '/Image' ? $stream : null;
    }

    /** New object body (dictionary and stream), or null to keep the image. */
    private function shrink_image( array $image, $longest, $quality ) {
        $dict   = $image['dict'];
        $filter = preg_replace( '/[\[\]\s]+/', '', $this->resolve( $dict['/Filter'] ?? '' ) );
        if ( ! in_array( $filter, [ '/DCTDecode', '/FlateDecode/DCTDecode' ], true ) ) return null;
        if ( isset( $dict['/Mask'] ) && $dict['/Mask'][0] === '[' ) return null;          // colours that must stay exact
        if ( strpos( $dict['/DecodeParms'] ?? '', 'ColorTransform' ) !== false ) return null;
        if ( strpos( $this->resolve( $dict['/SMask'] ?? '' ), '/Matte' ) !== false ) return null; // tied to the image size

        $jpeg = substr( $this->bytes, $image['data'], $image['length'] );
        if ( $filter !== '/DCTDecode' ) $jpeg = (string) @gzuncompress( $jpeg, self::MAX_STREAM );
        $info     = @getimagesizefromstring( $jpeg );
        $channels = $info['channels'] ?? 0;
        if ( ! $info || $info[2] !== IMAGETYPE_JPEG || ( $info['bits'] ?? 0 ) !== 8 ) return null;
        list( $width, $height ) = $info;
        if ( $width !== (int) $this->resolve( $dict['/Width'] ?? '' ) || $height !== (int) $this->resolve( $dict['/Height'] ?? '' ) ) return null;

        $space = $this->resolve( $dict['/ColorSpace'] ?? '' );
        if ( $channels === 1 && $space === '/DeviceGray' && ! isset( $dict['/Decode'] ) ) {
            $dict['/ColorSpace'] = '/DeviceRGB'; // GD only writes three-channel JPEGs
        } elseif ( $channels !== 3 || ( $space !== '/DeviceRGB' && ! preg_match( '#^\[\s*/(ICCBased|CalRGB)\b#', $space ) ) ) {
            return null;
        }

        $scale = min( 1, $longest / max( $width, $height ) );
        // Already small for its size: another pass would only cost quality.
        if ( $scale > 0.9 && $image['length'] * 8 < $width * $height ) return null;
        $new_width  = max( 1, (int) round( $width * $scale ) );
        $new_height = max( 1, (int) round( $height * $scale ) );
        if ( ! self::fits_in_memory( ( $width * $height + $new_width * $new_height ) * 5 ) ) return null;

        $picture = @imagecreatefromstring( $jpeg );
        if ( ! $picture ) return null;
        if ( $new_width < $width ) {
            $small = imagecreatetruecolor( $new_width, $new_height );
            imagecopyresampled( $small, $picture, 0, 0, 0, 0, $new_width, $new_height, $width, $height );
            $picture = $small;
        }
        ob_start();
        $ok   = imagejpeg( $picture, null, $quality );
        $data = ob_get_clean();
        if ( ! $ok || strlen( $data ) > $image['length'] * 0.9 ) return null;

        unset( $dict['/DecodeParms'] );
        $dict['/Width']  = $new_width;
        $dict['/Height'] = $new_height;
        $dict['/Filter'] = '/DCTDecode';
        $dict['/Length'] = strlen( $data );
        $text            = '';
        foreach ( $dict as $key => $value ) $text .= "$key $value ";
        return "<< $text>>\nstream\n$data\nendstream";
    }

    /** Would another $bytes stay inside the PHP memory limit? */
    public static function fits_in_memory( $bytes ) {
        $limit = trim( (string) ini_get( 'memory_limit' ) );
        if ( (int) $limit <= 0 ) return true;
        $units  = [ 'K' => 1024, 'M' => 1048576, 'G' => 1073741824 ];
        $limit  = (int) $limit * ( $units[ strtoupper( substr( $limit, -1 ) ) ] ?? 1 );
        return memory_get_usage( true ) + $bytes < $limit * 0.9;
    }

    // ------------------------------------------------------------- writing

    /** @param array $changes start => [ end, new bytes ], in file order. */
    private function write( $out, array $changes ) {
        $file = @fopen( $out, 'wb' );
        if ( ! $file ) self::fail( 'cannot write' );
        $offsets = [];
        foreach ( $this->at as $number => $entry ) $offsets[ $number ] = $entry[0];
        asort( $offsets );
        $moved = [];
        $shift = 0;
        $done  = 0;
        $put   = function ( $data ) use ( $file ) {
            if ( fwrite( $file, $data ) !== strlen( $data ) ) self::fail( 'cannot write' );
        };
        $starts = array_keys( $changes );
        $next   = 0;
        foreach ( $offsets as $number => $offset ) {
            for ( ; isset( $starts[ $next ] ) && $starts[ $next ] < $offset; $next++ ) {
                list( $end, $new ) = $changes[ $starts[ $next ] ];
                $shift            += strlen( $new ) - ( $end - $starts[ $next ] );
            }
            $moved[ $number ] = $offset + $shift;
        }
        foreach ( $changes as $start => $change ) {
            $put( substr( $this->bytes, $done, $start - $done ) );
            $put( $change[1] );
            $done = $change[0];
        }
        $put( substr( $this->bytes, $done ) );
        $put( "\n" );
        $xref = ftell( $file );
        $put( $this->cross_reference( $moved, $xref ) . "startxref\n$xref\n%%EOF\n" );
        if ( ! fclose( $file ) ) self::fail( 'cannot write' );
    }

    /** One complete cross-reference section, so the older ones are never read. */
    private function cross_reference( array $moved, $xref ) {
        $last = max( array_keys( $moved + $this->packed ) );
        $keep = '';
        foreach ( [ '/Root', '/Info', '/ID' ] as $key ) {
            if ( isset( $this->trailer[ $key ] ) ) $keep .= "$key {$this->trailer[ $key ]} ";
        }
        if ( ! $this->packed ) {
            $size  = $last + 1;
            $table = "xref\n0 $size\n0000000000 65535 f \n";
            for ( $n = 1; $n <= $last; $n++ ) {
                $table .= isset( $moved[ $n ] ) ? sprintf( "%010d %05d n \n", $moved[ $n ], $this->at[ $n ][1] ) : "0000000000 65535 f \n";
            }
            return $table . "trailer\n<< /Size $size $keep>>\n";
        }
        $self           = $last + 1;
        $moved[ $self ] = $xref;
        $rows           = pack( 'CNn', 0, 0, 65535 );
        for ( $n = 1; $n <= $self; $n++ ) {
            if ( isset( $moved[ $n ] ) ) $rows .= pack( 'CNn', 1, $moved[ $n ], $this->at[ $n ][1] ?? 0 );
            elseif ( isset( $this->packed[ $n ] ) ) $rows .= pack( 'CNn', 2, $this->packed[ $n ][0], $this->packed[ $n ][1] );
            else $rows .= pack( 'CNn', 0, 0, 65535 );
        }
        $rows = gzcompress( $rows, 9 );
        return "$self 0 obj\n<< /Type /XRef /Size " . ( $self + 1 ) . " /W [1 4 2] $keep/Filter /FlateDecode /Length " . strlen( $rows ) . " >>\nstream\n$rows\nendstream\nendobj\n";
    }
}

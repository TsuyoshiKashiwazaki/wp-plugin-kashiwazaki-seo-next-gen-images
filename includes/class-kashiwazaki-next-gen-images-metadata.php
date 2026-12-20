<?php
/**
 * 画像の中の情報（メタデータ）の引き継ぎ。
 *
 * 変換した WebP・AVIF に、元の画像に入っている情報（撮影者・著作権・撮影日時・カメラの機種・撮影場所・説明文など）を書き足す。
 *
 * - 元の画像の EXIF と XMP は、そのまま写す。変えるのは向きの値だけ（変換のときに画素を回してあるので、値を残すと二重に回る）。
 * - WebP・AVIF に入れる場所が無い形式の情報（IPTC の古い形式・PNG の文字情報）は、同じ意味の XMP の項目にして入れる。
 * - どの変換エンジンで作ったファイルにも、同じ手順で書き足す。
 * - 書き足せないとき（想定していない構造など）は、変換したファイルをそのまま使う。
 *
 * @package Kashiwazaki_Next_Gen_Images
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 画像の中の情報の読み取りと書き足し。
 */
final class Kashiwazaki_Next_Gen_Images_Metadata {

	/** 書き足しの対象にする変換ファイルの大きさの上限（バイト）。 */
	const MAX_OUTPUT_BYTES = 67108864;

	/** 1 つの値の長さの上限（バイト）。 */
	const MAX_TEXT = 2000;

	/** 読み取る XMP の大きさの上限（バイト）。 */
	const MAX_XMP = 1048576;

	const NS_RDF       = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
	const NS_DC        = 'http://purl.org/dc/elements/1.1/';
	const NS_PHOTOSHOP = 'http://ns.adobe.com/photoshop/1.0/';
	const NS_RIGHTS    = 'http://ns.adobe.com/xap/1.0/rights/';
	const NS_PLUS      = 'http://ns.useplus.org/ldf/xmp/1.0/';
	const NS_IPTC_EXT  = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';
	const NS_IPTC_CORE = 'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/';
	const NS_XML       = 'http://www.w3.org/XML/1998/namespace';

	/**
	 * 変換したファイルに、元の画像に入っている情報を書き足す。
	 *
	 * @param string     $src    元の画像。
	 * @param string     $mime   元の画像の MIME。
	 * @param string     $dest   変換したファイル（一時ファイル）。
	 * @param string     $format webp|avif。
	 * @param int        $width  変換したファイルの幅。
	 * @param int        $height 変換したファイルの高さ。
	 * @param array|null $origin 元の画像に情報が無いときに読む、アップロードした元の画像（path・mime）。無ければ null。
	 * @param int        $max    アップロードした元の画像から補うとき、書き足した結果がこのバイト数以上になるなら書き足さない（0 なら制限なし）。
	 * @return bool 書き足したら true。情報が無い・書き足せないときは false（変換したファイルはそのまま）。
	 */
	public static function carry( $src, $mime, $dest, $format, $width, $height, $origin = null, $max = 0 ) {
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			return false;
		}
		if ( ! apply_filters( 'kashiwazaki_next_gen_images_keep_metadata', true, $src, $format ) ) {
			return false;
		}
		$side = '';
		try {
			$meta        = self::collect( $src, $mime );
			$from_origin = false;
			if ( '' === $meta['exif'] && '' === $meta['xmp'] && is_array( $origin ) && ! empty( $origin['path'] ) && ! empty( $origin['mime'] ) && $origin['path'] !== $src ) {
				// サイズ違いの画像は、作られるときに情報が落ちていることがある。アップロードした元の画像から読む。
				$meta        = self::collect( (string) $origin['path'], (string) $origin['mime'] );
				$from_origin = true;
			}
			$exif = $meta['exif'];
			$xmp  = $meta['xmp'];
			if ( '' === $exif && '' === $xmp ) {
				return false;
			}

			clearstatcache( true, $dest );
			$size = @filesize( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! is_int( $size ) || $size < 32 || $size > self::MAX_OUTPUT_BYTES || ! self::has_memory( $size * 4 + 4194304 ) ) {
				return false;
			}
			$data = @file_get_contents( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_string( $data ) || strlen( $data ) !== $size ) {
				return false;
			}
			$out = ( 'webp' === $format ) ? self::webp_add( $data, $exif, $xmp, (int) $width, (int) $height ) : self::avif_add( $data, $exif, $xmp );
			unset( $data );
			if ( ! is_string( $out ) ) {
				return false;
			}
			if ( $from_origin && $max > 0 && $size < $max && strlen( $out ) >= $max ) {
				// サイズ違いの画像そのものには情報が無く、元の画像から補うと、そのサイズの画像以上の大きさになる（小さな画像）。変換したファイルをそのまま使う。
				return false;
			}

			// 別の一時ファイルに書き、確かめてから、変換したファイルと入れ替える（途中で失敗しても、変換したファイルは壊れない）。
			$rand = bin2hex( random_bytes( 4 ) );
			$side = preg_replace( '/\.[A-Za-z0-9]{8}\.tmp$/D', '.' . $rand . '.tmp', $dest, 1, $count );
			if ( ! is_string( $side ) || 1 !== $count || $side === $dest ) {
				$side = $dest . '.' . $rand . '.tmp';
			}
			Kashiwazaki_Next_Gen_Images_Engine::register_tmp( $side );
			$written = @file_put_contents( $side, $out, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( strlen( $out ) !== $written || ! Kashiwazaki_Next_Gen_Images_Engine::verify_output( $side, $format, $width, $height ) ) {
				Kashiwazaki_Next_Gen_Images_Engine::remove_tmp( $side );
				return false;
			}
			$perms = @fileperms( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $perms ) {
				@chmod( $side, $perms & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			}
			if ( ! @rename( $side, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				Kashiwazaki_Next_Gen_Images_Engine::remove_tmp( $side );
				return false;
			}
			Kashiwazaki_Next_Gen_Images_Engine::remove_tmp( $side ); // 登録を外す（ファイルは入れ替え済みで、もう無い）。
			clearstatcache( true, $dest );
			return true;
		} catch ( Throwable $e ) {
			if ( '' !== $side ) {
				Kashiwazaki_Next_Gen_Images_Engine::remove_tmp( $side );
			}
			return false;
		}
	}

	/**
	 * 画像ファイルから、変換したファイルに書き足す EXIF と XMP を用意する。
	 *
	 * @param string $path パス。
	 * @param string $mime MIME。
	 * @return array exif（TIFF ヘッダーから始まるバイト列）・xmp（パケット）。無ければ空文字。
	 */
	public static function collect( $path, $mime ) {
		$blocks = self::blocks( $path, $mime );
		if ( null === $blocks ) {
			return array(
				'exif' => '',
				'xmp'  => '',
			);
		}
		$in_xmp = ( '' !== $blocks['xmp'] ) ? self::xmp_info( $blocks['xmp'] ) : null;
		$others = self::other_info( $blocks );

		// EXIF は、入っていたものをそのまま写す。無ければ、ほかの場所から読めた撮影者・著作権で作る。
		$exif = self::exif_passthrough( $blocks['exif'] );
		if ( '' === $exif ) {
			$exif = self::build_exif( self::merge_info( $in_xmp, $others ) );
		}

		// XMP も、入っていたものをそのまま写す。XMP に無くて、ほかの場所（IPTC の古い形式・EXIF・PNG の文字情報）にだけある項目は、足す。
		$xmp = self::xmp_passthrough( $blocks['xmp'] );
		if ( '' === $xmp ) {
			$xmp = self::build_xmp( self::merge_info( $in_xmp, $others ) );
		} elseif ( null !== $in_xmp ) {
			$extra = self::empty_info();
			foreach ( array_merge( array( 'creator', 'keywords', 'copyright', 'title', 'description' ), array_keys( self::plain_fields() ) ) as $k ) {
				if ( empty( $in_xmp[ $k ] ) && ! empty( $others[ $k ] ) ) {
					$extra[ $k ] = $others[ $k ];
				}
			}
			$xmp = self::xmp_supplement( $xmp, $extra );
		}
		return array(
			'exif' => $exif,
			'xmp'  => $xmp,
		);
	}

	/**
	 * 画像ファイルから、おもな項目を読む（診断・確認用）。
	 *
	 * @param string $path パス。
	 * @param string $mime MIME。
	 * @return array empty_info() と同じ鍵。
	 */
	public static function read_rights( $path, $mime ) {
		$blocks = self::blocks( $path, $mime );
		if ( null === $blocks ) {
			return self::empty_info();
		}
		return self::merge_info( ( '' !== $blocks['xmp'] ) ? self::xmp_info( $blocks['xmp'] ) : null, self::other_info( $blocks ) );
	}

	/**
	 * 1 つの文字の値を持つ項目（鍵 => XMP の接頭辞・名前空間・名前）。
	 *
	 * @return array
	 */
	private static function plain_fields() {
		return array(
			'credit'                 => array( 'photoshop', self::NS_PHOTOSHOP, 'Credit' ),
			'headline'               => array( 'photoshop', self::NS_PHOTOSHOP, 'Headline' ),
			'city'                   => array( 'photoshop', self::NS_PHOTOSHOP, 'City' ),
			'state'                  => array( 'photoshop', self::NS_PHOTOSHOP, 'State' ),
			'country'                => array( 'photoshop', self::NS_PHOTOSHOP, 'Country' ),
			'date_created'           => array( 'photoshop', self::NS_PHOTOSHOP, 'DateCreated' ),
			'source'                 => array( 'photoshop', self::NS_PHOTOSHOP, 'Source' ),
			'instructions'           => array( 'photoshop', self::NS_PHOTOSHOP, 'Instructions' ),
			'authors_position'       => array( 'photoshop', self::NS_PHOTOSHOP, 'AuthorsPosition' ),
			'caption_writer'         => array( 'photoshop', self::NS_PHOTOSHOP, 'CaptionWriter' ),
			'transmission_reference' => array( 'photoshop', self::NS_PHOTOSHOP, 'TransmissionReference' ),
			'category'               => array( 'photoshop', self::NS_PHOTOSHOP, 'Category' ),
			'urgency'                => array( 'photoshop', self::NS_PHOTOSHOP, 'Urgency' ),
			'location'               => array( 'Iptc4xmpCore', self::NS_IPTC_CORE, 'Location' ),
			'country_code'           => array( 'Iptc4xmpCore', self::NS_IPTC_CORE, 'CountryCode' ),
		);
	}

	/**
	 * 項目の入れ物（空の状態）。
	 *
	 * @return array
	 */
	private static function empty_info() {
		return array(
			'creator'             => array(),
			'keywords'            => array(),
			'copyright'           => '',
			'credit'              => '',
			'title'               => '',
			'description'         => '',
			'headline'            => '',
			'city'                => '',
			'state'               => '',
			'country'             => '',
			'date_created'        => '',
			'source'              => '',
			'instructions'        => '',
			'authors_position'    => '',
			'caption_writer'      => '',
			'transmission_reference' => '',
			'category'            => '',
			'urgency'             => '',
			'location'            => '',
			'country_code'        => '',
			'web_statement'       => '',
			'usage_terms'         => '',
			'licensor'            => array(),
			'digital_source_type' => '',
			'exif_artist'         => '', // EXIF に入っていたままのバイト列。
			'exif_copyright'      => '',
		);
	}

	/**
	 * XMP から読んだ項目と、ほかの場所から読んだ項目を合わせる（XMP を優先）。
	 *
	 * @param array|null $in_xmp XMP から読んだ項目（読めなければ null）。
	 * @param array      $others ほかの場所から読んだ項目。
	 * @return array
	 */
	private static function merge_info( $in_xmp, array $others ) {
		$r = $others;
		if ( is_array( $in_xmp ) ) {
			foreach ( $in_xmp as $k => $v ) {
				if ( ! empty( $v ) ) {
					$r[ $k ] = $v;
				}
			}
		}
		return $r;
	}

	/**
	 * 画像ファイルから、情報のかたまり（EXIF・XMP・IPTC・文字情報）を取り出す。
	 *
	 * @param string $path パス。
	 * @param string $mime MIME。
	 * @return array|null 対象の形式でなければ null。
	 */
	private static function blocks( $path, $mime ) {
		if ( 'image/jpeg' === $mime ) {
			$blocks = self::jpeg_blocks( $path );
		} elseif ( 'image/png' === $mime ) {
			$blocks = self::png_blocks( $path );
		} elseif ( 'image/webp' === $mime ) {
			$blocks = self::webp_blocks( $path );
		} else {
			return null;
		}
		if ( ! isset( $blocks['text'] ) ) {
			$blocks['text'] = array();
		}
		return $blocks;
	}

	/**
	 * XMP 以外の場所（IPTC の古い形式・PNG の文字情報・EXIF）から、XMP にできる項目を読む。
	 *
	 * @param array $blocks 情報のかたまり。
	 * @return array empty_info() と同じ鍵。
	 */
	private static function other_info( array $blocks ) {
		$r = self::empty_info();
		if ( '' !== $blocks['iptc'] ) {
			foreach ( self::iim_info( $blocks['iptc'] ) as $k => $v ) {
				if ( ! empty( $v ) ) {
					$r[ $k ] = $v;
				}
			}
		}
		// PNG の文字情報（キーワードは PNG の仕様で決まっている英語の名前）。
		$text = array(
			'Author'      => 'creator',
			'Copyright'   => 'copyright',
			'Title'       => 'title',
			'Description' => 'description',
			'Comment'     => 'description',
			'Source'      => 'source',
		);
		foreach ( $text as $keyword => $k ) {
			if ( empty( $r[ $k ] ) && isset( $blocks['text'][ $keyword ] ) ) {
				$v = self::clean_text( $blocks['text'][ $keyword ] );
				if ( '' !== $v ) {
					$r[ $k ] = ( 'creator' === $k ) ? array( $v ) : $v;
				}
			}
		}
		if ( '' !== $blocks['exif'] ) {
			$e                   = self::exif_strings( $blocks['exif'] );
			$r['exif_artist']    = $e['artist'];
			$r['exif_copyright'] = $e['copyright'];
			if ( empty( $r['creator'] ) ) {
				$t = self::clean_text( self::to_utf8( $e['artist'] ) );
				if ( '' !== $t ) {
					$r['creator'] = array( $t );
				}
			}
			if ( '' === $r['copyright'] ) {
				// EXIF の Copyright は「撮影者の著作権 NUL 編集者の著作権」の 2 つに分かれていることがある。
				$parts = array();
				foreach ( explode( "\0", $e['copyright'] ) as $part ) {
					$part = self::clean_text( self::to_utf8( $part ) );
					if ( '' !== $part ) {
						$parts[] = $part;
					}
				}
				$r['copyright'] = self::clean_text( implode( ', ', $parts ) );
			}
		}
		return $r;
	}

	/**
	 * 文字コードが分からない値を UTF-8 にする（UTF-8 ならそのまま。違えば、シフト JIS・西欧の文字コードの順に試す）。
	 *
	 * @param string $v 値。
	 * @return string
	 */
	private static function to_utf8( $v ) {
		if ( ! is_string( $v ) || '' === $v || 1 === preg_match( '//u', $v ) || ! function_exists( 'mb_convert_encoding' ) ) {
			return (string) $v;
		}
		if ( function_exists( 'mb_check_encoding' ) && mb_check_encoding( $v, 'SJIS-win' ) ) {
			$c = @mb_convert_encoding( $v, 'UTF-8', 'SJIS-win' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_string( $c ) && '' !== $c && 1 === preg_match( '//u', $c ) ) {
				return $c;
			}
		}
		$c = @mb_convert_encoding( $v, 'UTF-8', 'Windows-1252' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return ( is_string( $c ) && 1 === preg_match( '//u', $c ) ) ? $c : $v;
	}

	/**
	 * EXIF をそのまま写せる形にする。向きの値だけを「回さない」に直す（画素は、変換のときに回してある）。
	 *
	 * @param string $t TIFF ヘッダーから始まるバイト列。
	 * @return string 写せなければ空文字。
	 */
	private static function exif_passthrough( $t ) {
		$n = strlen( $t );
		if ( $n < 14 || $n > self::MAX_XMP ) {
			return '';
		}
		$order = substr( $t, 0, 2 );
		if ( 'II' === $order ) {
			$u16 = 'v';
			$u32 = 'V';
		} elseif ( 'MM' === $order ) {
			$u16 = 'n';
			$u32 = 'N';
		} else {
			return '';
		}
		$magic = unpack( $u16, substr( $t, 2, 2 ) );
		$ifd   = unpack( $u32, substr( $t, 4, 4 ) );
		$ifd   = (int) $ifd[1];
		if ( 42 !== (int) $magic[1] || $ifd < 8 || $ifd + 2 > $n ) {
			return '';
		}
		$count = unpack( $u16, substr( $t, $ifd, 2 ) );
		$count = min( (int) $count[1], 512 );
		for ( $i = 0; $i < $count; $i++ ) {
			$p = $ifd + 2 + 12 * $i;
			if ( $p + 12 > $n ) {
				break;
			}
			$e = unpack( $u16 . 'tag/' . $u16 . 'type/' . $u32 . 'count', substr( $t, $p, 8 ) );
			if ( 0x0112 === (int) $e['tag'] && 3 === (int) $e['type'] && 1 === (int) $e['count'] ) {
				$t = substr_replace( $t, pack( $u16, 1 ), $p + 8, 2 );
			}
		}
		return $t;
	}

	/**
	 * XMP をそのまま写せる形にする。向きの値を「回さない」に直し、書き換え用の余白（空白だけの部分）を詰める。
	 *
	 * @param string $xmp XMP のパケット。
	 * @return string 写せなければ空文字。
	 */
	private static function xmp_passthrough( $xmp ) {
		if ( '' === $xmp || strlen( $xmp ) > self::MAX_XMP || false === strpos( $xmp, 'rdf:RDF' ) ) {
			return '';
		}
		$xmp = trim( $xmp, "\0 \t\r\n" );
		$out = preg_replace( '/(tiff:Orientation\s*=\s*["\'])\d(["\'])/', '${1}1${2}', $xmp );
		$out = is_string( $out ) ? preg_replace( '/(<tiff:Orientation>)\s*\d\s*(<\/tiff:Orientation>)/', '${1}1${2}', $out ) : null;
		$out = is_string( $out ) ? preg_replace( '/[ \t\r\n]{64,}(<\?xpacket end=)/', "\n" . '${1}', $out ) : null;
		return is_string( $out ) ? $out : $xmp;
	}

	/**
	 * XMP に無い項目を、XMP に足す（もとの中身には手を付けず、項目のかたまりを 1 つ足す）。
	 *
	 * @param string $xmp   XMP のパケット。
	 * @param array  $extra 足す項目。
	 * @return string
	 */
	private static function xmp_supplement( $xmp, array $extra ) {
		$block = self::description_block( $extra );
		$pos   = strrpos( $xmp, '</rdf:RDF>' );
		if ( '' === $block || false === $pos ) {
			return $xmp;
		}
		$out = substr_replace( $xmp, $block . "\n", $pos, 0 );
		if ( class_exists( 'DOMDocument' ) ) {
			// 足した結果が XML として読めることを確かめる。読めなければ、足さない。
			$from = strpos( $out, '<x:xmpmeta' );
			$to   = strrpos( $out, '</x:xmpmeta>' );
			$body = ( false !== $from && false !== $to && $to > $from ) ? substr( $out, $from, $to - $from + 12 ) : $out;
			$prev = libxml_use_internal_errors( true );
			$doc  = new DOMDocument();
			$ok   = ( false === stripos( $body, '<!DOCTYPE' ) ) && $doc->loadXML( $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			if ( ! $ok ) {
				return $xmp;
			}
		}
		return $out;
	}

	/**
	 * あとどれだけメモリを使えるか見て、必要量を満たすか返す。
	 *
	 * @param int $bytes 必要なバイト数。
	 * @return bool
	 */
	private static function has_memory( $bytes ) {
		$limit = ini_get( 'memory_limit' );
		if ( false === $limit || '' === $limit || '-1' === (string) $limit ) {
			return true;
		}
		$limit_bytes = wp_convert_hr_to_bytes( $limit );
		if ( $limit_bytes <= 0 ) {
			return true;
		}
		return ( $limit_bytes - memory_get_usage( true ) ) > $bytes;
	}

	/**
	 * 値を整える。UTF-8 として正しくない値は使わない（空文字を返す）。制御文字を除き、長さを切り詰める。
	 *
	 * @param mixed $v 値。
	 * @return string
	 */
	private static function clean_text( $v ) {
		if ( ! is_string( $v ) || '' === $v || 1 !== preg_match( '//u', $v ) ) {
			return '';
		}
		$v = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\xEF\xBF[\xBE\xBF]/', '', $v );
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( strlen( $v ) > self::MAX_TEXT ) {
			$v = substr( $v, 0, self::MAX_TEXT );
			// 文字の途中で切れたら、切れた文字を落とす。
			for ( $i = 0; $i < 4 && '' !== $v && 1 !== preg_match( '//u', $v ); $i++ ) {
				$v = substr( $v, 0, -1 );
			}
			$v = trim( $v );
		}
		return $v;
	}

	/**
	 * URL の値を整える（http・https だけ）。
	 *
	 * @param mixed $v 値。
	 * @return string
	 */
	private static function clean_url( $v ) {
		$v = self::clean_text( $v );
		return ( 1 === preg_match( '#^https?://[^\s<>"]+$#i', $v ) ) ? $v : '';
	}

	/**
	 * JPEG から EXIF・XMP・IPTC のデータを取り出す（画像データの手前まで）。
	 *
	 * @param string $path パス。
	 * @return array exif(TIFF ヘッダーから始まるバイト列)・xmp・iptc。無ければ空文字。
	 */
	private static function jpeg_blocks( $path ) {
		$out = array(
			'exif' => '',
			'xmp'  => '',
			'iptc' => '',
		);
		$fh  = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return $out;
		}
		$psir = '';
		if ( "\xFF\xD8" === fread( $fh, 2 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$pos     = 2;
			$padding = 0;
			for ( $n = 0; $n < 4096; $n++ ) {
				if ( 0 !== fseek( $fh, $pos ) ) {
					break;
				}
				$h = fread( $fh, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( ! is_string( $h ) || strlen( $h ) < 2 || "\xFF" !== $h[0] ) {
					break;
				}
				$marker = ord( $h[1] );
				if ( 0xFF === $marker ) {
					if ( ++$padding > 256 ) {
						break;
					}
					if ( 0 !== fseek( $fh, $pos ) ) {
						break;
					}
					$chunk = fread( $fh, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					$run   = is_string( $chunk ) ? strspn( $chunk, "\xFF" ) : 0;
					$pos  += max( 1, $run - 1 );
					continue;
				}
				if ( 0xD8 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) || 0x01 === $marker ) {
					$pos += 2;
					continue;
				}
				if ( 0xDA === $marker || 0xD9 === $marker || strlen( $h ) < 4 ) {
					break;
				}
				$seg = ( ord( $h[2] ) << 8 ) | ord( $h[3] );
				if ( $seg < 2 ) {
					break;
				}
				if ( ( 0xE1 === $marker || 0xED === $marker ) && $seg > 2 ) {
					$buf = fread( $fh, $seg - 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( is_string( $buf ) && strlen( $buf ) === $seg - 2 ) {
						if ( 0xE1 === $marker && '' === $out['exif'] && 'Exif' . "\0\0" === substr( $buf, 0, 6 ) ) {
							$out['exif'] = (string) substr( $buf, 6 );
						} elseif ( 0xE1 === $marker && '' === $out['xmp'] && 'http://ns.adobe.com/xap/1.0/' . "\0" === substr( $buf, 0, 29 ) ) {
							$out['xmp'] = (string) substr( $buf, 29 );
						} elseif ( 0xED === $marker && 'Photoshop 3.0' . "\0" === substr( $buf, 0, 14 ) && strlen( $psir ) < self::MAX_XMP ) {
							$psir .= substr( $buf, 14 ); // 大きいデータは、続きのセグメントに分かれている。
						}
					}
				}
				$pos += 2 + $seg;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// Photoshop の形式（8BIM）の中から、IPTC のデータ（番号 0x0404）を探す。
		$p = 0;
		$n = strlen( $psir );
		for ( $i = 0; $i < 512 && $p + 12 <= $n; $i++ ) {
			if ( '8BIM' !== substr( $psir, $p, 4 ) ) {
				break;
			}
			$id       = ( ord( $psir[ $p + 4 ] ) << 8 ) | ord( $psir[ $p + 5 ] );
			$name_len = ord( $psir[ $p + 6 ] );
			$p       += 6 + ( ( 1 + $name_len + 1 ) & ~1 ); // 名前は、長さの 1 バイトを含めて偶数にそろえてある。
			if ( $p + 4 > $n ) {
				break;
			}
			$len = unpack( 'N', substr( $psir, $p, 4 ) );
			$len = (int) $len[1];
			$p  += 4;
			if ( $len < 0 || $p + $len > $n ) {
				break;
			}
			if ( 0x0404 === $id ) {
				$out['iptc'] = (string) substr( $psir, $p, $len );
				break;
			}
			$p += $len + ( $len & 1 );
		}
		return $out;
	}

	/**
	 * PNG から EXIF・XMP・文字情報を取り出す。
	 *
	 * @param string $path パス。
	 * @return array exif・xmp・iptc(常に空文字)・text(キーワード => 値)。
	 */
	private static function png_blocks( $path ) {
		$out = array(
			'exif' => '',
			'xmp'  => '',
			'iptc' => '',
			'text' => array(),
		);
		$fh  = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return $out;
		}
		$kinds = array( 'eXIf', 'iTXt', 'tEXt', 'zTXt' );
		if ( "\x89PNG\r\n\x1a\n" === fread( $fh, 8 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			for ( $n = 0; $n < 200000; $n++ ) {
				$h = fread( $fh, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( ! is_string( $h ) || 8 !== strlen( $h ) ) {
					break;
				}
				$len  = unpack( 'N', substr( $h, 0, 4 ) );
				$len  = (int) $len[1];
				$type = substr( $h, 4, 4 );
				if ( $len < 0 || 'IEND' === $type ) {
					break;
				}
				if ( in_array( $type, $kinds, true ) && $len > 0 && $len <= self::MAX_XMP ) {
					$body = fread( $fh, $len ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( ! is_string( $body ) || strlen( $body ) !== $len ) {
						break;
					}
					$cut = strpos( $body, "\0" );
					$key = ( false !== $cut ) ? substr( $body, 0, $cut ) : '';
					if ( 'eXIf' === $type ) {
						if ( '' === $out['exif'] ) {
							$out['exif'] = ( 'Exif' . "\0\0" === substr( $body, 0, 6 ) ) ? (string) substr( $body, 6 ) : $body;
						}
					} elseif ( 'iTXt' === $type && false !== $cut && $len > $cut + 3 ) {
						// キーワード NUL・圧縮の有無・圧縮の方式・言語 NUL・訳したキーワード NUL・本文。
						$compressed = ord( $body[ $cut + 1 ] );
						$lang_end   = strpos( $body, "\0", $cut + 3 );
						$tr_end     = ( false !== $lang_end ) ? strpos( $body, "\0", $lang_end + 1 ) : false;
						if ( false !== $tr_end ) {
							$text = (string) substr( $body, $tr_end + 1 );
							if ( 1 === $compressed ) {
								$text = function_exists( 'gzuncompress' ) ? @gzuncompress( $text, self::MAX_XMP ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							}
							if ( is_string( $text ) ) {
								if ( 'XML:com.adobe.xmp' === $key ) {
									if ( '' === $out['xmp'] ) {
										$out['xmp'] = $text;
									}
								} elseif ( ! isset( $out['text'][ $key ] ) && count( $out['text'] ) < 64 ) {
									$out['text'][ $key ] = $text;
								}
							}
						}
					} elseif ( ( 'tEXt' === $type || 'zTXt' === $type ) && false !== $cut && ! isset( $out['text'][ $key ] ) && count( $out['text'] ) < 64 ) {
						$text = ( 'tEXt' === $type ) ? (string) substr( $body, $cut + 1 ) : ( function_exists( 'gzuncompress' ) ? @gzuncompress( (string) substr( $body, $cut + 2 ), self::MAX_XMP ) : false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						if ( is_string( $text ) && '' !== $text ) {
							$out['text'][ $key ] = self::to_utf8( $text ); // この 2 つの形式は西欧の文字コードで書く決まり。
						}
					}
					if ( 0 !== fseek( $fh, 4, SEEK_CUR ) ) {
						break;
					}
				} elseif ( 0 !== fseek( $fh, $len + 4, SEEK_CUR ) ) {
					break;
				}
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}

	/**
	 * WebP から EXIF・XMP のデータを取り出す。
	 *
	 * @param string $path パス。
	 * @return array exif・xmp・iptc(常に空文字)。
	 */
	private static function webp_blocks( $path ) {
		$out = array(
			'exif' => '',
			'xmp'  => '',
			'iptc' => '',
		);
		$fh  = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return $out;
		}
		$head = fread( $fh, 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( is_string( $head ) && 12 === strlen( $head ) && 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			for ( $n = 0; $n < 4096; $n++ ) {
				$h = fread( $fh, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( ! is_string( $h ) || 8 !== strlen( $h ) ) {
					break;
				}
				$type = substr( $h, 0, 4 );
				$len  = unpack( 'V', substr( $h, 4, 4 ) );
				$len  = (int) $len[1];
				if ( $len < 0 ) {
					break;
				}
				$pad = $len & 1;
				if ( ( 'EXIF' === $type || 'XMP ' === $type ) && $len > 0 && $len <= self::MAX_XMP ) {
					$body = fread( $fh, $len ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( ! is_string( $body ) || strlen( $body ) !== $len ) {
						break;
					}
					if ( 'EXIF' === $type && '' === $out['exif'] ) {
						$out['exif'] = ( 'Exif' . "\0\0" === substr( $body, 0, 6 ) ) ? (string) substr( $body, 6 ) : $body;
					} elseif ( 'XMP ' === $type && '' === $out['xmp'] ) {
						$out['xmp'] = $body;
					}
					if ( $pad && 0 !== fseek( $fh, 1, SEEK_CUR ) ) {
						break;
					}
				} elseif ( 0 !== fseek( $fh, $len + $pad, SEEK_CUR ) ) {
					break;
				}
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $out;
	}

	/**
	 * EXIF（TIFF の形式）から、Artist と Copyright を読む。値は入っていたままのバイト列（終わりの NUL は除く）。
	 *
	 * @param string $t TIFF ヘッダーから始まるバイト列。
	 * @return array artist・copyright。
	 */
	private static function exif_strings( $t ) {
		$out = array(
			'artist'    => '',
			'copyright' => '',
		);
		$n   = strlen( $t );
		if ( $n < 14 ) {
			return $out;
		}
		$order = substr( $t, 0, 2 );
		if ( 'II' === $order ) {
			$u16 = 'v';
			$u32 = 'V';
		} elseif ( 'MM' === $order ) {
			$u16 = 'n';
			$u32 = 'N';
		} else {
			return $out;
		}
		$magic = unpack( $u16, substr( $t, 2, 2 ) );
		$ifd   = unpack( $u32, substr( $t, 4, 4 ) );
		$ifd   = (int) $ifd[1];
		if ( 42 !== (int) $magic[1] || $ifd < 8 || $ifd + 2 > $n ) {
			return $out;
		}
		$count = unpack( $u16, substr( $t, $ifd, 2 ) );
		$count = min( (int) $count[1], 512 );
		for ( $i = 0; $i < $count; $i++ ) {
			$p = $ifd + 2 + 12 * $i;
			if ( $p + 12 > $n ) {
				break;
			}
			$e = unpack( $u16 . 'tag/' . $u16 . 'type/' . $u32 . 'count', substr( $t, $p, 8 ) );
			if ( ( 0x013B !== (int) $e['tag'] && 0x8298 !== (int) $e['tag'] ) || 2 !== (int) $e['type'] ) {
				continue;
			}
			$len = (int) $e['count'];
			if ( $len < 1 || $len > 65535 ) {
				continue;
			}
			if ( $len <= 4 ) {
				$v = substr( $t, $p + 8, $len );
			} else {
				$off = unpack( $u32, substr( $t, $p + 8, 4 ) );
				$off = (int) $off[1];
				if ( $off < 8 || $off + $len > $n ) {
					continue;
				}
				$v = substr( $t, $off, $len );
			}
			if ( 0x013B === (int) $e['tag'] ) {
				$cut = strpos( $v, "\0" );
				$v   = trim( false === $cut ? $v : substr( $v, 0, $cut ) );
				if ( '' === $out['artist'] ) {
					$out['artist'] = substr( $v, 0, self::MAX_TEXT );
				}
			} elseif ( '' === $out['copyright'] ) {
				$v = rtrim( $v, "\0" );
				if ( '' !== trim( str_replace( "\0", '', $v ) ) ) {
					$out['copyright'] = substr( $v, 0, self::MAX_TEXT );
				}
			}
		}
		return $out;
	}

	/**
	 * IPTC の古い形式（IIM）から、XMP にできる項目を読む。
	 *
	 * @param string $d IIM のバイト列。
	 * @return array 読み取れた項目だけ（empty_info() の鍵）。
	 */
	private static function iim_info( $d ) {
		// 番号（レコード 2 のデータセット）と、項目の対応。
		$single = array(
			5   => 'title',
			10  => 'urgency',
			15  => 'category',
			40  => 'instructions',
			85  => 'authors_position',
			90  => 'city',
			92  => 'location',
			95  => 'state',
			100 => 'country_code',
			101 => 'country',
			103 => 'transmission_reference',
			105 => 'headline',
			110 => 'credit',
			115 => 'source',
			116 => 'copyright',
			120 => 'description',
			122 => 'caption_writer',
		);
		$time   = '';
		$out    = array();
		$n      = strlen( $d );
		$pos    = 0;
		$utf8   = false;
		for ( $i = 0; $i < 4096 && $pos + 5 <= $n; $i++ ) {
			if ( "\x1C" !== $d[ $pos ] ) {
				break;
			}
			$rec = ord( $d[ $pos + 1 ] );
			$set = ord( $d[ $pos + 2 ] );
			$len = ( ord( $d[ $pos + 3 ] ) << 8 ) | ord( $d[ $pos + 4 ] );
			if ( $len & 0x8000 || $pos + 5 + $len > $n ) {
				break; // 長さを別に持つ形（大きなデータ）は扱わない。
			}
			$v    = substr( $d, $pos + 5, $len );
			$pos += 5 + $len;
			if ( 1 === $rec && 90 === $set ) {
				$utf8 = ( "\x1B%G" === $v ); // 文字コードの指定（UTF-8）。
				continue;
			}
			if ( 2 !== $rec ) {
				continue;
			}
			$v = self::clean_text( $utf8 ? $v : self::to_utf8( $v ) );
			if ( '' === $v ) {
				continue;
			}
			if ( 80 === $set || 25 === $set ) {
				$k = ( 80 === $set ) ? 'creator' : 'keywords';
				if ( ! isset( $out[ $k ] ) ) {
					$out[ $k ] = array();
				}
				if ( count( $out[ $k ] ) < 64 ) {
					$out[ $k ][] = $v;
				}
			} elseif ( 55 === $set ) {
				if ( ! isset( $out['date_created'] ) && 1 === preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $v, $m ) ) {
					$out['date_created'] = $m[1] . '-' . $m[2] . '-' . $m[3];
				}
			} elseif ( 60 === $set ) {
				if ( '' === $time && 1 === preg_match( '/^(\d{2})(\d{2})(\d{2})(?:([+-]\d{2})(\d{2}))?$/', $v, $m ) ) {
					$time = 'T' . $m[1] . ':' . $m[2] . ':' . $m[3] . ( isset( $m[4] ) ? $m[4] . ':' . $m[5] : '' );
				}
			} elseif ( isset( $single[ $set ] ) && ! isset( $out[ $single[ $set ] ] ) ) {
				$out[ $single[ $set ] ] = $v;
			}
		}
		if ( '' !== $time && isset( $out['date_created'] ) ) {
			$out['date_created'] .= $time; // 撮影の日付に、時刻（別の項目）を合わせる。
		}
		return $out;
	}

	/**
	 * XMP から、おもな項目を読む。
	 *
	 * @param string $xmp XMP のパケット。
	 * @return array|null 読み取れた項目だけ（empty_info() の鍵）。XML として読めなければ null。
	 */
	private static function xmp_info( $xmp ) {
		$out = array();
		if ( ! class_exists( 'DOMDocument' ) || strlen( $xmp ) > self::MAX_XMP ) {
			return null;
		}
		// 文書型の宣言・実体の宣言を含むものは読まない（外部の参照や、展開で大きくなる中身を避ける）。
		if ( false !== stripos( $xmp, '<!DOCTYPE' ) || false !== stripos( $xmp, '<!ENTITY' ) ) {
			return null;
		}
		$xmp  = trim( $xmp, "\0 \t\r\n" );
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$ok   = ( '' !== $xmp ) && $doc->loadXML( $xmp, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		if ( ! $ok ) {
			// 前後に余分なバイトがあるパケットは、本体の要素だけを取り出して読み直す。
			$from = strpos( $xmp, '<x:xmpmeta' );
			$to   = strrpos( $xmp, '</x:xmpmeta>' );
			if ( false !== $from && false !== $to && $to > $from ) {
				$doc = new DOMDocument();
				$ok  = $doc->loadXML( substr( $xmp, $from, $to - $from + 12 ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			}
		}
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return null;
		}

		$descs = array();
		foreach ( $doc->getElementsByTagNameNS( self::NS_RDF, 'Description' ) as $d ) {
			$parent = $d->parentNode;
			if ( $parent instanceof DOMElement && self::NS_RDF === $parent->namespaceURI && 'RDF' === $parent->localName ) {
				$descs[] = $d;
			}
		}

		$lists = array(
			'creator'  => array( self::NS_DC, 'creator' ),
			'keywords' => array( self::NS_DC, 'subject' ),
		);
		foreach ( $lists as $key => $prop ) {
			$found = array();
			foreach ( self::xmp_values( $descs, $prop[0], $prop[1], false ) as $v ) {
				$v = self::clean_text( $v );
				if ( '' !== $v && count( $found ) < 64 ) {
					$found[] = $v;
				}
			}
			if ( ! empty( $found ) ) {
				$out[ $key ] = $found;
			}
		}

		$single = array(
			'copyright'    => array( self::NS_DC, 'rights' ),
			'title'        => array( self::NS_DC, 'title' ),
			'description'  => array( self::NS_DC, 'description' ),
			'usage_terms'  => array( self::NS_RIGHTS, 'UsageTerms' ),
		);
		foreach ( self::plain_fields() as $key => $f ) {
			$single[ $key ] = array( $f[1], $f[2] );
		}
		foreach ( $single as $key => $prop ) {
			foreach ( self::xmp_values( $descs, $prop[0], $prop[1], true ) as $v ) {
				$v = self::clean_text( $v );
				if ( '' !== $v ) {
					$out[ $key ] = $v;
					break;
				}
			}
		}
		$urls = array(
			'web_statement'       => array( self::NS_RIGHTS, 'WebStatement' ),
			'digital_source_type' => array( self::NS_IPTC_EXT, 'DigitalSourceType' ),
		);
		foreach ( $urls as $key => $prop ) {
			foreach ( self::xmp_values( $descs, $prop[0], $prop[1], true ) as $v ) {
				$v = self::clean_url( $v );
				if ( '' !== $v ) {
					$out[ $key ] = $v;
					break;
				}
			}
		}

		$licensor = array();
		foreach ( self::xmp_nodes( $descs, self::NS_PLUS, 'Licensor' ) as $node ) {
			foreach ( self::xmp_items( $node ) as $li ) {
				$name = self::clean_text( self::xmp_field( $li, self::NS_PLUS, 'LicensorName' ) );
				$url  = self::clean_url( self::xmp_field( $li, self::NS_PLUS, 'LicensorURL' ) );
				if ( ( '' !== $name || '' !== $url ) && count( $licensor ) < 5 ) {
					$licensor[] = array(
						'name' => $name,
						'url'  => $url,
					);
				}
			}
		}
		if ( ! empty( $licensor ) ) {
			$out['licensor'] = $licensor;
		}
		return $out;
	}

	/**
	 * プロパティの要素を集める（rdf:Description の直下にあるものだけ）。
	 *
	 * @param DOMElement[] $descs rdf:Description の一覧。
	 * @param string       $ns    名前空間。
	 * @param string       $name  名前。
	 * @return DOMElement[]
	 */
	private static function xmp_nodes( array $descs, $ns, $name ) {
		$nodes = array();
		foreach ( $descs as $d ) {
			foreach ( $d->childNodes as $c ) {
				if ( $c instanceof DOMElement && $ns === $c->namespaceURI && $name === $c->localName ) {
					$nodes[] = $c;
				}
			}
		}
		return $nodes;
	}

	/**
	 * 配列の形（rdf:Seq・rdf:Bag・rdf:Alt）のプロパティから、項目（rdf:li）を集める。
	 *
	 * @param DOMElement $node プロパティの要素。
	 * @return DOMElement[]
	 */
	private static function xmp_items( DOMElement $node ) {
		$items = array();
		foreach ( $node->childNodes as $c ) {
			if ( $c instanceof DOMElement && self::NS_RDF === $c->namespaceURI && in_array( $c->localName, array( 'Seq', 'Bag', 'Alt' ), true ) ) {
				foreach ( $c->childNodes as $li ) {
					if ( $li instanceof DOMElement && self::NS_RDF === $li->namespaceURI && 'li' === $li->localName ) {
						$items[] = $li;
					}
				}
			}
		}
		return $items;
	}

	/**
	 * プロパティの値を集める。属性の形・要素の形・配列の形のどれでも読む。
	 *
	 * @param DOMElement[] $descs      rdf:Description の一覧。
	 * @param string       $ns         名前空間。
	 * @param string       $name       名前。
	 * @param bool         $prefer_def 配列（言語ごとの値）のとき、既定の言語（x-default）を先頭にするか。
	 * @return string[]
	 */
	private static function xmp_values( array $descs, $ns, $name, $prefer_def ) {
		$values = array();
		foreach ( $descs as $d ) {
			$attr = $d->getAttributeNS( $ns, $name );
			if ( '' !== $attr ) {
				$values[] = $attr;
			}
		}
		foreach ( self::xmp_nodes( $descs, $ns, $name ) as $node ) {
			$items = self::xmp_items( $node );
			if ( empty( $items ) ) {
				$text     = trim( $node->textContent );
				$values[] = ( '' !== $text ) ? $text : $node->getAttributeNS( self::NS_RDF, 'resource' );
				continue;
			}
			$found = array();
			foreach ( $items as $li ) {
				$text = trim( $li->textContent );
				if ( $prefer_def && 'x-default' === $li->getAttributeNS( self::NS_XML, 'lang' ) ) {
					array_unshift( $found, $text );
				} else {
					$found[] = $text;
				}
			}
			$values = array_merge( $values, $found );
		}
		return $values;
	}

	/**
	 * 構造の形の項目から、1 つの値を読む（属性の形・要素の形・入れ子の rdf:Description のどれでも）。
	 *
	 * @param DOMElement $li   項目。
	 * @param string     $ns   名前空間。
	 * @param string     $name 名前。
	 * @return string
	 */
	private static function xmp_field( DOMElement $li, $ns, $name ) {
		$nodes = array( $li );
		foreach ( $li->childNodes as $c ) {
			if ( $c instanceof DOMElement && self::NS_RDF === $c->namespaceURI && 'Description' === $c->localName ) {
				$nodes[] = $c;
			}
		}
		foreach ( $nodes as $node ) {
			$attr = $node->getAttributeNS( $ns, $name );
			if ( '' !== $attr ) {
				return $attr;
			}
			foreach ( $node->childNodes as $c ) {
				if ( $c instanceof DOMElement && $ns === $c->namespaceURI && $name === $c->localName ) {
					$text = trim( $c->textContent );
					return ( '' !== $text ) ? $text : $c->getAttributeNS( self::NS_RDF, 'resource' );
				}
			}
		}
		return '';
	}

	/**
	 * 元の画像に EXIF が無いときに書き足す EXIF（Artist・Copyright だけの TIFF）を作る。値が無ければ空文字。
	 *
	 * @param array $r 項目（empty_info() の鍵）。
	 * @return string
	 */
	public static function build_exif( array $r ) {
		$r = array_merge( self::empty_info(), $r );
		$artist    = ( '' !== $r['exif_artist'] ) ? $r['exif_artist'] : implode( '; ', $r['creator'] );
		$copyright = ( '' !== $r['exif_copyright'] ) ? $r['exif_copyright'] : $r['copyright'];
		$entries   = array();
		if ( '' !== $artist ) {
			$entries[0x013B] = substr( $artist, 0, self::MAX_TEXT ) . "\0";
		}
		if ( '' !== $copyright ) {
			$entries[0x8298] = substr( $copyright, 0, self::MAX_TEXT ) . "\0";
		}
		if ( empty( $entries ) ) {
			return '';
		}
		$base = 8 + 2 + 12 * count( $entries ) + 4;
		$ifd  = '';
		$data = '';
		foreach ( $entries as $tag => $val ) {
			$len  = strlen( $val );
			$ifd .= pack( 'vvV', $tag, 2, $len );
			if ( $len <= 4 ) {
				$ifd .= str_pad( $val, 4, "\0" );
			} else {
				$ifd  .= pack( 'V', $base + strlen( $data ) );
				$data .= $val;
				if ( strlen( $data ) & 1 ) {
					$data .= "\0";
				}
			}
		}
		return 'II*' . "\0" . pack( 'V', 8 ) . pack( 'v', count( $entries ) ) . $ifd . pack( 'V', 0 ) . $data;
	}

	/**
	 * 項目から、XMP の項目のかたまり（rdf:Description）を作る。値が無ければ空文字。
	 *
	 * @param array $r 項目（empty_info() の鍵）。
	 * @return string
	 */
	private static function description_block( array $r ) {
		$r   = array_merge( self::empty_info(), $r );
		$esc = static function ( $v ) {
			return htmlspecialchars( $v, ENT_QUOTES | ENT_XML1, 'UTF-8' );
		};
		$alt = static function ( $v ) use ( $esc ) {
			return '<rdf:Alt><rdf:li xml:lang="x-default">' . $esc( $v ) . '</rdf:li></rdf:Alt>';
		};
		$ns   = array();
		$body = '';
		if ( '' !== $r['title'] ) {
			$ns['dc'] = self::NS_DC;
			$body    .= '<dc:title>' . $alt( $r['title'] ) . '</dc:title>' . "\n";
		}
		if ( ! empty( $r['creator'] ) ) {
			$ns['dc'] = self::NS_DC;
			$body    .= '<dc:creator><rdf:Seq>';
			foreach ( $r['creator'] as $c ) {
				$body .= '<rdf:li>' . $esc( $c ) . '</rdf:li>';
			}
			$body .= '</rdf:Seq></dc:creator>' . "\n";
		}
		if ( '' !== $r['copyright'] ) {
			$ns['dc'] = self::NS_DC;
			$body    .= '<dc:rights>' . $alt( $r['copyright'] ) . '</dc:rights>' . "\n";
		}
		if ( '' !== $r['description'] ) {
			$ns['dc'] = self::NS_DC;
			$body    .= '<dc:description>' . $alt( $r['description'] ) . '</dc:description>' . "\n";
		}
		if ( ! empty( $r['keywords'] ) ) {
			$ns['dc'] = self::NS_DC;
			$body    .= '<dc:subject><rdf:Bag>';
			foreach ( $r['keywords'] as $c ) {
				$body .= '<rdf:li>' . $esc( $c ) . '</rdf:li>';
			}
			$body .= '</rdf:Bag></dc:subject>' . "\n";
		}
		foreach ( self::plain_fields() as $k => $f ) {
			if ( '' !== $r[ $k ] ) {
				$ns[ $f[0] ] = $f[1];
				$body       .= '<' . $f[0] . ':' . $f[2] . '>' . $esc( $r[ $k ] ) . '</' . $f[0] . ':' . $f[2] . '>' . "\n";
			}
		}
		if ( '' !== $r['web_statement'] ) {
			$ns['xmpRights'] = self::NS_RIGHTS;
			$body           .= '<xmpRights:WebStatement>' . $esc( $r['web_statement'] ) . '</xmpRights:WebStatement>' . "\n";
		}
		if ( '' !== $r['usage_terms'] ) {
			$ns['xmpRights'] = self::NS_RIGHTS;
			$body           .= '<xmpRights:UsageTerms>' . $alt( $r['usage_terms'] ) . '</xmpRights:UsageTerms>' . "\n";
		}
		if ( ! empty( $r['licensor'] ) ) {
			$ns['plus'] = self::NS_PLUS;
			$body      .= '<plus:Licensor><rdf:Seq>';
			foreach ( $r['licensor'] as $l ) {
				$body .= '<rdf:li rdf:parseType="Resource">';
				if ( '' !== $l['name'] ) {
					$body .= '<plus:LicensorName>' . $esc( $l['name'] ) . '</plus:LicensorName>';
				}
				if ( '' !== $l['url'] ) {
					$body .= '<plus:LicensorURL>' . $esc( $l['url'] ) . '</plus:LicensorURL>';
				}
				$body .= '</rdf:li>';
			}
			$body .= '</rdf:Seq></plus:Licensor>' . "\n";
		}
		if ( '' !== $r['digital_source_type'] ) {
			$ns['Iptc4xmpExt'] = self::NS_IPTC_EXT;
			$body             .= '<Iptc4xmpExt:DigitalSourceType>' . $esc( $r['digital_source_type'] ) . '</Iptc4xmpExt:DigitalSourceType>' . "\n";
		}
		if ( '' === $body ) {
			return '';
		}
		$decl = '';
		foreach ( $ns as $prefix => $uri ) {
			$decl .= ' xmlns:' . $prefix . '="' . $uri . '"';
		}
		return '<rdf:Description rdf:about=""' . $decl . '>' . "\n" . $body . '</rdf:Description>';
	}

	/**
	 * 項目から、XMP のパケットを作る。値が無ければ空文字。
	 *
	 * @param array $r 項目（empty_info() の鍵）。
	 * @return string
	 */
	public static function build_xmp( array $r ) {
		$block = self::description_block( $r );
		if ( '' === $block ) {
			return '';
		}
		return '<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>' . "\n"
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/">' . "\n"
			. '<rdf:RDF xmlns:rdf="' . self::NS_RDF . '">' . "\n"
			. $block . "\n"
			. '</rdf:RDF>' . "\n" . '</x:xmpmeta>' . "\n"
			. '<?xpacket end="w"?>';
	}

	/**
	 * WebP に EXIF・XMP のチャンクを書き足す。
	 *
	 * @param string $d      WebP のバイト列。
	 * @param string $exif   EXIF（空文字なら書かない）。
	 * @param string $xmp    XMP（空文字なら書かない）。
	 * @param int    $width  期待する幅（0 なら比べない）。
	 * @param int    $height 期待する高さ。
	 * @return string|false 書き足した WebP。想定していない構造なら false。
	 */
	public static function webp_add( $d, $exif, $xmp, $width = 0, $height = 0 ) {
		$n = strlen( $d );
		if ( $n < 20 || 'RIFF' !== substr( $d, 0, 4 ) || 'WEBP' !== substr( $d, 8, 4 ) ) {
			return false;
		}
		$riff = unpack( 'V', substr( $d, 4, 4 ) );
		$end  = (int) $riff[1] + 8;
		if ( $end < 20 || $end > $n ) {
			return false;
		}
		$chunks = array();
		$pos    = 12;
		while ( $pos + 8 <= $end ) {
			$size = unpack( 'V', substr( $d, $pos + 4, 4 ) );
			$size = (int) $size[1];
			if ( $size < 0 || $pos + 8 + $size > $end || count( $chunks ) >= 64 ) {
				return false;
			}
			$chunks[] = array( substr( $d, $pos, 4 ), (string) substr( $d, $pos + 8, $size ) );
			$pos     += 8 + $size + ( $size & 1 );
		}
		if ( $pos < $end || empty( $chunks ) ) {
			return false;
		}

		$first = $chunks[0][0];
		$p     = $chunks[0][1];
		$image = 0;
		foreach ( $chunks as $c ) {
			if ( 'ANIM' === $c[0] || 'ANMF' === $c[0] ) {
				return false; // 動く画像には書き足さない。
			}
			if ( 'VP8 ' === $c[0] || 'VP8L' === $c[0] ) {
				++$image;
			}
		}
		if ( 1 !== $image ) {
			return false;
		}
		if ( 'VP8X' === $first ) {
			if ( strlen( $p ) < 10 ) {
				return false;
			}
			$flags = ord( $p[0] );
			$w     = 1 + ( ord( $p[4] ) | ( ord( $p[5] ) << 8 ) | ( ord( $p[6] ) << 16 ) );
			$h     = 1 + ( ord( $p[7] ) | ( ord( $p[8] ) << 8 ) | ( ord( $p[9] ) << 16 ) );
			$tail  = (string) substr( $p, 1 );
			$body  = array_slice( $chunks, 1 );
		} elseif ( 'VP8 ' === $first ) {
			// キーフレームの印（0x9d 0x01 0x2a）の後ろに、幅と高さ（下位 14 ビット）がある。
			if ( strlen( $p ) < 10 || ( ord( $p[0] ) & 1 ) || "\x9D\x01\x2A" !== substr( $p, 3, 3 ) ) {
				return false;
			}
			$w     = ( ord( $p[6] ) | ( ord( $p[7] ) << 8 ) ) & 0x3FFF;
			$h     = ( ord( $p[8] ) | ( ord( $p[9] ) << 8 ) ) & 0x3FFF;
			$flags = 0;
			$tail  = null;
			$body  = $chunks;
		} elseif ( 'VP8L' === $first ) {
			// 印（0x2f）の後ろに、幅 - 1（14 ビット）・高さ - 1（14 ビット）・透明の有無（1 ビット）・版（3 ビット）。
			if ( strlen( $p ) < 5 || "\x2F" !== $p[0] ) {
				return false;
			}
			$b0 = ord( $p[1] );
			$b1 = ord( $p[2] );
			$b2 = ord( $p[3] );
			$b3 = ord( $p[4] );
			$w  = 1 + ( $b0 | ( ( $b1 & 0x3F ) << 8 ) );
			$h  = 1 + ( ( $b1 >> 6 ) | ( $b2 << 2 ) | ( ( $b3 & 0x0F ) << 10 ) );
			if ( ( $b3 >> 5 ) & 7 ) {
				return false;
			}
			$flags = ( ( $b3 >> 4 ) & 1 ) ? 0x10 : 0;
			$tail  = null;
			$body  = $chunks;
		} else {
			return false;
		}
		if ( $w < 1 || $h < 1 || ( $width && $height && ( $w !== (int) $width || $h !== (int) $height ) ) ) {
			return false;
		}

		// 0x08 は EXIF あり、0x04 は XMP あり、0x02 は動く画像。
		if ( $flags & 0x02 ) {
			return false;
		}
		$flags = ( $flags & ~0x0C ) | ( '' !== $exif ? 0x08 : 0 ) | ( '' !== $xmp ? 0x04 : 0 );
		if ( null === $tail ) {
			$tail = "\0\0\0" . substr( pack( 'V', $w - 1 ), 0, 3 ) . substr( pack( 'V', $h - 1 ), 0, 3 );
		}
		$out = self::riff_chunk( 'VP8X', chr( $flags ) . $tail );
		foreach ( $body as $c ) {
			if ( 'EXIF' === $c[0] || 'XMP ' === $c[0] || 'VP8X' === $c[0] ) {
				continue; // 前からある EXIF・XMP は、書き足す分で置き換える。
			}
			$out .= self::riff_chunk( $c[0], $c[1] );
		}
		if ( '' !== $exif ) {
			$out .= self::riff_chunk( 'EXIF', $exif );
		}
		if ( '' !== $xmp ) {
			$out .= self::riff_chunk( 'XMP ', $xmp );
		}
		return 'RIFF' . pack( 'V', 4 + strlen( $out ) ) . 'WEBP' . $out;
	}

	/**
	 * RIFF のチャンクを作る（中身が奇数バイトなら、0 を 1 バイト足す）。
	 *
	 * @param string $type 種類（4 文字）。
	 * @param string $body 中身。
	 * @return string
	 */
	private static function riff_chunk( $type, $body ) {
		return $type . pack( 'V', strlen( $body ) ) . $body . ( ( strlen( $body ) & 1 ) ? "\0" : '' );
	}

	/**
	 * 箱（ISO BMFF のボックス）の並びを読む。
	 *
	 * @param string $d     バイト列。
	 * @param int    $from  開始位置。
	 * @param int    $to    終了位置。
	 * @param bool   $loose 一番外側の並びか（大きさ 0＝ファイルの終わりまで、大きさ 1＝64 ビットの大きさ、を受け付ける）。
	 * @return array|false 箱の一覧（type・start・hl・size・zero）。壊れていれば false。
	 */
	private static function boxes( $d, $from, $to, $loose ) {
		$out = array();
		$p   = $from;
		while ( $p < $to ) {
			if ( $p + 8 > $to || count( $out ) >= 256 ) {
				return false;
			}
			$size = unpack( 'N', substr( $d, $p, 4 ) );
			$size = (int) $size[1];
			$hl   = 8;
			$zero = false;
			if ( 1 === $size ) {
				if ( ! $loose || $p + 16 > $to ) {
					return false;
				}
				$big = unpack( 'Nhi/Nlo', substr( $d, $p + 8, 8 ) );
				if ( 0 !== (int) $big['hi'] || (int) $big['lo'] < 0 ) {
					return false;
				}
				$size = (int) $big['lo'];
				$hl   = 16;
			} elseif ( 0 === $size ) {
				if ( ! $loose ) {
					return false;
				}
				$size = $to - $p;
				$zero = true;
			}
			if ( $size < $hl || $p + $size > $to ) {
				return false;
			}
			$out[] = array(
				'type'  => substr( $d, $p + 4, 4 ),
				'start' => $p,
				'hl'    => $hl,
				'size'  => $size,
				'zero'  => $zero,
			);
			$p    += $size;
		}
		return $out;
	}

	/**
	 * 符号なしの整数を読む（0・4・8 バイト。8 バイトは、上位 4 バイトが 0 のものだけ）。
	 *
	 * @param string $b     バイト列。
	 * @param int    $p     位置。
	 * @param int    $bytes バイト数。
	 * @return int|false
	 */
	private static function uint( $b, $p, $bytes ) {
		if ( 0 === $bytes ) {
			return 0;
		}
		if ( $p + $bytes > strlen( $b ) ) {
			return false;
		}
		if ( 8 === $bytes ) {
			$hi = unpack( 'N', substr( $b, $p, 4 ) );
			if ( 0 !== (int) $hi[1] ) {
				return false;
			}
			$p += 4;
		}
		$v = unpack( 'N', substr( $b, $p, 4 ) );
		$v = (int) $v[1];
		return ( $v < 0 ) ? false : $v;
	}

	/**
	 * 符号なしの整数を書く（4・8 バイト）。
	 *
	 * @param int $v     値（0〜0xFFFFFFFF）。
	 * @param int $bytes バイト数。
	 * @return string|false
	 */
	private static function uint_bytes( $v, $bytes ) {
		if ( $v < 0 || $v > 0xFFFFFFFF ) {
			return false;
		}
		if ( 4 === $bytes ) {
			return pack( 'N', $v );
		}
		if ( 8 === $bytes ) {
			return pack( 'NN', 0, $v );
		}
		return false;
	}

	/**
	 * 箱を作る。
	 *
	 * @param string $type 種類（4 文字）。
	 * @param string $body 中身。
	 * @return string
	 */
	private static function box( $type, $body ) {
		return pack( 'N', 8 + strlen( $body ) ) . $type . $body;
	}

	/**
	 * AVIF の構造を読む（アイテムの一覧と、データの場所）。
	 *
	 * @param string $d AVIF のバイト列。
	 * @return array|false 想定していない構造なら false。
	 */
	private static function avif_parse( $d ) {
		$n   = strlen( $d );
		$top = self::boxes( $d, 0, $n, true );
		if ( false === $top || empty( $top ) || 'ftyp' !== $top[0]['type'] ) {
			return false;
		}
		$meta = null;
		foreach ( $top as $b ) {
			if ( 'moov' === $b['type'] ) {
				return false; // 動く画像には書き足さない。
			}
			if ( 'meta' === $b['type'] ) {
				if ( null !== $meta ) {
					return false;
				}
				$meta = $b;
			}
		}
		if ( null === $meta || 8 !== $meta['hl'] || $meta['zero'] || $meta['size'] < 12 ) {
			return false;
		}
		$ms = $meta['start'];
		$me = $ms + $meta['size'];
		if ( "\0\0\0\0" !== substr( $d, $ms + 8, 4 ) ) {
			return false;
		}
		$kids = self::boxes( $d, $ms + 12, $me, false );
		if ( false === $kids ) {
			return false;
		}
		$idx = array();
		foreach ( $kids as $i => $k ) {
			if ( in_array( $k['type'], array( 'iloc', 'iinf', 'iref', 'pitm' ), true ) ) {
				if ( isset( $idx[ $k['type'] ] ) ) {
					return false;
				}
				$idx[ $k['type'] ] = $i;
			}
		}
		if ( ! isset( $idx['iloc'], $idx['iinf'], $idx['pitm'] ) ) {
			return false;
		}

		// 主となるアイテムの番号。
		$k = $kids[ $idx['pitm'] ];
		$b = substr( $d, $k['start'] + 8, $k['size'] - 8 );
		if ( strlen( $b ) < 6 ) {
			return false;
		}
		$pv = ord( $b[0] );
		if ( 0 === $pv ) {
			$primary = unpack( 'n', substr( $b, 4, 2 ) );
		} elseif ( 1 === $pv && strlen( $b ) >= 8 ) {
			$primary = unpack( 'N', substr( $b, 4, 4 ) );
		} else {
			return false;
		}
		$primary = (int) $primary[1];
		if ( $primary < 1 ) {
			return false;
		}

		// アイテムの一覧（番号と種類）。
		$k = $kids[ $idx['iinf'] ];
		$b = substr( $d, $k['start'] + 8, $k['size'] - 8 );
		if ( strlen( $b ) < 6 ) {
			return false;
		}
		$iv = ord( $b[0] );
		if ( 0 === $iv ) {
			$icount = unpack( 'n', substr( $b, 4, 2 ) );
			$ihead  = 6;
		} elseif ( 1 === $iv && strlen( $b ) >= 8 ) {
			$icount = unpack( 'N', substr( $b, 4, 4 ) );
			$ihead  = 8;
		} else {
			return false;
		}
		$icount = (int) $icount[1];
		$infes  = self::boxes( $d, $k['start'] + 8 + $ihead, $k['start'] + $k['size'], false );
		if ( false === $infes || count( $infes ) !== $icount ) {
			return false;
		}
		$types = array();
		foreach ( $infes as $e ) {
			$eb = substr( $d, $e['start'] + 8, $e['size'] - 8 );
			if ( 'infe' !== $e['type'] || strlen( $eb ) < 12 ) {
				return false;
			}
			$ev = ord( $eb[0] );
			if ( 2 === $ev ) {
				$id   = unpack( 'n', substr( $eb, 4, 2 ) );
				$type = substr( $eb, 8, 4 );
			} elseif ( 3 === $ev && strlen( $eb ) >= 14 ) {
				$id   = unpack( 'N', substr( $eb, 4, 4 ) );
				$type = substr( $eb, 10, 4 );
			} else {
				return false;
			}
			$id = (int) $id[1];
			if ( $id < 1 || isset( $types[ $id ] ) ) {
				return false;
			}
			$types[ $id ] = $type;
		}
		if ( ! isset( $types[ $primary ] ) ) {
			return false;
		}

		// データの場所。
		$k = $kids[ $idx['iloc'] ];
		$b = substr( $d, $k['start'] + 8, $k['size'] - 8 );
		if ( strlen( $b ) < 8 ) {
			return false;
		}
		$lv = ord( $b[0] );
		if ( $lv > 2 ) {
			return false;
		}
		$os = ord( $b[4] ) >> 4;
		$ls = ord( $b[4] ) & 15;
		$bs = ord( $b[5] ) >> 4;
		$is = ( $lv > 0 ) ? ( ord( $b[5] ) & 15 ) : 0;
		foreach ( array( $os, $ls, $bs, $is ) as $s ) {
			if ( ! in_array( $s, array( 0, 4, 8 ), true ) ) {
				return false;
			}
		}
		$idw = ( 2 === $lv ) ? 4 : 2;
		$p   = 6;
		$cnt = unpack( 2 === $idw ? 'n' : 'N', substr( $b, $p, $idw ) );
		$cnt = (int) $cnt[1];
		$p  += $idw;
		$bl  = strlen( $b );
		if ( $cnt < 0 || $cnt > 4096 ) {
			return false;
		}
		$items = array();
		for ( $i = 0; $i < $cnt; $i++ ) {
			$need = $idw + ( $lv > 0 ? 2 : 0 ) + 2 + $bs + 2;
			if ( $p + $need > $bl ) {
				return false;
			}
			$id = unpack( 2 === $idw ? 'n' : 'N', substr( $b, $p, $idw ) );
			$id = (int) $id[1];
			$p += $idw;
			$cm = 0;
			if ( $lv > 0 ) {
				$cm = ord( $b[ $p + 1 ] ) & 15;
				$p += 2;
			}
			$dri = unpack( 'n', substr( $b, $p, 2 ) );
			$dri = (int) $dri[1];
			$p  += 2;
			$pb  = $p;
			$base = self::uint( $b, $p, $bs );
			$p  += $bs;
			$ec  = unpack( 'n', substr( $b, $p, 2 ) );
			$ec  = (int) $ec[1];
			$p  += 2;
			if ( false === $base || $ec > 64 || $p + $ec * ( $is + $os + $ls ) > $bl || isset( $items[ $id ] ) ) {
				return false;
			}
			$extents = array();
			for ( $j = 0; $j < $ec; $j++ ) {
				$p  += $is;
				$po  = $p;
				$off = self::uint( $b, $p, $os );
				$p  += $os;
				$len = self::uint( $b, $p, $ls );
				$p  += $ls;
				if ( false === $off || false === $len ) {
					return false;
				}
				$extents[] = array(
					'po'  => $po,
					'off' => $off,
					'len' => $len,
				);
			}
			$items[ $id ] = array(
				'cm'      => $cm,
				'dri'     => $dri,
				'pb'      => $pb,
				'base'    => $base,
				'extents' => $extents,
			);
		}
		if ( $p !== $bl ) {
			return false;
		}

		return array(
			'top'     => $top,
			'meta'    => $meta,
			'kids'    => $kids,
			'idx'     => $idx,
			'primary' => $primary,
			'types'   => $types,
			'iinf_v'  => $iv,
			'iloc'    => array(
				'v'     => $lv,
				'os'    => $os,
				'ls'    => $ls,
				'bs'    => $bs,
				'is'    => $is,
				'idw'   => $idw,
				'count' => $cnt,
				'body'  => $b,
				'items' => $items,
			),
		);
	}

	/**
	 * AVIF に、EXIF・XMP のアイテムを書き足す。
	 *
	 * アイテムの一覧（iinf）・データの場所（iloc）・関連付け（iref の cdsc）に 1 件ずつ足し、データはファイルの終わりに新しい mdat として置く。
	 * 一覧が大きくなる分、後ろにある画像データの位置がずれるので、その位置の記録も直す。
	 * 書き足した結果を読み直し、もとのデータが 1 バイトも変わっていないことを確かめてから返す。
	 *
	 * @param string $d    AVIF のバイト列。
	 * @param string $exif EXIF（空文字なら書かない）。
	 * @param string $xmp  XMP（空文字なら書かない）。
	 * @return string|false 書き足した AVIF。想定していない構造なら false。
	 */
	public static function avif_add( $d, $exif, $xmp ) {
		$a = self::avif_parse( $d );
		if ( false === $a ) {
			return false;
		}
		$n = strlen( $d );
		foreach ( $a['types'] as $type ) {
			if ( 'Exif' === $type || 'mime' === $type ) {
				return false; // すでにメタデータのアイテムがあるファイルには、手を付けない。
			}
		}
		$loc = $a['iloc'];
		if ( ! in_array( $loc['os'], array( 4, 8 ), true ) || ! in_array( $loc['ls'], array( 4, 8 ), true ) ) {
			return false;
		}

		// 書き足すアイテム。EXIF のデータの先頭 4 バイトは、TIFF ヘッダーまでの距離（ここでは 0）。
		$add = array();
		if ( '' !== $exif ) {
			$add[] = array( 'Exif', 'Exif' . "\0", "\0\0\0\0" . $exif );
		}
		if ( '' !== $xmp ) {
			$add[] = array( 'mime', 'XMP' . "\0" . 'application/rdf+xml' . "\0", $xmp );
		}
		if ( empty( $add ) ) {
			return false;
		}
		$max_id = max( array_merge( array_keys( $a['types'] ), array_keys( $loc['items'] ) ) );
		if ( $max_id + count( $add ) > 0xFFFF || $a['primary'] > 0xFFFF || $loc['count'] + count( $add ) > 0xFFFF ) {
			return false;
		}

		$kids = $a['kids'];
		$ms   = $a['meta']['start'];
		$me   = $ms + $a['meta']['size'];

		// 関連付け（iref）。無ければ新しく作る。
		$iref_new = '';
		$iref_v   = 0;
		if ( isset( $a['idx']['iref'] ) ) {
			$k  = $kids[ $a['idx']['iref'] ];
			$rb = substr( $d, $k['start'] + 8, $k['size'] - 8 );
			if ( strlen( $rb ) < 4 || ord( $rb[0] ) > 1 ) {
				return false;
			}
			$iref_v   = ord( $rb[0] );
			$iref_new = $rb;
		} else {
			$iref_new = "\0\0\0\0";
		}
		$ref_id = ( 1 === $iref_v ) ? 'N' : 'n';

		// 一覧（iinf）と関連付け（iref）に足す分。
		$infe_add = '';
		$next     = $max_id;
		$ids      = array();
		foreach ( $add as $item ) {
			++$next;
			$ids[]     = $next;
			$infe_add .= self::box( 'infe', "\x02\0\0\0" . pack( 'n', $next ) . "\0\0" . $item[0] . $item[1] );
			$iref_new .= self::box( 'cdsc', pack( $ref_id, $next ) . pack( 'n', 1 ) . pack( $ref_id, $a['primary'] ) );
		}
		$k        = $kids[ $a['idx']['iinf'] ];
		$ib       = substr( $d, $k['start'] + 8, $k['size'] - 8 );
		$old_cnt  = count( $a['types'] );
		$new_cnt  = $old_cnt + count( $add );
		if ( 0 === $a['iinf_v'] ) {
			if ( $new_cnt > 0xFFFF ) {
				return false;
			}
			$ib = substr_replace( $ib, pack( 'n', $new_cnt ), 4, 2 );
		} else {
			$ib = substr_replace( $ib, pack( 'N', $new_cnt ), 4, 4 );
		}
		$iinf_new = $ib . $infe_add;

		// データの場所（iloc）に足す分の大きさ。位置の値は、全体の大きさが決まってから入れる。
		$entry_len = $loc['idw'] + ( $loc['v'] > 0 ? 2 : 0 ) + 2 + $loc['bs'] + 2 + $loc['is'] + $loc['os'] + $loc['ls'];
		$grow      = strlen( $infe_add ) + ( strlen( $iref_new ) - ( isset( $a['idx']['iref'] ) ? $kids[ $a['idx']['iref'] ]['size'] - 8 : -8 ) ) + $entry_len * count( $add );

		// もとのアイテムの位置を直す（一覧より後ろにあるデータは、一覧が大きくなった分だけ後ろへずれる）。
		$lb = $loc['body'];
		foreach ( $loc['items'] as $item ) {
			if ( 1 === $item['cm'] ) {
				continue; // 一覧の中（idat）に置かれたデータ。一覧の中での位置は変わらない。
			}
			if ( 0 !== $item['cm'] || 0 !== $item['dri'] ) {
				return false;
			}
			if ( $loc['bs'] > 0 && $item['base'] >= $me ) {
				$bytes = self::uint_bytes( $item['base'] + $grow, $loc['bs'] );
				if ( false === $bytes ) {
					return false;
				}
				$lb = substr_replace( $lb, $bytes, $item['pb'], $loc['bs'] );
				foreach ( $item['extents'] as $x ) {
					if ( $item['base'] + $x['off'] + $x['len'] > $n ) {
						return false;
					}
				}
				continue;
			}
			foreach ( $item['extents'] as $x ) {
				$abs = $item['base'] + $x['off'];
				if ( $abs + $x['len'] > $n ) {
					return false;
				}
				if ( 0 === $x['len'] || $abs + $x['len'] <= $ms ) {
					continue; // 一覧より前にあるデータは、ずれない。
				}
				if ( $abs < $me ) {
					return false; // 一覧に重なる位置を指している。
				}
				$bytes = self::uint_bytes( $x['off'] + $grow, $loc['os'] );
				if ( false === $bytes ) {
					return false;
				}
				$lb = substr_replace( $lb, $bytes, $x['po'], $loc['os'] );
			}
		}

		// 足したデータは、ファイルの終わりに新しい mdat として置く。
		$mdat     = '';
		$data_pos = $n + $grow + 8;
		foreach ( $add as $i => $item ) {
			$off = self::uint_bytes( $data_pos + strlen( $mdat ), $loc['os'] );
			$len = self::uint_bytes( strlen( $item[2] ), $loc['ls'] );
			if ( false === $off || false === $len ) {
				return false;
			}
			$lb .= ( 2 === $loc['idw'] ? pack( 'n', $ids[ $i ] ) : pack( 'N', $ids[ $i ] ) )
				. ( $loc['v'] > 0 ? "\0\0" : '' )
				. "\0\0"
				. str_repeat( "\0", $loc['bs'] )
				. pack( 'n', 1 )
				. str_repeat( "\0", $loc['is'] )
				. $off . $len;
			$mdat .= $item[2];
		}
		$new_items = $loc['count'] + count( $add );
		$lb        = substr_replace( $lb, ( 2 === $loc['idw'] ) ? pack( 'n', $new_items ) : pack( 'N', $new_items ), 6, $loc['idw'] );

		// 一覧（meta）を組み直す。
		$inner = '';
		foreach ( $kids as $i => $k ) {
			if ( $i === $a['idx']['iloc'] ) {
				$inner .= self::box( 'iloc', $lb );
			} elseif ( $i === $a['idx']['iinf'] ) {
				$inner .= self::box( 'iinf', $iinf_new );
			} elseif ( isset( $a['idx']['iref'] ) && $i === $a['idx']['iref'] ) {
				$inner .= self::box( 'iref', $iref_new );
			} else {
				$inner .= substr( $d, $k['start'], $k['size'] );
			}
		}
		if ( ! isset( $a['idx']['iref'] ) ) {
			$inner .= self::box( 'iref', $iref_new );
		}
		$meta_new = self::box( 'meta', "\0\0\0\0" . $inner );
		if ( strlen( $meta_new ) !== $a['meta']['size'] + $grow ) {
			return false;
		}

		// 「ファイルの終わりまで」と書かれた箱（大きさ 0）は、後ろに mdat を足せるよう、実際の大きさに書き直す。
		$tail = substr( $d, $me );
		foreach ( $a['top'] as $b ) {
			if ( $b['zero'] ) {
				$size = self::uint_bytes( $b['size'], 4 );
				if ( false === $size || $b['start'] < $me ) {
					return false;
				}
				$tail = substr_replace( $tail, $size, $b['start'] - $me, 4 );
			}
		}
		$out = substr( $d, 0, $ms ) . $meta_new . $tail . self::box( 'mdat', $mdat );

		// 読み直して確かめる。もとのアイテムのデータが同じで、足したアイテムが正しい位置にあること。
		$c = self::avif_parse( $out );
		if ( false === $c || $c['primary'] !== $a['primary'] || count( $c['iloc']['items'] ) !== $new_items || count( $c['types'] ) !== $new_cnt ) {
			return false;
		}
		foreach ( $loc['items'] as $id => $item ) {
			if ( ! isset( $c['iloc']['items'][ $id ] ) ) {
				return false;
			}
			$new = $c['iloc']['items'][ $id ];
			if ( $new['cm'] !== $item['cm'] || count( $new['extents'] ) !== count( $item['extents'] ) ) {
				return false;
			}
			if ( 0 !== $item['cm'] ) {
				continue;
			}
			foreach ( $item['extents'] as $j => $x ) {
				$y = $new['extents'][ $j ];
				if ( $y['len'] !== $x['len'] || substr( $out, $new['base'] + $y['off'], $y['len'] ) !== substr( $d, $item['base'] + $x['off'], $x['len'] ) ) {
					return false;
				}
			}
		}
		if ( array_diff_key( $a['types'], $c['types'] ) || array_diff_assoc( $a['types'], $c['types'] ) ) {
			return false; // もとのアイテムの番号と種類が、そのまま残っていること。
		}
		foreach ( $add as $i => $item ) {
			$id = $ids[ $i ];
			if ( ! isset( $c['iloc']['items'][ $id ], $c['types'][ $id ] ) || $c['types'][ $id ] !== $item[0] || 1 !== count( $c['iloc']['items'][ $id ]['extents'] ) ) {
				return false;
			}
			$y = $c['iloc']['items'][ $id ]['extents'][0];
			if ( substr( $out, $y['off'], $y['len'] ) !== $item[2] ) {
				return false;
			}
		}
		return $out;
	}
}

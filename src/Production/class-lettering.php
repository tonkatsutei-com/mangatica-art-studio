<?php
/**
 * 吹き出し・セリフの独立管理と描画（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * セリフを画像と独立に保持し（EXT-A03）、合成時に吹き出しへ描画する。
 *
 * - セリフはネーム（`storyboard.panels[].dialogue`）からパネル番号ごとに独立して保持する。
 * - 方向は縦書き（日本語・既定）／横書きを選べる。
 * - 吹き出しの位置・大きさは視覚的編集の上書き（`overrides['lettering'][panel_no]`・コマ基準の正規化座標）で変更できる。
 * - 描画には TrueType/OpenType フォントが必要。フォントは同梱せず、フィルタ
 *   `mangatica_art_studio_font_path` で絶対パスを指定したときだけ描画する（フォントの利用許諾は利用者が確認する）。
 * - フォント未設定の場合は吹き出しを描かず `font_missing` を返す（セリフは Core どおり投稿本文に残る）。
 */
final class Lettering {

	/**
	 * 文字方向。
	 */
	public const DIRECTION_VERTICAL   = 'vertical';
	public const DIRECTION_HORIZONTAL = 'horizontal';

	/**
	 * 描画結果の状態。
	 */
	public const STATUS_APPLIED      = 'applied';
	public const STATUS_NO_TEXT      = 'no_text';
	public const STATUS_FONT_MISSING = 'font_missing';
	public const STATUS_FONT_FAILED  = 'font_failed';

	/**
	 * 1 コマあたりのセリフ最大長。
	 */
	public const MAX_TEXT_LENGTH = 200;

	/**
	 * ネームのセリフから独立した文字データを組み立てる。
	 *
	 * @param array $storyboardPanels ネームのコマ配列（0 始まり・順番どおり）。
	 * @param array $options          オプション（language / text_direction）。
	 * @return array{direction:string,panels:array<string,array>}
	 */
	public static function build( array $storyboardPanels, array $options = array() ): array {
		$language  = isset( $options['language'] ) ? strtolower( (string) $options['language'] ) : 'ja';
		$direction = isset( $options['text_direction'] ) ? strtolower( (string) $options['text_direction'] ) : '';
		if ( ! in_array( $direction, array( self::DIRECTION_VERTICAL, self::DIRECTION_HORIZONTAL ), true ) ) {
			$direction = 0 === strpos( $language, 'ja' ) ? self::DIRECTION_VERTICAL : self::DIRECTION_HORIZONTAL;
		}

		$panels = array();
		$index  = 0;
		foreach ( $storyboardPanels as $panel ) {
			++$index;
			$raw  = is_array( $panel ) && isset( $panel['dialogue'] ) ? (string) $panel['dialogue'] : '';
			$text = trim( mb_substr( sanitize_textarea_field( $raw ), 0, self::MAX_TEXT_LENGTH ) );
			$panels[ (string) $index ] = array(
				'panel_no'  => $index,
				'text'      => $text,
				'direction' => $direction,
				'bubble'    => 'speech',
				'has_text'  => '' !== $text,
			);
		}
		return array(
			'direction' => $direction,
			'panels'    => $panels,
		);
	}

	/**
	 * 設定されたフォントの絶対パスを返す（未設定・利用不可なら空文字）。
	 *
	 * @return string
	 */
	public static function fontPath(): string {
		$path = (string) apply_filters( 'mangatica_art_studio_font_path', '' );
		$path = trim( $path );
		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'ttf', 'otf' ), true ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * フォントサイズ（px）を返す。
	 *
	 * @return int
	 */
	public static function fontSize(): int {
		$size = (int) apply_filters( 'mangatica_art_studio_font_size', 16 );
		return max( 8, min( 64, $size ) );
	}

	/**
	 * ページ画像（GD）に吹き出しとセリフを描画する。
	 *
	 * @param \GdImage $image     ページ画像。
	 * @param array    $page      ページ配置（page_no / panel_numbers / reading / layout）。
	 * @param array    $lettering build() の結果。
	 * @param array    $rects     コマ番号 => ピクセル矩形（x / y / w / h）。
	 * @param array    $overrides 視覚的編集の上書き（`lettering` に吹き出しの箱）。
	 * @return array{applied:bool,status:string,bubbles:int,texts:int,direction:string}
	 */
	public static function apply( $image, array $page, array $lettering, array $rects, array $overrides = array() ): array {
		$direction = isset( $lettering['direction'] ) ? (string) $lettering['direction'] : self::DIRECTION_VERTICAL;
		$entries   = isset( $lettering['panels'] ) && is_array( $lettering['panels'] ) ? $lettering['panels'] : array();
		$items     = isset( $page['panel_numbers'] ) && is_array( $page['panel_numbers'] ) ? array_map( 'intval', $page['panel_numbers'] ) : array();

		$texts = 0;
		foreach ( $items as $panelNo ) {
			$entry = $entries[ (string) $panelNo ] ?? $entries[ $panelNo ] ?? null;
			if ( is_array( $entry ) && '' !== trim( (string) ( $entry['text'] ?? '' ) ) ) {
				++$texts;
			}
		}
		$base = array(
			'applied'   => false,
			'status'    => self::STATUS_NO_TEXT,
			'bubbles'   => 0,
			'texts'     => $texts,
			'direction' => $direction,
		);
		if ( 0 === $texts ) {
			return $base;
		}
		$font = self::fontPath();
		if ( '' === $font ) {
			$base['status'] = self::STATUS_FONT_MISSING;
			return $base;
		}
		if ( ! function_exists( 'imagettftext' ) || ! function_exists( 'imagettfbbox' ) ) {
			$base['status'] = self::STATUS_FONT_FAILED;
			return $base;
		}

		$size    = self::fontSize();
		$black   = imagecolorallocate( $image, 0, 0, 0 );
		$white   = imagecolorallocate( $image, 255, 255, 255 );
		$bubbles = self::bubbleRects( $page, $lettering, $rects, $overrides );
		$drawn   = 0;
		$failed  = false;

		foreach ( $items as $panelNo ) {
			$entry = $entries[ (string) $panelNo ] ?? $entries[ $panelNo ] ?? null;
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$text = trim( (string) ( $entry['text'] ?? '' ) );
			if ( '' === $text || ! isset( $bubbles[ $panelNo ] ) ) {
				continue;
			}
			$bubble = $bubbles[ $panelNo ];
			$cx     = (int) round( $bubble['x'] + ( $bubble['w'] / 2 ) );
			$cy     = (int) round( $bubble['y'] + ( $bubble['h'] / 2 ) );
			imagefilledellipse( $image, $cx, $cy, (int) $bubble['w'], (int) $bubble['h'], $white );
			if ( function_exists( 'imagesetthickness' ) ) {
				imagesetthickness( $image, 2 );
			}
			imageellipse( $image, $cx, $cy, (int) $bubble['w'], (int) $bubble['h'], $black );
			if ( function_exists( 'imagesetthickness' ) ) {
				imagesetthickness( $image, 1 );
			}
			$pad    = max( 4, (int) round( min( $bubble['w'], $bubble['h'] ) * 0.13 ) );
			$inner  = array(
				'x' => (int) round( $bubble['x'] + $pad ),
				'y' => (int) round( $bubble['y'] + $pad ),
				'w' => max( 8, (int) round( $bubble['w'] - ( 2 * $pad ) ) ),
				'h' => max( 8, (int) round( $bubble['h'] - ( 2 * $pad ) ) ),
			);
			$itemDir = isset( $entry['direction'] ) && in_array( $entry['direction'], array( self::DIRECTION_VERTICAL, self::DIRECTION_HORIZONTAL ), true ) ? (string) $entry['direction'] : $direction;
			if ( ! self::drawText( $image, $font, $size, $text, $inner, $itemDir, $black ) ) {
				$failed = true;
				continue;
			}
			++$drawn;
		}

		$base['bubbles'] = $drawn;
		if ( $failed ) {
			$base['status'] = self::STATUS_FONT_FAILED;
			return $base;
		}
		if ( $drawn > 0 ) {
			$base['applied'] = true;
			$base['status']  = self::STATUS_APPLIED;
		}
		return $base;
	}

	/**
	 * ページ内のセリフ付きコマの吹き出し矩形（ピクセル）を求める。
	 *
	 * 上書き（`overrides['lettering'][panel_no]`）があればその箱（コマ基準の正規化座標）を使い、
	 * なければ既定の位置（bubbleRect）を使う。
	 *
	 * @param array $page      ページ配置（reading / panel_numbers）。
	 * @param array $lettering build() の結果。
	 * @param array $rects     コマ番号 => ピクセル矩形。
	 * @param array $overrides 視覚的編集の上書き。
	 * @return array<int, array{x:float,y:float,w:float,h:float}> コマ番号キー。
	 */
	public static function bubbleRects( array $page, array $lettering, array $rects, array $overrides = array() ): array {
		$entries = isset( $lettering['panels'] ) && is_array( $lettering['panels'] ) ? $lettering['panels'] : array();
		$boxes   = isset( $overrides['lettering'] ) && is_array( $overrides['lettering'] ) ? $overrides['lettering'] : array();
		$items   = isset( $page['panel_numbers'] ) && is_array( $page['panel_numbers'] ) ? array_map( 'intval', $page['panel_numbers'] ) : array();
		$reading = isset( $page['reading'] ) ? (string) $page['reading'] : 'rtl';

		$list = array();
		foreach ( $items as $panelNo ) {
			$entry = $entries[ (string) $panelNo ] ?? $entries[ $panelNo ] ?? null;
			if ( ! is_array( $entry ) || '' === trim( (string) ( $entry['text'] ?? '' ) ) || ! isset( $rects[ $panelNo ] ) ) {
				continue;
			}
			$box              = $boxes[ (string) $panelNo ] ?? $boxes[ $panelNo ] ?? null;
			$list[ $panelNo ] = self::effectiveBubbleRect( $rects[ $panelNo ], $reading, is_array( $box ) ? $box : null );
		}
		return $list;
	}

	/**
	 * コマの吹き出し矩形（ピクセル）を返す（上書きがあればその箱、なければ既定の位置）。
	 *
	 * @param array      $panelRect コマのピクセル矩形。
	 * @param string     $reading   読み順。
	 * @param array|null $box       吹き出しの箱（コマ基準の正規化座標 x / y / w / h）。
	 * @return array{x:float,y:float,w:float,h:float}
	 */
	public static function effectiveBubbleRect( array $panelRect, string $reading, $box = null ): array {
		if ( is_array( $box ) && isset( $box['x'], $box['y'], $box['w'], $box['h'] ) ) {
			$numeric = true;
			foreach ( array( 'x', 'y', 'w', 'h' ) as $key ) {
				if ( ! is_numeric( $box[ $key ] ) ) {
					$numeric = false;
				}
			}
			if ( $numeric ) {
				return self::boxToPixel( $panelRect, $box );
			}
		}
		return self::bubbleRect( $panelRect, $reading );
	}

	/**
	 * コマ基準の正規化座標（x / y / w / h）をピクセル矩形へ変換する（コマの外へはみ出さない）。
	 *
	 * @param array $rect コマのピクセル矩形。
	 * @param array $box  正規化座標（0〜1）。
	 * @return array{x:float,y:float,w:float,h:float}
	 */
	public static function boxToPixel( array $rect, array $box ): array {
		$rx = (float) $rect['x'];
		$ry = (float) $rect['y'];
		$rw = max( 1.0, (float) $rect['w'] );
		$rh = max( 1.0, (float) $rect['h'] );
		$bx = $rx + ( (float) $box['x'] * $rw );
		$by = $ry + ( (float) $box['y'] * $rh );
		$bw = max( 8.0, min( $rw, (float) $box['w'] * $rw ) );
		$bh = max( 8.0, min( $rh, (float) $box['h'] * $rh ) );
		$bx = max( $rx, min( $bx, $rx + $rw - $bw ) );
		$by = max( $ry, min( $by, $ry + $rh - $bh ) );
		return array(
			'x' => $bx,
			'y' => $by,
			'w' => $bw,
			'h' => $bh,
		);
	}

	/**
	 * ピクセル矩形をコマ基準の正規化座標（0〜1・4 桁）へ変換する（編集画面の入力値用）。
	 *
	 * @param array $rect  コマのピクセル矩形。
	 * @param array $pixel 吹き出しのピクセル矩形。
	 * @return array{x:float,y:float,w:float,h:float}
	 */
	public static function pixelToBox( array $rect, array $pixel ): array {
		$rx = (float) $rect['x'];
		$ry = (float) $rect['y'];
		$rw = max( 1.0, (float) $rect['w'] );
		$rh = max( 1.0, (float) $rect['h'] );
		$bx = ( (float) ( $pixel['x'] ?? $rx ) - $rx ) / $rw;
		$by = ( (float) ( $pixel['y'] ?? $ry ) - $ry ) / $rh;
		$bw = (float) ( $pixel['w'] ?? $rw ) / $rw;
		$bh = (float) ( $pixel['h'] ?? $rh ) / $rh;
		return array(
			'x' => round( max( 0.0, min( 1.0, $bx ) ), 4 ),
			'y' => round( max( 0.0, min( 1.0, $by ) ), 4 ),
			'w' => round( max( 0.0, min( 1.0, $bw ) ), 4 ),
			'h' => round( max( 0.0, min( 1.0, $bh ) ), 4 ),
		);
	}

	/**
	 * コマ矩形から吹き出しの既定の矩形を求める（上寄り・右開きは右、それ以外は左）。
	 *
	 * @param array  $rect    コマのピクセル矩形。
	 * @param string $reading 読み順。
	 * @return array{x:float,y:float,w:float,h:float}
	 */
	private static function bubbleRect( array $rect, string $reading ): array {
		$x    = (float) $rect['x'];
		$y    = (float) $rect['y'];
		$w    = (float) $rect['w'];
		$h    = (float) $rect['h'];
		$pad  = max( 4.0, min( $w, $h ) * 0.05 );
		$bw   = max( 48.0, min( $w - ( 2 * $pad ), $w * 0.58 ) );
		$bh   = max( 32.0, min( $h - ( 2 * $pad ), $h * 0.38 ) );
		$bx   = ( 'rtl' === $reading ) ? ( $x + $w - $bw - $pad ) : ( $x + $pad );
		$by   = $y + $pad;
		$bx   = max( $x + $pad, min( $bx, $x + $w - $bw - $pad ) );
		$by   = max( $y + $pad, min( $by, $y + $h - $bh - $pad ) );
		return array(
			'x' => $bx,
			'y' => $by,
			'w' => $bw,
			'h' => $bh,
		);
	}

	/**
	 * 内側の矩形へ文字を描画する（縦書き／横書き）。
	 *
	 * @param \GdImage $image     画像。
	 * @param string   $font      フォントパス。
	 * @param int      $size      フォントサイズ。
	 * @param string   $text      テキスト。
	 * @param array    $inner     描画領域（x / y / w / h）。
	 * @param string   $direction vertical / horizontal。
	 * @param int      $color     文字色。
	 * @return bool 描画できたか（フォント不正なら false）。
	 */
	private static function drawText( $image, string $font, int $size, string $text, array $inner, string $direction, int $color ): bool {
		$chars = mb_str_split( $text, 1, 'UTF-8' );
		if ( empty( $chars ) ) {
			return true;
		}
		if ( self::DIRECTION_VERTICAL === $direction ) {
			return self::drawVertical( $image, $font, $size, $chars, $inner, $color );
		}
		return self::drawHorizontal( $image, $font, $size, $chars, $inner, $color );
	}

	/**
	 * 横書きで描画する（文字幅で折り返す）。
	 *
	 * @param \GdImage $image 画像。
	 * @param string   $font  フォントパス。
	 * @param int      $size  フォントサイズ。
	 * @param string[] $chars 文字配列。
	 * @param array    $inner 描画領域。
	 * @param int      $color 文字色。
	 * @return bool
	 */
	private static function drawHorizontal( $image, string $font, int $size, array $chars, array $inner, int $color ): bool {
		$lineHeight = max( 1, (int) ceil( $size * 1.35 ) );
		$maxLines   = max( 1, (int) floor( $inner['h'] / $lineHeight ) );
		$lines      = array();
		$current    = '';
		$currentW   = 0.0;

		foreach ( $chars as $char ) {
			if ( "\n" === $char ) {
				$lines[] = $current;
				$current = '';
				$currentW = 0.0;
				continue;
			}
			$bbox = @imagettfbbox( $size, 0, $font, $char ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは戻り値 false で判定する。
			if ( false === $bbox ) {
				return false;
			}
			$charW = (float) max( 1, abs( $bbox[2] - $bbox[0] ) );
			if ( '' !== $current && ( $currentW + $charW ) > $inner['w'] ) {
				$lines[] = $current;
				if ( count( $lines ) >= $maxLines ) {
					$current = '';
					break;
				}
				$current  = '';
				$currentW = 0.0;
			}
			$current  .= $char;
			$currentW += $charW;
		}
		if ( '' !== $current && count( $lines ) < $maxLines ) {
			$lines[] = $current;
		}
		if ( empty( $lines ) ) {
			return true;
		}

		foreach ( $lines as $index => $line ) {
			$bbox = @imagettfbbox( $size, 0, $font, $line ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは戻り値 false で判定する。
			if ( false === $bbox ) {
				return false;
			}
			$lineW = (float) max( 1, abs( $bbox[2] - $bbox[0] ) );
			$x     = (int) round( $inner['x'] + ( ( $inner['w'] - $lineW ) / 2 ) );
			$y     = (int) round( $inner['y'] + $size + ( $index * $lineHeight ) );
			if ( false === @imagettftext( $image, $size, 0, $x, $y, $color, $font, $line ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは戻り値 false で判定する。
				return false;
			}
		}
		return true;
	}

	/**
	 * 縦書きで描画する（右上から下へ、列は右から左へ）。
	 *
	 * @param \GdImage $image 画像。
	 * @param string   $font  フォントパス。
	 * @param int      $size  フォントサイズ。
	 * @param string[] $chars 文字配列。
	 * @param array    $inner 描画領域。
	 * @param int      $color 文字色。
	 * @return bool
	 */
	private static function drawVertical( $image, string $font, int $size, array $chars, array $inner, int $color ): bool {
		$advance   = max( 1, (int) ceil( $size * 1.15 ) );
		$perColumn = max( 1, (int) floor( $inner['h'] / $advance ) );
		$colWidth  = max( 1, (int) ceil( $size * 1.25 ) );
		$maxCols   = max( 1, (int) floor( $inner['w'] / $colWidth ) );
		$columns   = array_chunk( $chars, $perColumn );
		$columns   = array_slice( $columns, 0, $maxCols );

		foreach ( $columns as $colIndex => $columnChars ) {
			$columnX = (int) round( $inner['x'] + $inner['w'] - ( ( $colIndex + 1 ) * $colWidth ) + ( ( $colWidth - $size ) / 2 ) );
			foreach ( $columnChars as $rowIndex => $char ) {
				if ( "\n" === $char ) {
					continue;
				}
				$y = (int) round( $inner['y'] + $size + ( $rowIndex * $advance ) );
				if ( false === @imagettftext( $image, $size, 0, $columnX, $y, $color, $font, $char ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは戻り値 false で判定する。
					return false;
				}
			}
		}
		return true;
	}
}

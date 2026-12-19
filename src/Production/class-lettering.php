<?php
/**
 * 吹き出し・セリフの独立管理と描画（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\System\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * セリフを画像と独立に保持し（EXT-A03）、合成時に吹き出しへ描画する。
 *
 * - セリフはネーム（`storyboard.panels[].dialogue`）からパネル番号ごとに独立して保持する。
 * - 方向は縦書き（日本語・既定）／横書きを選べる。
 * - 折り返しは禁則処理つき（行頭禁則・行末禁則に当たる位置では直前の文字を次の行・列へ送る追い出し）。
 *   縦書きは列、横書きは行で分割し、明示改行（`\n`）は新しい行・列にする。
 * - 吹き出しの位置・大きさは視覚的編集の上書き（`overrides['lettering'][panel_no]`・コマ基準の正規化座標）で変更できる。
 * - 描画には TrueType/OpenType フォントが必要。既定では同梱の Noto Sans JP Regular（SIL OFL 1.1）を使う。
 *   フィルタ `mangatica_art_studio_font_path` で絶対パスを指定した場合はそちらを優先する（利用者のフォント許諾は利用者が確認する）。
 * - 設定で文字合成を無効にした場合は吹き出しを描かず `disabled` を返す。利用可能なフォントが無い場合は `font_missing` を返す
 *   （セリフは Core どおり投稿本文に残る）。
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
	public const STATUS_DISABLED     = 'disabled';

	/**
	 * 1 コマあたりのセリフ最大長。
	 */
	public const MAX_TEXT_LENGTH = 200;

	/**
	 * 行頭禁則文字（行・列の先頭に置かない文字）。句読点・閉じ括弧・長音・小書き仮名など。
	 */
	private const LINE_START_PROHIBITED = '、。，．：；？！・…‥ー〜～’”）」』】〕〉》］｝〙〛ヽヾゝゞ々ぁぃぅぇぉっゃゅょゎゕゖァィゥェォッャュョヮヵヶ';

	/**
	 * 行末禁則文字（行・列の末尾に置かない文字）。開き括弧・開き引用符。
	 */
	private const LINE_END_PROHIBITED = '（「『【〔〈《［｛‘“〘〚';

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
	 * 使用するフォントの絶対パスを返す（個別指定 → 同梱フォントの順。利用不可なら空文字）。
	 *
	 * @return string
	 */
	public static function fontPath(): string {
		$path = self::validFontPath( trim( (string) apply_filters( 'mangatica_art_studio_font_path', '' ) ) );
		if ( '' !== $path ) {
			return $path;
		}
		return self::bundledFontPath();
	}

	/**
	 * 同梱フォント（Noto Sans JP Regular・SIL OFL 1.1）の絶対パスを返す（無ければ空文字）。
	 *
	 * @return string
	 */
	public static function bundledFontPath(): string {
		$base = defined( 'MANGATICA_ART_STUDIO_PLUGIN_DIR' ) ? MANGATICA_ART_STUDIO_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		return self::validFontPath( $base . 'resources/fonts/NotoSansJP-Regular.ttf' );
	}

	/**
	 * フォントの由来を返す（custom = 個別指定 / bundled = 同梱 / none = なし）。
	 *
	 * @return string
	 */
	public static function fontSource(): string {
		$custom = self::validFontPath( trim( (string) apply_filters( 'mangatica_art_studio_font_path', '' ) ) );
		if ( '' !== $custom ) {
			return 'custom';
		}
		return '' !== self::bundledFontPath() ? 'bundled' : 'none';
	}

	/**
	 * 読み込み可能なフォントファイル（.ttf / .otf）の絶対パスを返す（不正なら空文字）。
	 *
	 * @param string $path フォントのパス。
	 * @return string
	 */
	private static function validFontPath( string $path ): string {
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
	 * 行（列）の先頭に置かない文字（行頭禁則）か。
	 *
	 * @param string $char 1 文字。
	 * @return bool
	 */
	public static function isLineStartProhibited( string $char ): bool {
		return '' !== $char && false !== mb_strpos( self::LINE_START_PROHIBITED, $char, 0, 'UTF-8' );
	}

	/**
	 * 行（列）の末尾に置かない文字（行末禁則）か。
	 *
	 * @param string $char 1 文字。
	 * @return bool
	 */
	public static function isLineEndProhibited( string $char ): bool {
		return '' !== $char && false !== mb_strpos( self::LINE_END_PROHIBITED, $char, 0, 'UTF-8' );
	}

	/**
	 * 横書きの行分割（禁則処理つき）。
	 *
	 * @param string[] $chars    文字配列（"\n" は強制改行）。
	 * @param float[]  $widths   文字ごとの幅（$chars と同じ添字。"\n" は 0 でよい）。
	 * @param float    $limit    1 行の最大幅。
	 * @param int      $maxLines 最大行数。
	 * @return string[]
	 */
	public static function wrapHorizontal( array $chars, array $widths, float $limit, int $maxLines ): array {
		$chars  = array_values( $chars );
		$widths = array_values( $widths );
		$limit  = max( 1.0, $limit );
		$fits   = static function ( array $line ) use ( $widths, $limit ): bool {
			$total = 0.0;
			foreach ( $line as $index ) {
				$total += isset( $widths[ $index ] ) ? (float) $widths[ $index ] : 1.0;
			}
			return $total <= $limit;
		};
		$lines  = self::wrapIndexed( $chars, $fits, max( 1, $maxLines ) );
		return array_map(
			static function ( array $indexes ) use ( $chars ): string {
				$out = '';
				foreach ( $indexes as $index ) {
					$out .= (string) $chars[ $index ];
				}
				return $out;
			},
			$lines
		);
	}

	/**
	 * 縦書きの列分割（禁則処理つき）。
	 *
	 * @param string[] $chars      文字配列（"\n" は強制改行＝新しい列）。
	 * @param int      $perColumn  1 列の最大文字数。
	 * @param int      $maxColumns 最大列数。
	 * @return string[]
	 */
	public static function wrapVertical( array $chars, int $perColumn, int $maxColumns ): array {
		$chars     = array_values( $chars );
		$perColumn = max( 1, $perColumn );
		$fits      = static function ( array $column ) use ( $perColumn ): bool {
			return count( $column ) <= $perColumn;
		};
		$columns   = self::wrapIndexed( $chars, $fits, max( 1, $maxColumns ) );
		return array_map(
			static function ( array $indexes ) use ( $chars ): string {
				$out = '';
				foreach ( $indexes as $index ) {
					$out .= (string) $chars[ $index ];
				}
				return $out;
			},
			$columns
		);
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
		if ( ! Settings::isLetteringEnabled() ) {
			$base['status'] = self::STATUS_DISABLED;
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
			// 吹き出しは楕円のため、内側の領域は楕円に収まる矩形にする（各辺 18% ずつ内側へ取る）。
			// 13% では矩形の四隅が楕円の外に出て、文字が吹き出しの外へはみ出す。
			$padX   = max( 4, (int) round( $bubble['w'] * 0.18 ) );
			$padY   = max( 4, (int) round( $bubble['h'] * 0.18 ) );
			$inner  = array(
				'x' => (int) round( $bubble['x'] + $padX ),
				'y' => (int) round( $bubble['y'] + $padY ),
				'w' => max( 8, (int) round( $bubble['w'] - ( 2 * $padX ) ) ),
				'h' => max( 8, (int) round( $bubble['h'] - ( 2 * $padY ) ) ),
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
	 * 文字配列を容量判定に従って行（列）へ分割する（禁則処理つき）。
	 *
	 * 改行位置が「行頭禁則文字」の前、「行末禁則文字」の後になる場合は、境界を左へ動かして
	 * 直前の文字をまとめて次の行（列）へ送る（追い出し）。送ると現在の行が空になる場合は送らない。
	 *
	 * @param string[] $chars    文字配列（"\n" は強制改行）。
	 * @param callable $fits     行（列）に収まるか（文字の添字配列を受け取る）。
	 * @param int      $maxLines 最大の行（列）数。
	 * @return array<int, int[]> 行（列）ごとの文字の添字配列。
	 */
	private static function wrapIndexed( array $chars, callable $fits, int $maxLines ): array {
		$lines     = array();
		$line      = array();
		$lineStart = 0;
		$count     = count( $chars );
		$i         = 0;
		while ( $i < $count ) {
			$char = (string) $chars[ $i ];
			if ( "\n" === $char ) {
				$lines[]   = $line;
				$line      = array();
				$lineStart = $i + 1;
				++$i;
				if ( count( $lines ) >= $maxLines ) {
					return $lines;
				}
				continue;
			}
			$candidate   = $line;
			$candidate[] = $i;
			if ( empty( $line ) || $fits( $candidate ) ) {
				$line = $candidate;
				++$i;
				continue;
			}
			// 改行が必要。追い出しで境界を左へ動かせるか（現在の行が空にならない範囲で）。
			$cut = $i;
			while ( ( $cut - $lineStart ) > 1
				&& ( self::isLineStartProhibited( (string) $chars[ $cut ] ) || self::isLineEndProhibited( (string) $chars[ $cut - 1 ] ) ) ) {
				--$cut;
			}
			$offset    = $cut - $lineStart;
			$lines[]   = array_slice( $line, 0, $offset );
			$line      = array_slice( $line, $offset );
			$lineStart = $cut;
			if ( count( $lines ) >= $maxLines ) {
				return $lines;
			}
		}
		if ( ! empty( $line ) && count( $lines ) < $maxLines ) {
			$lines[] = $line;
		}
		return $lines;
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
		$widths     = array();
		foreach ( $chars as $char ) {
			if ( "\n" === $char ) {
				$widths[] = 0.0;
				continue;
			}
			$bbox = @imagettfbbox( $size, 0, $font, $char ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは戻り値 false で判定する。
			if ( false === $bbox ) {
				return false;
			}
			$widths[] = (float) max( 1, abs( $bbox[2] - $bbox[0] ) );
		}
		// 禁則処理つきで行を分割する（文字幅は上で求めた値を使う）。
		$lines = self::wrapHorizontal( $chars, $widths, (float) $inner['w'], $maxLines );
		if ( empty( $lines ) ) {
			return true;
		}

		foreach ( $lines as $index => $line ) {
			if ( '' === $line ) {
				continue;
			}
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
		// 禁則処理つきで列を分割する（明示改行は新しい列にする）。
		$columns   = self::wrapVertical( $chars, $perColumn, $maxCols );

		foreach ( $columns as $colIndex => $column ) {
			$columnX     = (int) round( $inner['x'] + $inner['w'] - ( ( $colIndex + 1 ) * $colWidth ) + ( ( $colWidth - $size ) / 2 ) );
			$columnChars = '' === $column ? array() : mb_str_split( $column, 1, 'UTF-8' );
			foreach ( $columnChars as $rowIndex => $char ) {
				$y = (int) round( $inner['y'] + $size + ( $rowIndex * $advance ) );
				if ( false === @imagettftext( $image, $size, 0, $columnX, $y, $color, $font, $char ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは戻り値 false で判定する。
					return false;
				}
			}
		}
		return true;
	}
}

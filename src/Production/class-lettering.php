<?php
/**
 * 吹き出し・セリフの独立管理と描画（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\System\Settings;
use Mangatica\Shared\Lettering\Font;
use Mangatica\Shared\Lettering\Shapes;
use Mangatica\Shared\Lettering\Text;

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
 * - 描画には TrueType/OpenType フォントが必要。既定では同梱の「やさしさアンチック」（`07YasashisaAntique.otf`・IPA Font License v1.0 / M+ FONTS LICENSE）を使う。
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
	 * フォント指定のフィルタ名。
	 */
	private const FONT_FILTER = 'mangatica_art_studio_font_path';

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
			$raw      = is_array( $panel ) && isset( $panel['dialogue'] ) ? (string) $panel['dialogue'] : '';
			$text     = Text::normalizeEllipsis( trim( mb_substr( sanitize_textarea_field( $raw ), 0, self::MAX_TEXT_LENGTH ) ) );
			$position = self::bubblePosition( $panel );
			$tail     = self::tailPosition( $panel );
			$panels[ (string) $index ] = array(
				'panel_no'        => $index,
				'text'            => $text,
				'bubble_position' => $position,
				'tail'            => $tail,
				'direction'       => $direction,
				'bubble'          => 'speech',
				'has_text'        => '' !== $text,
			);
		}
		return array(
			'direction' => $direction,
			'panels'    => $panels,
		);
	}

	/**
	 * 吹き出しの位置指定（コマ内の正規化座標 x / y、0〜1）を返す（未指定・不正なら null）。
	 *
	 * ネームのコマに `bubble_x` / `bubble_y` を入れると、その位置（コマ基準・吹き出しの中心）へ
	 * 吹き出しを置く（話者の近くへ置くための指定）。
	 *
	 * @param mixed $panel ネームのコマ。
	 * @return array{x:float,y:float}|null
	 */
	private static function bubblePosition( $panel ): ?array {
		if ( ! is_array( $panel ) || ! isset( $panel['bubble_x'], $panel['bubble_y'] ) ) {
			return null;
		}
		if ( ! is_numeric( $panel['bubble_x'] ) || ! is_numeric( $panel['bubble_y'] ) ) {
			return null;
		}
		return array(
			'x' => max( 0.0, min( 1.0, (float) $panel['bubble_x'] ) ),
			'y' => max( 0.0, min( 1.0, (float) $panel['bubble_y'] ) ),
		);
	}

	/**
	 * 吹き出しのしっぽの先（コマ内の正規化座標 x / y、0〜1）を返す（未指定・不正なら null）。
	 *
	 * ネームのコマに `tail_x` / `tail_y` を入れると、吹き出しの縁からその点へ向かう
	 * 三角のしっぽ（話者の口元を指す）を描く。
	 *
	 * @param mixed $panel ネームのコマ。
	 * @return array{x:float,y:float}|null
	 */
	private static function tailPosition( $panel ): ?array {
		if ( ! is_array( $panel ) || ! isset( $panel['tail_x'], $panel['tail_y'] ) ) {
			return null;
		}
		if ( ! is_numeric( $panel['tail_x'] ) || ! is_numeric( $panel['tail_y'] ) ) {
			return null;
		}
		return array(
			'x' => max( 0.0, min( 1.0, (float) $panel['tail_x'] ) ),
			'y' => max( 0.0, min( 1.0, (float) $panel['tail_y'] ) ),
		);
	}

	/**
	 * 使用するフォントの絶対パスを返す（個別指定 → 同梱フォントの順。利用不可なら空文字）。
	 *
	 * @return string
	 */
	public static function fontPath(): string {
		return Font::resolve( self::baseDir(), self::FONT_FILTER );
	}

	/**
	 * 同梱フォント（やさしさアンチック・`07YasashisaAntique.otf`）の絶対パスを返す（無ければ空文字）。
	 *
	 * @return string
	 */
	public static function bundledFontPath(): string {
		return Font::bundled( self::baseDir() );
	}

	/**
	 * フォントの由来を返す（custom = 個別指定 / bundled = 同梱 / none = なし）。
	 *
	 * @return string
	 */
	public static function fontSource(): string {
		return Font::source( self::baseDir(), self::FONT_FILTER );
	}

	/**
	 * プラグインのディレクトリ（末尾スラッシュ付き）を返す。
	 *
	 * @return string
	 */
	private static function baseDir(): string {
		return defined( 'MANGATICA_ART_STUDIO_PLUGIN_DIR' ) ? MANGATICA_ART_STUDIO_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
	}

	/**
	 * 読み込み可能なフォントファイル（.ttf / .otf）の絶対パスを返す（不正なら空文字）。
	 *
	 * @param string $path フォントのパス。
	 * @return string
	 */
	private static function validFontPath( string $path ): string {
		return Font::valid( $path );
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
			$text = Text::normalizeEllipsis( trim( (string) ( $entry['text'] ?? '' ) ) );
			if ( '' === $text || ! isset( $bubbles[ $panelNo ] ) ) {
				continue;
			}
			$bubble = $bubbles[ $panelNo ];
			$cx     = (float) round( $bubble['x'] + ( $bubble['w'] / 2 ) );
			$cy     = (float) round( $bubble['y'] + ( $bubble['h'] / 2 ) );
			// 吹き出しの形は文字量・感情で変える（短いセリフは楕円、長いセリフは角丸、短い叫びはギザギザ）。
			// Art Studio の吹き出しは文字用の余白（各辺 18%）を含む矩形なので、ギザギザは枠内に収める。
			$shape = Shapes::choose( $text );
			Shapes::draw(
				$image,
				$shape,
				$cx,
				$cy,
				(float) $bubble['w'] / 2,
				(float) $bubble['h'] / 2,
				2,
				$white,
				$black,
				array(
					'burst_scale' => 1.0,
					'burst_inner' => 0.78,
				)
			);
			// しっぽ（吹き出しの縁から話者の口元へ向かう三角）。tail_x / tail_y の指定があるときだけ描く。
			$tail = isset( $entry['tail'] ) && is_array( $entry['tail'] ) ? $entry['tail'] : null;
			if ( is_array( $tail ) && isset( $tail['x'], $tail['y'] ) && is_numeric( $tail['x'] ) && is_numeric( $tail['y'] ) ) {
				$pr = isset( $rects[ $panelNo ] ) && is_array( $rects[ $panelNo ] ) ? $rects[ $panelNo ] : array();
				$px = (float) ( $pr['x'] ?? 0 );
				$py = (float) ( $pr['y'] ?? 0 );
				$pw = max( 1.0, (float) ( $pr['w'] ?? 0 ) );
				$ph = max( 1.0, (float) ( $pr['h'] ?? 0 ) );
				$tx = max( $px + 2.0, min( $px + $pw - 2.0, $px + max( 0.0, min( 1.0, (float) $tail['x'] ) ) * $pw ) );
				$ty = max( $py + 2.0, min( $py + $ph - 2.0, $py + max( 0.0, min( 1.0, (float) $tail['y'] ) ) * $ph ) );
				self::drawTail( $image, $bubble, $tx, $ty, $black, $white, $shape );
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
		$entries   = isset( $lettering['panels'] ) && is_array( $lettering['panels'] ) ? $lettering['panels'] : array();
		$boxes     = isset( $overrides['lettering'] ) && is_array( $overrides['lettering'] ) ? $overrides['lettering'] : array();
		$items     = isset( $page['panel_numbers'] ) && is_array( $page['panel_numbers'] ) ? array_map( 'intval', $page['panel_numbers'] ) : array();
		$reading   = isset( $page['reading'] ) ? (string) $page['reading'] : 'rtl';
		$direction = isset( $lettering['direction'] ) ? (string) $lettering['direction'] : self::DIRECTION_VERTICAL;

		$list = array();
		foreach ( $items as $panelNo ) {
			$entry = $entries[ (string) $panelNo ] ?? $entries[ $panelNo ] ?? null;
			$text  = is_array( $entry ) ? trim( (string) ( $entry['text'] ?? '' ) ) : '';
			if ( '' === $text || ! isset( $rects[ $panelNo ] ) ) {
				continue;
			}
			$itemDirection = is_array( $entry ) && isset( $entry['direction'] ) && in_array( (string) $entry['direction'], array( self::DIRECTION_VERTICAL, self::DIRECTION_HORIZONTAL ), true )
				? (string) $entry['direction']
				: $direction;
			$box              = $boxes[ (string) $panelNo ] ?? $boxes[ $panelNo ] ?? null;
			$position         = is_array( $entry ) && isset( $entry['bubble_position'] ) && is_array( $entry['bubble_position'] ) ? $entry['bubble_position'] : null;
			$list[ $panelNo ] = self::effectiveBubbleRect( $rects[ $panelNo ], $reading, is_array( $box ) ? $box : null, $text, $itemDirection, $position );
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
	public static function effectiveBubbleRect( array $panelRect, string $reading, $box = null, string $text = '', string $direction = '', $position = null ): array {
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
		$rect = '' !== trim( $text ) ? self::bubbleRectForText( $panelRect, $reading, $text, '' !== $direction ? $direction : self::DIRECTION_VERTICAL ) : self::bubbleRect( $panelRect, $reading );
		// ネームの吹き出し位置指定（コマ内の正規化座標）があれば、その点を中心に置く（コマ内へクランプ）。
		if ( is_array( $position ) && isset( $position['x'], $position['y'] ) && is_numeric( $position['x'] ) && is_numeric( $position['y'] ) ) {
			$px  = (float) ( $panelRect['x'] ?? 0 );
			$py  = (float) ( $panelRect['y'] ?? 0 );
			$pw  = max( 1.0, (float) ( $panelRect['w'] ?? 1 ) );
			$ph  = max( 1.0, (float) ( $panelRect['h'] ?? 1 ) );
			$pad = max( 4.0, min( $pw, $ph ) * 0.05 );
			$ax  = $px + max( 0.0, min( 1.0, (float) $position['x'] ) ) * $pw;
			$ay  = $py + max( 0.0, min( 1.0, (float) $position['y'] ) ) * $ph;
			$rect['x'] = max( $px + $pad, min( $ax - ( $rect['w'] / 2 ), $px + $pw - $rect['w'] - $pad ) );
			$rect['y'] = max( $py + $pad, min( $ay - ( $rect['h'] / 2 ), $py + $ph - $rect['h'] - $pad ) );
		}
		return $rect;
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
	 * 吹き出しを文字量に合わせて決める（編集で上書きが無いときの既定）。
	 *
	 * 文字が少ないのに吹き出しが大きすぎると余白が目立つため、向き（縦書き／横書き）と
	 * 文字数（と明示改行）から必要な行・列を見積もり、枠（最大 0.58w × 0.38h）の中で
	 * 最小の面積になる大きさを選ぶ。内側の余白は apply() と同じ各辺 18% を使う。
	 *
	 * @param array  $rect      コマのピクセル矩形。
	 * @param string $reading   読み順。
	 * @param string $text      セリフ。
	 * @param string $direction vertical / horizontal。
	 * @return array{x:float,y:float,w:float,h:float}
	 */
	public static function bubbleRectForText( array $rect, string $reading, string $text, string $direction ): array {
		$text = trim( $text );
		if ( '' === $text ) {
			return self::bubbleRect( $rect, $reading );
		}
		$x    = (float) $rect['x'];
		$y    = (float) $rect['y'];
		$w    = (float) $rect['w'];
		$h    = (float) $rect['h'];
		$pad  = max( 4.0, min( $w, $h ) * 0.05 );
		$maxW = min( $w - ( 2 * $pad ), $w * 0.58 );
		$maxH = min( $h - ( 2 * $pad ), $h * 0.38 );

		$size     = self::fontSize();
		$chars    = mb_str_split( $text, 1, 'UTF-8' );
		$vertical = self::DIRECTION_VERTICAL === $direction;
		// 送り（px）は drawVertical / drawHorizontal と同じ式を使う。
		$advance  = $vertical ? max( 1, (int) ceil( $size * 1.15 ) ) : max( 1, (int) ceil( $size * 1.35 ) );
		$colWidth = max( 1, (int) ceil( $size * 1.25 ) );
		$widthsH  = $vertical ? array() : self::charWidths( $chars, $size );

		$best      = null;
		$bestScore = PHP_FLOAT_MAX;
		$maxUnits  = max( 1, (int) floor( $maxH / $advance ) );
		for ( $units = 1; $units <= $maxUnits; $units++ ) {
			if ( $vertical ) {
				// units = 1 列あたりの文字数。禁則を含めて実際に折り返した列で見積もる。
				$columns = self::wrapVertical( $chars, $units, 9999 );
				$count   = count( $columns );
				if ( $count <= 0 ) {
					continue;
				}
				$longest = 0;
				foreach ( $columns as $column ) {
					$longest = max( $longest, mb_strlen( (string) $column, 'UTF-8' ) );
				}
				$needW = (float) ( $count * $colWidth );
				$needH = (float) ( max( 1, $longest ) * $advance );
			} else {
				// units = 行数。幅の上限を広げながら、その行数に収まる幅を探す。
				$total = array_sum( $widthsH );
				$limit = max( (float) $size, ( $total / $units ) * 1.05 );
				$lines = array();
				for ( $try = 0; $try < 80; $try++ ) {
					$lines = self::wrapHorizontal( $chars, $widthsH, $limit, 9999 );
					if ( count( $lines ) <= $units ) {
						break;
					}
					$limit *= 1.05;
				}
				if ( empty( $lines ) || count( $lines ) > $units ) {
					continue;
				}
				$wmap = array();
				foreach ( $chars as $i => $ch ) {
					$wmap[ $ch ] = max( (float) ( $wmap[ $ch ] ?? 0.0 ), (float) ( $widthsH[ $i ] ?? 0.0 ) );
				}
				$needW = 1.0;
				foreach ( $lines as $line ) {
					$lw = 0.0;
					foreach ( mb_str_split( (string) $line, 1, 'UTF-8' ) as $ch ) {
						$lw += (float) ( $wmap[ $ch ] ?? $size );
					}
					$needW = max( $needW, $lw );
				}
				$needH = (float) ( count( $lines ) * $advance );
			}
			if ( $needW <= 0 || $needH <= 0 ) {
				continue;
			}
			// 余白（各辺 18%）を含めた吹き出しの大きさ（丸めで内側が足りなければ足す）。
			$bw = (int) ceil( $needW / 0.64 ) + 2;
			$bh = (int) ceil( $needH / 0.64 ) + 2;
			while ( self::innerSize( $bw ) < $needW ) {
				++$bw;
			}
			while ( self::innerSize( $bh ) < $needH ) {
				++$bh;
			}
			$bw = max( 48, $bw );
			$bh = max( 32, $bh );
			if ( $bw > $maxW || $bh > $maxH ) {
				continue;
			}
			$score = $bw * $bh;
			// 縦書きは縦長寄り・横書きは横長寄りを好む（同面積なら自然な形）。
			if ( $vertical && $bw > $bh ) {
				$score *= 1.2;
			}
			if ( ! $vertical && $bh > $bw ) {
				$score *= 1.2;
			}
			if ( $score < $bestScore ) {
				$bestScore = $score;
				$best      = array( $bw, $bh );
			}
		}
		if ( null === $best ) {
			return self::bubbleRect( $rect, $reading );
		}
		$bw = (float) $best[0];
		$bh = (float) $best[1];
		$bx = ( 'rtl' === $reading ) ? ( $x + $w - $bw - $pad ) : ( $x + $pad );
		$by = $y + $pad;
		$bx = max( $x + $pad, min( $bx, $x + $w - $bw - $pad ) );
		$by = max( $y + $pad, min( $by, $y + $h - $bh - $pad ) );
		return array(
			'x' => $bx,
			'y' => $by,
			'w' => $bw,
			'h' => $bh,
		);
	}

	/**
	 * 横書きの文字ごとの幅（px）を返す（フォントがあれば実測、無ければサイズで代用）。
	 *
	 * @param string[] $chars 文字配列（"\n" は 0）。
	 * @param int      $size  フォントサイズ。
	 * @return float[]
	 */
	private static function charWidths( array $chars, int $size ): array {
		$font   = self::fontPath();
		$widths = array();
		foreach ( $chars as $ch ) {
			if ( "\n" === $ch ) {
				$widths[] = 0.0;
				continue;
			}
			$w = (float) $size;
			if ( '' !== $font && function_exists( 'imagettfbbox' ) ) {
				$bb = @imagettfbbox( $size, 0, $font, $ch ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正フォントは false で判定する。
				if ( is_array( $bb ) ) {
					$w = (float) max( 1, abs( $bb[2] - $bb[0] ) );
				}
			}
			$widths[] = $w;
		}
		return $widths;
	}

	/**
	 * 吹き出しのしっぽ（縁から先端へ向かう白い三角・黒枠）を描く。
	 *
	 * 先端が楕円の内側にある場合は描かない（0）。吹き出し本体を描いた後に呼び、
	 * 付け根の弧の部分を白で塗ってから 2 辺を黒線で描く。
	 *
	 * @param \GdImage $image      画像。
	 * @param array    $bubble     吹き出しのピクセル矩形。
	 * @param float    $tipX       先端の x（ピクセル）。
	 * @param float    $tipY       先端の y（ピクセル）。
	 * @param int      $color      線の色。
	 * @param int      $background 背景色。
	 * @return bool 描画できたか。
	 */
	private static function drawTail( $image, array $bubble, float $tipX, float $tipY, int $color, int $background, string $shape = 'ellipse' ): bool {
		$cx = (float) $bubble['x'] + ( (float) $bubble['w'] / 2 );
		$cy = (float) $bubble['y'] + ( (float) $bubble['h'] / 2 );
		$rx = max( 1.0, (float) $bubble['w'] / 2 );
		$ry = max( 1.0, (float) $bubble['h'] / 2 );
		$dx = $tipX - $cx;
		$dy = $tipY - $cy;
		if ( 0.0 === $dx && 0.0 === $dy ) {
			return false;
		}
		$theta = atan2( $dy, $dx );
		// 先端は指定点へ向かう方向だけを使い、長さは吹き出しの大きさに応じて抑える
		// （話者の顔まで届いて目や鼻を隠さないように）。
		$cos  = cos( $theta );
		$sin  = sin( $theta );
		$edge = Shapes::edgeDistance( $shape, $rx, $ry, $theta, 1.0 ); // 縁までの距離（形ごとに変える）。
		$dist = sqrt( ( $dx * $dx ) + ( $dy * $dy ) );
		if ( $dist <= $edge ) {
			return false; // 先端が吹き出しの内側なら描かない。
		}
		$maxL = max( 8.0, min( (float) $bubble['w'], (float) $bubble['h'] ) * 0.225 );
		$len  = min( $dist - $edge - 2.0, $maxL );
		if ( $len < 3.0 ) {
			return false;
		}
		$tipX  = $cx + ( $cos * ( $edge + $len ) );
		$tipY  = $cy + ( $sin * ( $edge + $len ) );
		$half  = 0.16; // 付け根の半角（rad）。従来の半分。
		$grow  = 1.04;
		$steps = 6;
		// 塗りは吹き出しの中心まで含める。こうすると吹き出しとの境界部分の線も消える。
		$points = array(
			(int) round( $cx ),
			(int) round( $cy ),
		);
		for ( $i = 0; $i <= $steps; $i++ ) {
			$a        = $theta - $half + ( ( 2 * $half * $i ) / $steps );
			$r        = Shapes::edgeDistance( $shape, $rx, $ry, $a, 1.0 ) * $grow;
			$points[] = (int) round( $cx + ( $r * cos( $a ) ) );
			$points[] = (int) round( $cy + ( $r * sin( $a ) ) );
		}
		$points[] = (int) round( $tipX );
		$points[] = (int) round( $tipY );
		imagefilledpolygon( $image, $points, $background );
		$ra = Shapes::edgeDistance( $shape, $rx, $ry, $theta - $half, 1.0 ) * $grow;
		$rb = Shapes::edgeDistance( $shape, $rx, $ry, $theta + $half, 1.0 ) * $grow;
		$sx = (int) round( $cx + ( $ra * cos( $theta - $half ) ) );
		$sy = (int) round( $cy + ( $ra * sin( $theta - $half ) ) );
		$ex = (int) round( $cx + ( $rb * cos( $theta + $half ) ) );
		$ey = (int) round( $cy + ( $rb * sin( $theta + $half ) ) );
		if ( function_exists( 'imagesetthickness' ) ) {
			imagesetthickness( $image, 2 );
		}
		imageline( $image, $sx, $sy, (int) round( $tipX ), (int) round( $tipY ), $color );
		imageline( $image, $ex, $ey, (int) round( $tipX ), (int) round( $tipY ), $color );
		if ( function_exists( 'imagesetthickness' ) ) {
			imagesetthickness( $image, 1 );
		}
		return true;
	}

	/**
	 * 吹き出しの大きさから、内側（各辺 18% の余白を除いた）の大きさを返す（apply() と同じ丸め）。
	 *
	 * @param int $bubble 吹き出しの幅または高さ（px）。
	 * @return int
	 */
	private static function innerSize( int $bubble ): int {
		$pad = max( 4, (int) round( $bubble * 0.18 ) );
		return max( 8, $bubble - ( 2 * $pad ) );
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

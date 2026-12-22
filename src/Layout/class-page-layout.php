<?php
/**
 * ページ・コマのレイアウト計算（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Layout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ネームのコマ数とレイアウト指定から、ページ・コマの配置を決定的に計算する（EXT-A01 / EXT-A02）。
 *
 * - レイアウト: auto（作品形式から決定）/ 4koma（縦 4 段・1 列・上から下・横長コマ）/ vertical（縦読み・1 列）/ single（1 コマ）/ free（行ごとのコマ数指定）。
 * - 読み順: rtl（日本の右開き・既定）/ ltr / ttb（上から下）。
 * - 座標はページ内の正規化値（0〜1）。実際のピクセルはページ寸法を掛けて求める。
 */
final class PageLayout {

	/**
	 * レイアウト種別。
	 */
	public const LAYOUT_AUTO     = 'auto';
	public const LAYOUT_4KOMA    = '4koma';
	public const LAYOUT_VERTICAL = 'vertical';
	public const LAYOUT_SINGLE   = 'single';
	public const LAYOUT_FREE     = 'free';

	/**
	 * 読み順。
	 */
	public const READING_RTL = 'rtl';
	public const READING_LTR = 'ltr';
	public const READING_TTB = 'ttb';

	/**
	 * ページ外周の余白（正規化）。
	 */
	public const MARGIN = 0.03;

	/**
	 * コマ間の余白（正規化）。
	 */
	public const GUTTER = 0.02;

	/**
	 * 1 作品あたりの最大コマ数。
	 */
	public const MAX_PANELS = 12;

	/**
	 * 自由レイアウトの最大行数。
	 */
	public const MAX_ROWS = 6;

	/**
	 * 1 行あたりの最大コマ数。
	 */
	public const MAX_ROW_CELLS = 4;

	/**
	 * レイアウト種別を確定する（auto は作品形式から決める）。
	 *
	 * @param string $layout  指定レイアウト。
	 * @param array  $options オプション（format 等）。
	 * @return string|\WP_Error 確定したレイアウト種別。
	 */
	public static function resolveLayout( string $layout, array $options = array() ) {
		$layout = strtolower( trim( $layout ) );
		if ( '' === $layout ) {
			$layout = self::LAYOUT_AUTO;
		}
		if ( self::LAYOUT_AUTO === $layout ) {
			$format = isset( $options['format'] ) ? strtolower( trim( (string) $options['format'] ) ) : '4koma';
			return '1panel' === $format ? self::LAYOUT_SINGLE : self::LAYOUT_4KOMA;
		}
		$allowed = array( self::LAYOUT_4KOMA, self::LAYOUT_VERTICAL, self::LAYOUT_SINGLE, self::LAYOUT_FREE );
		if ( ! in_array( $layout, $allowed, true ) ) {
			return new \WP_Error( 'invalid_layout', 'レイアウトの指定が不正です。' );
		}
		return $layout;
	}

	/**
	 * ページ・コマの配置計画を返す。
	 *
	 * @param int   $panelTotal コマ数（1〜12）。
	 * @param array $options    layout / reading / rows / panels_per_page / format。
	 * @return array|\WP_Error
	 */
	public static function plan( int $panelTotal, array $options = array() ) {
		if ( $panelTotal < 1 || $panelTotal > self::MAX_PANELS ) {
			return new \WP_Error( 'invalid_panel_count', 'コマ数は 1〜12 の範囲で指定してください。' );
		}
		$layout = self::resolveLayout( isset( $options['layout'] ) ? (string) $options['layout'] : self::LAYOUT_AUTO, $options );
		if ( is_wp_error( $layout ) ) {
			return $layout;
		}

		$reading  = self::resolveReading( $layout, isset( $options['reading'] ) ? (string) $options['reading'] : '' );
		$freeRows = array();
		$perPage  = 1;
		if ( self::LAYOUT_4KOMA === $layout ) {
			$perPage = 4;
		} elseif ( self::LAYOUT_VERTICAL === $layout ) {
			$perPage = isset( $options['panels_per_page'] ) ? (int) $options['panels_per_page'] : 4;
			$perPage = max( 1, min( self::MAX_ROWS, $perPage ) );
		} elseif ( self::LAYOUT_FREE === $layout ) {
			if ( self::hasRowSpec( $options ) ) {
				$freeRows = self::normalizeRows( $options['rows'] );
				if ( is_wp_error( $freeRows ) ) {
					return $freeRows;
				}
			} else {
				// 行の指定が無いときはコマ数に合わせて 2 列の格子で自動配置する（例: 8 コマ → 2×4）。
				$freeRows = self::gridRows( $panelTotal );
			}
			$perPage = array_sum( $freeRows );
		}

		$pages        = array();
		$panelNumbers = range( 1, $panelTotal );
		$offset       = 0;
		$pageNo       = 0;
		while ( $offset < $panelTotal ) {
			++$pageNo;
			$chunk   = array_slice( $panelNumbers, $offset, $perPage );
			$count   = count( $chunk );
			$offset += $count;

			if ( self::LAYOUT_4KOMA === $layout ) {
				$rows = self::rowsFor4koma( $count );
			} elseif ( self::LAYOUT_VERTICAL === $layout ) {
				$rows = array_fill( 0, $count, 1 );
			} elseif ( self::LAYOUT_SINGLE === $layout ) {
				$rows = array( 1 );
			} else {
				$rows = self::trimRows( $freeRows, $count );
			}
			$pages[] = self::buildPage( $pageNo, $rows, $chunk, $reading );
		}

		$panelPages = array();
		foreach ( $pages as $page ) {
			foreach ( $page['panels'] as $panel ) {
				$panelPages[ (int) $panel['no'] ] = (int) $page['page_no'];
			}
		}

		return array(
			'layout'      => $layout,
			'reading'     => $reading,
			'panel_total' => $panelTotal,
			'page_count'  => count( $pages ),
			'pages'       => $pages,
			'panel_pages' => $panelPages,
		);
	}

	/**
	 * 頁構造のネーム（頁ごとのコマ数）に沿って配置計画を返す（頁境界を保つ）。
	 *
	 * `plan()` はコマ総数を一定数ずつ割るが、この関数はネームの頁（1 頁 = 1〜8 コマ等）をそのまま 1 頁として扱う。
	 *
	 * @param int[] $pageCounts 頁ごとのコマ数（1〜12）。
	 * @param array $options    layout / reading / rows / panels_per_page / format。
	 * @return array|\WP_Error
	 */
	public static function planFromPages( array $pageCounts, array $options = array() ) {
		$counts = array();
		foreach ( array_values( $pageCounts ) as $c ) {
			$c = (int) $c;
			if ( $c < 1 || $c > self::MAX_PANELS ) {
				return new \WP_Error( 'invalid_panel_count', '1 ページのコマ数は 1〜12 の範囲で指定してください。' );
			}
			$counts[] = $c;
		}
		if ( empty( $counts ) ) {
			return new \WP_Error( 'invalid_panel_count', 'コマ数は 1〜12 の範囲で指定してください。' );
		}
		$layout = self::resolveLayout( isset( $options['layout'] ) ? (string) $options['layout'] : self::LAYOUT_AUTO, $options );
		if ( is_wp_error( $layout ) ) {
			return $layout;
		}
		$reading  = self::resolveReading( $layout, isset( $options['reading'] ) ? (string) $options['reading'] : '' );
		$freeRows = array();
		if ( self::LAYOUT_FREE === $layout && self::hasRowSpec( $options ) ) {
			$freeRows = self::normalizeRows( $options['rows'] );
			if ( is_wp_error( $freeRows ) ) {
				return $freeRows;
			}
		}

		$pages  = array();
		$next   = 1;
		$pageNo = 0;
		foreach ( $counts as $count ) {
			++$pageNo;
			$rows     = self::rowsForPagedPage( $layout, $freeRows, $count );
			$numbers  = range( $next, $next + $count - 1 );
			$next    += $count;
			$pages[]  = self::buildPage( $pageNo, $rows, $numbers, $reading );
		}

		$panelPages = array();
		foreach ( $pages as $page ) {
			foreach ( $page['panels'] as $panel ) {
				$panelPages[ (int) $panel['no'] ] = (int) $page['page_no'];
			}
		}

		return array(
			'layout'      => $layout,
			'reading'     => $reading,
			'panel_total' => $next - 1,
			'page_count'  => count( $pages ),
			'pages'       => $pages,
			'panel_pages' => $panelPages,
		);
	}

	/**
	 * 規定のページサイズ（名前付き・`page_size` オプションで参照）。width=0 はレイアウト既定。
	 *
	 * @return array<string, array{width:int,height:int}>
	 */
	public static function pageSizes(): array {
		return array(
			'default'  => array(
				'width'  => 0,
				'height' => 0,
			),
			'tankobon' => array(
				'width'  => 1088,
				'height' => 1536,
			),
		);
	}

	/**
	 * ページ寸法（ピクセル）を返す。
	 *
	 * @param string $layout  レイアウト種別。
	 * @param array  $options width / height / format。
	 * @return array{width:int,height:int}
	 */
	public static function dimensions( string $layout, array $options = array() ): array {
		$resolved = self::resolveLayoutOrFallback( $layout, $options );
		switch ( $resolved ) {
			case self::LAYOUT_VERTICAL:
				$default = array(
					'width'  => 800,
					'height' => 1600,
				);
				break;
			case self::LAYOUT_4KOMA:
				// 4 コマは縦に並べる（各コマは新聞の 4 コマ漫画並みの横長長方形）。ページは 3:8 の縦長。
				// 720×2048 の 4 段・横長コマの比率は (720×0.94)/(2048×0.22) ≒ 1.50（3:2）。
				$default = array(
					'width'  => 720,
					'height' => 2048,
				);
				break;
			case self::LAYOUT_SINGLE:
				$default = array(
					'width'  => 768,
					'height' => 576,
				);
				break;
			case self::LAYOUT_FREE:
			default:
				$default = array(
					'width'  => 1024,
					'height' => 1024,
				);
				break;
		}

		// 規定サイズ（page_size）が指定されていれば、レイアウト既定を上書きする。
		$pageSize = isset( $options['page_size'] ) ? (string) $options['page_size'] : '';
		$sizes    = self::pageSizes();
		if ( '' !== $pageSize && isset( $sizes[ $pageSize ] ) && (int) $sizes[ $pageSize ]['width'] > 0 ) {
			$default = array(
				'width'  => (int) $sizes[ $pageSize ]['width'],
				'height' => (int) $sizes[ $pageSize ]['height'],
			);
		}

		$width  = isset( $options['width'] ) ? (int) $options['width'] : $default['width'];
		$height = isset( $options['height'] ) ? (int) $options['height'] : $default['height'];
		$raw    = array(
			'width'  => self::clampDimension( $width, $default['width'] ),
			'height' => self::clampDimension( $height, $default['height'] ),
		);

		$filtered = apply_filters( 'mangatica_art_studio_page_dimensions', $raw, $resolved, $options );
		if ( is_array( $filtered ) && isset( $filtered['width'], $filtered['height'] ) ) {
			$raw = array(
				'width'  => self::clampDimension( (int) $filtered['width'], $raw['width'] ),
				'height' => self::clampDimension( (int) $filtered['height'], $raw['height'] ),
			);
		}
		return $raw;
	}

	/**
	 * コマ画像の寸法（ピクセル）を返す。
	 *
	 * 4 コマはページのセル比率（3:2）に合わせた横長（768×512）を既定にする。
	 * コマ画像をセルの比率に合わせて生成し、合成時の cover 切り抜きで絵が欠けないようにする。
	 * layout の指定が無いときは従来どおり 512×512。
	 *
	 * @param array $options layout / panel_width / panel_height。
	 * @return array{width:int,height:int}
	 */
	public static function panelDimensions( array $options = array() ): array {
		$layout  = isset( $options['layout'] ) ? self::resolveLayout( (string) $options['layout'], $options ) : null;
		$default = array(
			'width'  => 512,
			'height' => 512,
		);
		if ( ! is_wp_error( $layout ) && self::LAYOUT_4KOMA === $layout ) {
			$default = array(
				'width'  => 768,
				'height' => 512,
			);
		}
		$width  = isset( $options['panel_width'] ) ? (int) $options['panel_width'] : $default['width'];
		$height = isset( $options['panel_height'] ) ? (int) $options['panel_height'] : $default['height'];
		$raw    = array(
			'width'  => self::clampDimension( $width, $default['width'] ),
			'height' => self::clampDimension( $height, $default['height'] ),
		);
		$filtered = apply_filters( 'mangatica_art_studio_panel_dimensions', $raw, $options );
		if ( is_array( $filtered ) && isset( $filtered['width'], $filtered['height'] ) ) {
			$raw = array(
				'width'  => self::clampDimension( (int) $filtered['width'], $raw['width'] ),
				'height' => self::clampDimension( (int) $filtered['height'], $raw['height'] ),
			);
		}
		return $raw;
	}

	/**
	 * コマ画像のアスペクト比を返す（寸法指定を使わないプロバイダ向け）。
	 *
	 * 4 コマはセル比率と同じ 3:2（横長）、それ以外は 1:1。
	 * 3:2 は画像プロバイダの標準アスペクト比（Google 等は dimensions の width/height を受け付けないため、
	 * 寸法指定が使えないプロバイダでも横長コマにできる比率を選ぶ）。
	 *
	 * @param string $layout レイアウト種別。
	 * @return string
	 */
	public static function panelAspectRatio( string $layout ): string {
		$resolved = self::resolveLayout( $layout, array() );
		return ( ! is_wp_error( $resolved ) && self::LAYOUT_4KOMA === $resolved ) ? '3:2' : '1:1';
	}

	/**
	 * ページ画像のアスペクト比を返す（寸法指定を使わないプロバイダ向け）。
	 *
	 * @param string $layout  レイアウト種別。
	 * @param array  $options format。
	 * @return string
	 */
	public static function aspectRatio( string $layout, array $options = array() ): string {
		switch ( self::resolveLayoutOrFallback( $layout, $options ) ) {
			case self::LAYOUT_VERTICAL:
				return '9:16';
			case self::LAYOUT_4KOMA:
				return '3:8';
			case self::LAYOUT_SINGLE:
				return '4:3';
			case self::LAYOUT_FREE:
			default:
				return '1:1';
		}
	}

	/**
	 * レイアウトの表示名を返す（プロンプト用）。
	 *
	 * @param string $layout レイアウト種別。
	 * @return string
	 */
	public static function layoutLabel( string $layout ): string {
		switch ( $layout ) {
			case self::LAYOUT_VERTICAL:
				return '縦読み（1列）';
			case self::LAYOUT_SINGLE:
				return '1コマ';
			case self::LAYOUT_FREE:
				return '自由レイアウト';
			case self::LAYOUT_4KOMA:
			default:
				return '4コマ（縦並び）';
		}
	}

	/**
	 * 読み順の表示名を返す（プロンプト用）。
	 *
	 * @param string $reading 読み順。
	 * @return string
	 */
	public static function readingLabel( string $reading ): string {
		switch ( $reading ) {
			case self::READING_LTR:
				return '左上から右下へ';
			case self::READING_TTB:
				return '上から下へ';
			case self::READING_RTL:
			default:
				return '右上から左下へ（日本の右開き）';
		}
	}

	/**
	 * 読み順を確定する。
	 *
	 * @param string $layout  レイアウト種別。
	 * @param string $reading 指定読み順（空なら既定）。
	 * @return string
	 */
	private static function resolveReading( string $layout, string $reading ): string {
		$reading = strtolower( trim( $reading ) );
		$allowed = array( self::READING_RTL, self::READING_LTR, self::READING_TTB );
		if ( in_array( $reading, $allowed, true ) ) {
			return $reading;
		}
		if ( self::LAYOUT_VERTICAL === $layout || self::LAYOUT_4KOMA === $layout ) {
			return self::READING_TTB;
		}
		if ( self::LAYOUT_SINGLE === $layout ) {
			return self::READING_LTR;
		}
		return self::READING_RTL;
	}

	/**
	 * 4 コマレイアウトの行構成を返す（縦に 1 列で並べる・各コマは横長長方形）。
	 *
	 * @param int $count そのページのコマ数（1〜4）。
	 * @return int[]
	 */
	private static function rowsFor4koma( int $count ): array {
		return array_fill( 0, max( 1, min( 4, $count ) ), 1 );
	}

	/**
	 * 頁構造の 1 頁分の行構成を返す。
	 *
	 * @param string $layout   確定レイアウト。
	 * @param int[]  $freeRows 自由レイアウトの行構成。
	 * @param int    $count    その頁のコマ数。
	 * @return int[]
	 */
	private static function rowsForPagedPage( string $layout, array $freeRows, int $count ): array {
		if ( self::LAYOUT_FREE === $layout && ! empty( $freeRows ) ) {
			$rows = self::trimRows( $freeRows, $count );
			$sum  = array_sum( $rows );
			if ( $sum < $count ) {
				$rows = array_merge( $rows, self::gridRows( $count - $sum ) );
			}
			return $rows;
		}
		if ( self::LAYOUT_FREE === $layout || self::LAYOUT_SINGLE === $layout ) {
			return self::gridRows( $count );
		}
		// 4koma / vertical は縦 1 列。
		return array_fill( 0, max( 1, $count ), 1 );
	}

	/**
	 * コマ数を 2 列の格子へ振り分ける行構成を返す（例: 4 → [2,2]、6 → [2,2,2]、3 → [2,1]）。
	 *
	 * @param int $count コマ数。
	 * @return int[]
	 */
	private static function gridRows( int $count ): array {
		$count  = max( 1, $count );
		$rows   = array();
		$remain = $count;
		while ( $remain > 0 ) {
			$take    = min( 2, $remain );
			$rows[]  = $take;
			$remain -= $take;
		}
		return $rows;
	}

	/**
	 * 自由レイアウトの行指定（rows）が渡されているかを判定する。
	 *
	 * 空・未指定のときは、コマ数に合わせた 2 列の格子で自動配置する。
	 *
	 * @param array $options オプション。
	 * @return bool
	 */
	private static function hasRowSpec( array $options ): bool {
		if ( ! isset( $options['rows'] ) ) {
			return false;
		}
		$rows = $options['rows'];
		if ( is_string( $rows ) ) {
			return '' !== trim( $rows );
		}
		if ( is_array( $rows ) ) {
			return ! empty( $rows );
		}
		return false;
	}

	/**
	 * 自由レイアウトの行指定を検証・正規化する。
	 *
	 * @param mixed $rows 行ごとのコマ数（配列、または "2,2" 等の文字列）。
	 * @return int[]|\WP_Error
	 */
	private static function normalizeRows( $rows ) {
		if ( is_string( $rows ) && '' !== trim( $rows ) ) {
			$parts = preg_split( '/[^0-9]+/', $rows );
			$rows  = array_values( array_filter( array_map( 'intval', is_array( $parts ) ? $parts : array() ) ) );
		}
		if ( ! is_array( $rows ) ) {
			$rows = array( 2, 2 );
		}
		$clean = array();
		foreach ( $rows as $value ) {
			$cells = (int) $value;
			if ( $cells < 1 || $cells > self::MAX_ROW_CELLS ) {
				return new \WP_Error( 'invalid_rows', '行ごとのコマ数は 1〜4 で指定してください。' );
			}
			$clean[] = $cells;
		}
		if ( empty( $clean ) || count( $clean ) > self::MAX_ROWS ) {
			return new \WP_Error( 'invalid_rows', '行数は 1〜6 で指定してください。' );
		}
		if ( array_sum( $clean ) > self::MAX_PANELS ) {
			return new \WP_Error( 'invalid_rows', '1 ページのコマ数は 12 以下にしてください。' );
		}
		return $clean;
	}

	/**
	 * 最後のページに合わせて行構成を縮める。
	 *
	 * @param int[] $rows  基準の行構成。
	 * @param int   $count そのページのコマ数。
	 * @return int[]
	 */
	private static function trimRows( array $rows, int $count ): array {
		$trimmed   = array();
		$remaining = $count;
		foreach ( $rows as $cells ) {
			if ( $remaining <= 0 ) {
				break;
			}
			$take = min( $cells, $remaining );
			if ( $take > 0 ) {
				$trimmed[] = $take;
				$remaining -= $take;
			}
		}
		if ( empty( $trimmed ) ) {
			$trimmed = array( max( 1, $count ) );
		}
		return $trimmed;
	}

	/**
	 * 1 ページ分の配置（正規化座標）を組み立てる。
	 *
	 * @param int    $pageNo       ページ番号。
	 * @param int[]  $rowCounts    行ごとのコマ数。
	 * @param int[]  $panelNumbers そのページのコマ番号（読み順）。
	 * @param string $reading      読み順。
	 * @return array
	 */
	private static function buildPage( int $pageNo, array $rowCounts, array $panelNumbers, string $reading ): array {
		$rowCount = max( 1, count( $rowCounts ) );
		$usableH  = 1.0 - ( 2 * self::MARGIN ) - ( max( 0, $rowCount - 1 ) * self::GUTTER );
		$rowH     = $usableH / $rowCount;
		$panels   = array();
		$index    = 0;

		foreach ( $rowCounts as $rowIndex => $cells ) {
			$cells   = max( 1, (int) $cells );
			$usableW = 1.0 - ( 2 * self::MARGIN ) - ( max( 0, $cells - 1 ) * self::GUTTER );
			$cellW   = $usableW / $cells;
			$y       = self::MARGIN + ( $rowIndex * ( $rowH + self::GUTTER ) );
			for ( $order = 0; $order < $cells; $order++ ) {
				if ( ! isset( $panelNumbers[ $index ] ) ) {
					break;
				}
				$colFromLeft = ( self::READING_RTL === $reading ) ? ( $cells - 1 - $order ) : $order;
				$x           = self::MARGIN + ( $colFromLeft * ( $cellW + self::GUTTER ) );
				$panels[]    = array(
					'no'    => (int) $panelNumbers[ $index ],
					'row'   => (int) $rowIndex,
					'order' => (int) $order,
					'cell'  => array(
						'x' => round( $x, 6 ),
						'y' => round( $y, 6 ),
						'w' => round( $cellW, 6 ),
						'h' => round( $rowH, 6 ),
					),
				);
				++$index;
			}
		}

		return array(
			'page_no'       => $pageNo,
			'rows'          => $rowCounts,
			'reading'       => $reading,
			'panels'        => $panels,
			'panel_numbers' => array_map( 'intval', array_column( $panels, 'no' ) ),
		);
	}

	/**
	 * レイアウトを解決する（不正時は 4koma として扱う・表示用）。
	 *
	 * @param string $layout  レイアウト種別。
	 * @param array  $options format。
	 * @return string
	 */
	private static function resolveLayoutOrFallback( string $layout, array $options = array() ): string {
		$resolved = self::resolveLayout( $layout, $options );
		return is_wp_error( $resolved ) ? self::LAYOUT_4KOMA : $resolved;
	}

	/**
	 * 寸法を 16 の倍数・256〜2048 に丸める。
	 *
	 * @param int $value   指定値。
	 * @param int $default 既定値。
	 * @return int
	 */
	private static function clampDimension( int $value, int $default ): int {
		if ( $value <= 0 ) {
			$value = $default;
		}
		$value = min( 2048, max( 256, $value ) );
		return (int) ( floor( $value / 16 ) * 16 );
	}
}

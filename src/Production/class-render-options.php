<?php
/**
 * Art Studio 作画の共通オプション・計画ヘルパー。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Layout\PageLayout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 作画ジョブの入力・エピソードオプションから、レイアウトや対象指定を安全に取り出す。
 */
final class RenderOptions {

	/**
	 * レイアウト計算へ渡すキー。
	 */
	private const LAYOUT_KEYS = array( 'layout', 'reading', 'rows', 'panels_per_page', 'format', 'width', 'height', 'panel_width', 'panel_height', 'page_size' );

	/**
	 * 作画・合成の対象指定キー。
	 */
	private const TARGET_KEYS = array( 'panel_no', 'panels', 'page_no', 'pages', 'regenerate', 'compose' );

	/**
	 * 入力からレイアウト用のオプションだけを取り出す。
	 *
	 * @param array $source 入力・オプション。
	 * @return array
	 */
	public static function layoutOptions( array $source ): array {
		$options = array();
		foreach ( self::LAYOUT_KEYS as $key ) {
			if ( array_key_exists( $key, $source ) && null !== $source[ $key ] && '' !== $source[ $key ] ) {
				$options[ $key ] = $source[ $key ];
			}
		}
		return $options;
	}

	/**
	 * 入力から対象指定（panel_no / pages / regenerate 等）だけを取り出す。
	 *
	 * @param array $source 入力・オプション。
	 * @return array
	 */
	public static function targetOptions( array $source ): array {
		$options = array();
		foreach ( self::TARGET_KEYS as $key ) {
			if ( array_key_exists( $key, $source ) ) {
				$options[ $key ] = $source[ $key ];
			}
		}
		return $options;
	}

	/**
	 * レイアウト計算と対象指定をまとめて取り出す（Pipeline の入力正規化用）。
	 *
	 * @param array $source 入力・オプション。
	 * @return array
	 */
	public static function jobInput( array $source ): array {
		return array_merge( self::layoutOptions( $source ), self::targetOptions( $source ) );
	}

	/**
	 * 計画からページを 1 件取得する。
	 *
	 * @param array $plan   計画。
	 * @param int   $pageNo ページ番号。
	 * @return array|null
	 */
	public static function findPage( array $plan, int $pageNo ): ?array {
		$pages = isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array();
		foreach ( $pages as $page ) {
			if ( is_array( $page ) && (int) ( $page['page_no'] ?? 0 ) === $pageNo ) {
				return $page;
			}
		}
		return null;
	}

	/**
	 * ネームのコマ配列を番号キーの正規化配列へ変換する。
	 *
	 * @param array $storyboardPanels ネームのコマ配列。
	 * @return array<int, array>
	 */
	public static function normalizePanels( array $storyboardPanels ): array {
		$panels = array();
		$index  = 0;
		foreach ( array_values( $storyboardPanels ) as $panel ) {
			++$index;
			$panel = is_array( $panel ) ? $panel : array();
			$names = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
			$panels[ $index ] = array(
				'no'          => $index,
				'composition' => isset( $panel['composition'] ) ? (string) $panel['composition'] : (string) ( $panel['description'] ?? '' ),
				'dialogue'    => isset( $panel['dialogue'] ) ? (string) $panel['dialogue'] : '',
				'characters'  => array_values( array_filter( array_map( 'strval', $names ) ) ),
			);
		}
		return $panels;
	}

	/**
	 * 正の整数リストへ正規化する（空なら空配列）。
	 *
	 * @param mixed $value 入力（int / 配列 / カンマ区切り文字列）。
	 * @return int[]
	 */
	public static function intList( $value ): array {
		if ( null === $value || '' === $value ) {
			return array();
		}
		if ( is_string( $value ) ) {
			$parts = preg_split( '/[^0-9]+/', $value );
			$value = is_array( $parts ) ? $parts : array();
		}
		if ( ! is_array( $value ) ) {
			$value = array( $value );
		}
		$list = array();
		foreach ( $value as $item ) {
			$n = (int) $item;
			if ( $n > 0 ) {
				$list[ $n ] = $n;
			}
		}
		return array_values( $list );
	}

	/**
	 * ネームが頁構造（`pages`）を持つか。
	 *
	 * @param array $storyboard ネーム。
	 * @return bool
	 */
	public static function isPaged( array $storyboard ): bool {
		return isset( $storyboard['pages'] ) && is_array( $storyboard['pages'] ) && ! empty( $storyboard['pages'] );
	}

	/**
	 * ネームの頁配列（`[ { page_no, panels } ]`）を返す（`pages` が無ければ `panels` を 1 頁として扱う）。
	 *
	 * @param array $storyboard ネーム。
	 * @return array[]
	 */
	public static function storyboardPages( array $storyboard ): array {
		if ( self::isPaged( $storyboard ) ) {
			$pages = array();
			$index = 0;
			foreach ( $storyboard['pages'] as $page ) {
				++$index;
				$pages[] = array(
					'page_no' => ( is_array( $page ) && isset( $page['page_no'] ) ) ? max( 1, (int) $page['page_no'] ) : $index,
					'panels'  => ( is_array( $page ) && isset( $page['panels'] ) && is_array( $page['panels'] ) ) ? array_values( $page['panels'] ) : array(),
				);
			}
			return $pages;
		}
		if ( isset( $storyboard['panels'] ) && is_array( $storyboard['panels'] ) ) {
			return array(
				array(
					'page_no' => 1,
					'panels'  => array_values( $storyboard['panels'] ),
				),
			);
		}
		return array();
	}

	/**
	 * ネームのコマを全頁から平坦化して返す。
	 *
	 * @param array $storyboard ネーム。
	 * @return array
	 */
	public static function storyboardPanels( array $storyboard ): array {
		$flat = array();
		foreach ( self::storyboardPages( $storyboard ) as $page ) {
			foreach ( $page['panels'] as $panel ) {
				$flat[] = $panel;
			}
		}
		return $flat;
	}

	/**
	 * ネームから作画計画を返す（頁構造なら頁境界を保ち、フラットなら従来どおり）。
	 *
	 * @param array $storyboard    ネーム。
	 * @param array $layoutOptions レイアウト指定。
	 * @return array|\WP_Error
	 */
	public static function plan( array $storyboard, array $layoutOptions ) {
		$pages  = self::storyboardPages( $storyboard );
		$counts = array();
		foreach ( $pages as $page ) {
			$counts[] = count( $page['panels'] );
		}
		if ( count( $counts ) > 1 ) {
			return PageLayout::planFromPages( $counts, $layoutOptions );
		}
		$total = (int) array_sum( $counts );
		if ( $total < 1 ) {
			return new \WP_Error( 'invalid_panel_count', 'コマ数は 1〜12 の範囲で指定してください。' );
		}
		return PageLayout::plan( $total, $layoutOptions );
	}
}

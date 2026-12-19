<?php
/**
 * Art Studio 作画の共通オプション・計画ヘルパー。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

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
	private const LAYOUT_KEYS = array( 'layout', 'reading', 'rows', 'panels_per_page', 'format', 'width', 'height', 'panel_width', 'panel_height' );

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
}

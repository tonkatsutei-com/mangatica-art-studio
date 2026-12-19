<?php
/**
 * 視覚的編集の上書き（コマ位置・吹き出し位置）の検証と適用（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Layout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * コマ位置（ページ内の正規化座標）と吹き出し位置（コマ内の正規化座標）の上書きを扱う（EXT-A05 視覚的編集）。
 *
 * - 座標は 0〜1 の正規化値。コマの上書きはページ基準、吹き出しの上書きはコマ基準。
 * - 上書きが無いコマ・吹き出しは PageLayout / Lettering の既定値を使う。
 * - 保存値は読み出し時にも normalize() で検証し、壊れた値は捨てる（合成を止めない）。
 */
final class LayoutOverrides {

	/**
	 * 上書きできる最小の大きさ（正規化・5%）。
	 */
	public const MIN_SIZE = 0.05;

	/**
	 * 座標の丸め桁数。
	 */
	public const PRECISION = 4;

	/**
	 * 位置・大きさ（x / y / w / h）を検証・正規化する。
	 *
	 * @param mixed $value 入力（配列）。
	 * @return array{x:float,y:float,w:float,h:float}|\WP_Error
	 */
	public static function normalizeBox( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'invalid_layout', '位置の指定が不正です。' );
		}
		$clean = array();
		foreach ( array( 'x', 'y', 'w', 'h' ) as $key ) {
			if ( ! array_key_exists( $key, $value ) || ! is_numeric( $value[ $key ] ) ) {
				return new \WP_Error( 'invalid_layout', '位置は数値（x / y / w / h）で指定してください。' );
			}
			$clean[ $key ] = (float) $value[ $key ];
		}
		foreach ( $clean as $number ) {
			if ( ! is_finite( $number ) ) {
				return new \WP_Error( 'invalid_layout', '位置の指定が不正です。' );
			}
		}
		if ( $clean['x'] < 0.0 || $clean['y'] < 0.0 || $clean['x'] > 1.0 || $clean['y'] > 1.0 ) {
			return new \WP_Error( 'invalid_layout', '位置は 0〜1 の範囲で指定してください。' );
		}
		if ( $clean['w'] < self::MIN_SIZE || $clean['h'] < self::MIN_SIZE ) {
			return new \WP_Error( 'invalid_layout', '幅と高さは 5% 以上にしてください。' );
		}
		// ページ（またはコマ）の外へはみ出す場合は収まるよう切り詰める。
		$clean['w'] = min( $clean['w'], 1.0 - $clean['x'] );
		$clean['h'] = min( $clean['h'], 1.0 - $clean['y'] );
		if ( $clean['w'] < self::MIN_SIZE || $clean['h'] < self::MIN_SIZE ) {
			return new \WP_Error( 'invalid_layout', '位置と大きさが範囲を超えています。' );
		}
		foreach ( $clean as $key => $number ) {
			$clean[ $key ] = round( $number, self::PRECISION );
		}
		return $clean;
	}

	/**
	 * コマの位置（ページ基準）を検証・正規化する（normalizeBox と同じ規則）。
	 *
	 * @param mixed $value 入力（配列）。
	 * @return array{x:float,y:float,w:float,h:float}|\WP_Error
	 */
	public static function normalizeCell( $value ) {
		return self::normalizeBox( $value );
	}

	/**
	 * 上書きの構造を正規化する（未知のキー・不正な値は捨てる）。
	 *
	 * 構造: `panels[page_no][panel_no] = {x,y,w,h}`（ページ基準）、
	 * `lettering[panel_no] = {x,y,w,h}`（コマ基準）。
	 *
	 * @param mixed $overrides 生の上書き。
	 * @return array{panels:array,lettering:array}
	 */
	public static function normalize( $overrides ): array {
		$out = array(
			'panels'    => array(),
			'lettering' => array(),
		);
		if ( ! is_array( $overrides ) ) {
			return $out;
		}
		$panels = isset( $overrides['panels'] ) && is_array( $overrides['panels'] ) ? $overrides['panels'] : array();
		foreach ( $panels as $pageKey => $page ) {
			$pageNo = (int) $pageKey;
			if ( $pageNo <= 0 || ! is_array( $page ) ) {
				continue;
			}
			foreach ( $page as $panelKey => $cell ) {
				$panelNo = (int) $panelKey;
				if ( $panelNo <= 0 ) {
					continue;
				}
				$clean = self::normalizeBox( $cell );
				if ( is_wp_error( $clean ) ) {
					continue;
				}
				$out['panels'][ (string) $pageNo ][ (string) $panelNo ] = $clean;
			}
		}
		$lettering = isset( $overrides['lettering'] ) && is_array( $overrides['lettering'] ) ? $overrides['lettering'] : array();
		foreach ( $lettering as $panelKey => $box ) {
			$panelNo = (int) $panelKey;
			if ( $panelNo <= 0 ) {
				continue;
			}
			$clean = self::normalizeBox( $box );
			if ( is_wp_error( $clean ) ) {
				continue;
			}
			$out['lettering'][ (string) $panelNo ] = $clean;
		}
		return $out;
	}

	/**
	 * 計画（PageLayout::plan）へ上書きを適用した新しい計画を返す（元の計画は変更しない）。
	 *
	 * @param array $plan      計画。
	 * @param array $overrides 正規化済みの上書き。
	 * @return array 上書き適用後の計画（上書きしたコマには `overridden => true` を付す）。
	 */
	public static function applyToPlan( array $plan, array $overrides ): array {
		$overrides = self::normalize( $overrides );
		$pages     = isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array();
		foreach ( $pages as $pageIndex => $page ) {
			$pageNo = (int) ( $page['page_no'] ?? 0 );
			if ( $pageNo <= 0 || ! isset( $page['panels'] ) || ! is_array( $page['panels'] ) ) {
				continue;
			}
			foreach ( $page['panels'] as $panelIndex => $panel ) {
				$panelNo = (int) ( $panel['no'] ?? 0 );
				if ( $panelNo <= 0 ) {
					continue;
				}
				$cell = $overrides['panels'][ (string) $pageNo ][ (string) $panelNo ] ?? null;
				if ( ! is_array( $cell ) ) {
					continue;
				}
				$pages[ $pageIndex ]['panels'][ $panelIndex ]['cell']       = $cell;
				$pages[ $pageIndex ]['panels'][ $panelIndex ]['overridden'] = true;
			}
		}
		$plan['pages'] = $pages;
		return $plan;
	}

	/**
	 * 計画のコマの実効的な位置（上書きがあれば上書き、なければ計画の既定）を返す。
	 *
	 * @param array $plan      計画。
	 * @param array $overrides 上書き。
	 * @param int   $pageNo    ページ番号。
	 * @param int   $panelNo   コマ番号。
	 * @return array{x:float,y:float,w:float,h:float}|null
	 */
	public static function cellFor( array $plan, array $overrides, int $pageNo, int $panelNo ): ?array {
		$overrides = self::normalize( $overrides );
		if ( isset( $overrides['panels'][ (string) $pageNo ][ (string) $panelNo ] ) ) {
			return $overrides['panels'][ (string) $pageNo ][ (string) $panelNo ];
		}
		$pages = isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array();
		foreach ( $pages as $page ) {
			if ( (int) ( $page['page_no'] ?? 0 ) !== $pageNo ) {
				continue;
			}
			foreach ( isset( $page['panels'] ) && is_array( $page['panels'] ) ? $page['panels'] : array() as $panel ) {
				if ( (int) ( $panel['no'] ?? 0 ) === $panelNo && isset( $panel['cell'] ) && is_array( $panel['cell'] ) ) {
					return array(
						'x' => (float) ( $panel['cell']['x'] ?? 0 ),
						'y' => (float) ( $panel['cell']['y'] ?? 0 ),
						'w' => (float) ( $panel['cell']['w'] ?? 1 ),
						'h' => (float) ( $panel['cell']['h'] ?? 1 ),
					);
				}
			}
		}
		return null;
	}
}

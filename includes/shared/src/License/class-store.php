<?php
/**
 * ライセンスの保存（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\License;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ライセンスキーと検証結果を**ネットワーク単位**（`*_site_option`）で
 * **製品ごとに別キー**で保存する（PLAN §14「クライアント・サイト・更新」）。
 *
 * キー例: 製品 `art-studio` → オプション名 `mangatica_art_studio_license`。
 */
final class Store {

	/**
	 * オプション名の接頭辞。
	 */
	public const OPTION_PREFIX = 'mangatica_';

	/**
	 * オプション名の接尾辞。
	 */
	public const OPTION_SUFFIX = '_license';

	/**
	 * 製品のオプション名を返す。
	 *
	 * @param string $product 製品 slug。
	 * @return string
	 */
	public static function optionName( string $product ): string {
		return self::OPTION_PREFIX . str_replace( '-', '_', $product ) . self::OPTION_SUFFIX;
	}

	/**
	 * 保存済みデータを取得する。
	 *
	 * @param string $product 製品 slug。
	 * @return array
	 */
	public static function get( string $product ): array {
		$value = get_site_option( self::optionName( $product ), array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * 保存する（network 単位）。
	 *
	 * @param string $product 製品 slug。
	 * @param array  $data    データ。
	 * @return bool
	 */
	public static function save( string $product, array $data ): bool {
		return (bool) update_site_option( self::optionName( $product ), $data );
	}

	/**
	 * 削除する。
	 *
	 * @param string $product 製品 slug。
	 * @return bool
	 */
	public static function clear( string $product ): bool {
		return (bool) delete_site_option( self::optionName( $product ) );
	}

	/**
	 * ライセンスキーをマスクする（画面・ログへ生の値を出さない）。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @return string
	 */
	public static function mask( string $licenseId ): string {
		$licenseId = trim( $licenseId );
		$length    = strlen( $licenseId );
		if ( '' === $licenseId ) {
			return '';
		}
		if ( $length <= 8 ) {
			return str_repeat( '*', $length );
		}
		return substr( $licenseId, 0, 4 ) . str_repeat( '*', max( 4, $length - 8 ) ) . substr( $licenseId, -4 );
	}
}

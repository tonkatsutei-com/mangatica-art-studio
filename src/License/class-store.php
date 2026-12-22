<?php
/**
 * ライセンスの保存（Art Studio 用ラッパー）。
 *
 * 実体は共通ライブラリ `shared/src/License`（Mangatica\Shared\License\Store）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\License;

use Mangatica\Shared\License\Store as SharedStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ライセンスキーと検証結果を**ネットワーク単位**（`*_site_option`）で
 * **製品ごとに別キー**で保存する（キー例: 製品 `art-studio` → `mangatica_art_studio_license`）。
 */
final class Store {

	public const OPTION_PREFIX = SharedStore::OPTION_PREFIX;
	public const OPTION_SUFFIX = SharedStore::OPTION_SUFFIX;

	/**
	 * 製品のオプション名を返す。
	 *
	 * @param string $product 製品 slug。
	 * @return string
	 */
	public static function optionName( string $product ): string {
		return SharedStore::optionName( $product );
	}

	/**
	 * 保存済みデータを取得する。
	 *
	 * @param string $product 製品 slug。
	 * @return array
	 */
	public static function get( string $product ): array {
		return SharedStore::get( $product );
	}

	/**
	 * 保存する（network 単位）。
	 *
	 * @param string $product 製品 slug。
	 * @param array  $data    データ。
	 * @return bool
	 */
	public static function save( string $product, array $data ): bool {
		return SharedStore::save( $product, $data );
	}

	/**
	 * 削除する。
	 *
	 * @param string $product 製品 slug。
	 * @return bool
	 */
	public static function clear( string $product ): bool {
		return SharedStore::clear( $product );
	}

	/**
	 * ライセンスキーをマスクする（画面・ログへ生の値を出さない）。
	 *
	 * @param string $licenseId ライセンスキー。
	 * @return string
	 */
	public static function mask( string $licenseId ): string {
		return SharedStore::mask( $licenseId );
	}
}

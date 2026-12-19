<?php
/**
 * Art Studio のサイト設定。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\System;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Art Studio の設定を読み書きする（サイト単位）。
 *
 * - 保存先: オプション `mangatica_art_studio_settings`（autoload なし）。
 * - 既定値: 文字合成を行う（同梱の Noto Sans JP を使用）。
 */
final class Settings {

	/**
	 * オプション名。
	 */
	public const OPTION = 'mangatica_art_studio_settings';

	/**
	 * 既定値。
	 */
	public const DEFAULTS = array(
		'lettering_enabled' => true,
	);

	/**
	 * すべての設定を返す（既定値とマージ）。
	 *
	 * @return array
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array_merge( self::DEFAULTS, $stored );
	}

	/**
	 * 文字合成（吹き出しと文字）を有効にするか（既定 true）。
	 *
	 * @return bool
	 */
	public static function isLetteringEnabled(): bool {
		$all = self::all();
		return ! empty( $all['lettering_enabled'] );
	}

	/**
	 * 設定を保存する（指定したキーだけを更新する）。
	 *
	 * @param array $input 変更するキー（lettering_enabled）。
	 * @return bool
	 */
	public static function update( array $input ): bool {
		$current = self::all();
		if ( array_key_exists( 'lettering_enabled', $input ) ) {
			$current['lettering_enabled'] = ! empty( $input['lettering_enabled'] );
		}
		return (bool) update_option( self::OPTION, $current, false );
	}
}

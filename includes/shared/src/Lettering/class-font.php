<?php
/**
 * 文字合成で使うフォントの解決（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\Lettering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 同梱フォント・フィルタで指定されたフォントの解決を行う。
 *
 * 各プラグインは自分のディレクトリ（resources/fonts/）を base として渡す。
 * 同梱フォントは「やさしさアンチック」（`07YasashisaAntique.otf`・IPA Font License v1.0 / M+ FONTS LICENSE）。
 */
final class Font {

	/**
	 * 同梱フォントの相対パス（プラグインディレクトリ基準）。
	 */
	public const BUNDLED_RELATIVE = 'resources/fonts/07YasashisaAntique.otf';

	/**
	 * 使用するフォントの絶対パスを返す（フィルタ → 同梱フォント。無ければ空文字）。
	 *
	 * @param string $baseDir    プラグインのディレクトリ（末尾スラッシュ付き）。
	 * @param string $filterName フィルタ名（例: mangatica_font_path）。
	 * @return string
	 */
	public static function resolve( string $baseDir, string $filterName ): string {
		$path = self::valid( trim( (string) apply_filters( $filterName, '' ) ) );
		if ( '' !== $path ) {
			return $path;
		}
		return self::bundled( $baseDir );
	}

	/**
	 * フォントの由来を返す（custom = フィルタ指定 / bundled = 同梱 / none = なし）。
	 *
	 * @param string $baseDir    プラグインのディレクトリ（末尾スラッシュ付き）。
	 * @param string $filterName フィルタ名。
	 * @return string
	 */
	public static function source( string $baseDir, string $filterName ): string {
		$custom = self::valid( trim( (string) apply_filters( $filterName, '' ) ) );
		if ( '' !== $custom ) {
			return 'custom';
		}
		return '' !== self::bundled( $baseDir ) ? 'bundled' : 'none';
	}

	/**
	 * 同梱フォントの絶対パスを返す（無ければ空文字）。
	 *
	 * @param string $baseDir  プラグインのディレクトリ（末尾スラッシュ付き）。
	 * @param string $relative 相対パス。
	 * @return string
	 */
	public static function bundled( string $baseDir, string $relative = self::BUNDLED_RELATIVE ): string {
		return self::valid( $baseDir . ltrim( $relative, '/' ) );
	}

	/**
	 * フォントとして使えるパスか確かめる（.ttf / .otf の読み取り可能なファイル）。
	 *
	 * @param string $path パス。
	 * @return string 使える場合はパス、無ければ空文字。
	 */
	public static function valid( string $path ): string {
		if ( '' === $path || ! is_readable( $path ) || ! is_file( $path ) ) {
			return '';
		}
		if ( ! preg_match( '/\.(ttf|otf)$/i', $path ) ) {
			return '';
		}
		return $path;
	}
}

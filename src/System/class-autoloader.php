<?php
/**
 * Mangatica Art Studio オートローダー。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\System;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 名前空間 Mangatica\ArtStudio\ を src/ 配下の class-*.php へ解決する。
 */
class Autoloader {

	/**
	 * 名前空間プレフィックス。
	 */
	private const PREFIX = 'Mangatica\\ArtStudio\\';

	/**
	 * オートローダーを登録する。
	 *
	 * @return void
	 */
	public static function register(): void {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * クラス名からファイルを解決して読み込む。
	 *
	 * @param string $class 完全修飾クラス名。
	 * @return void
	 */
	public static function load( string $class ): void {
		$base         = defined( 'MANGATICA_ART_STUDIO_PLUGIN_DIR' ) ? MANGATICA_ART_STUDIO_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$sharedPrefix = 'Mangatica\\Shared\\';
		if ( 0 === strpos( $class, $sharedPrefix ) ) {
			$relative = substr( $class, strlen( $sharedPrefix ) );
			$parts    = explode( '\\', $relative );
			$short    = (string) array_pop( $parts );
			if ( '' === $short ) {
				return;
			}
			$dir  = empty( $parts ) ? '' : implode( '/', $parts ) . '/';
			$file = $base . 'includes/shared/src/' . $dir . 'class-' . self::kebab( $short ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
			return;
		}
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}
		$relative = substr( $class, strlen( self::PREFIX ) );
		$parts    = explode( '\\', $relative );
		$short    = (string) array_pop( $parts );
		if ( '' === $short ) {
			return;
		}
		$dir  = empty( $parts ) ? '' : implode( '/', $parts ) . '/';
		$file = $base . 'src/' . $dir . 'class-' . self::kebab( $short ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * CamelCase を kebab-case へ変換する（例: PageRenderer → page-renderer）。
	 *
	 * @param string $name クラス短名。
	 * @return string
	 */
	private static function kebab( string $name ): string {
		$kebab = preg_replace( '/(?<!^)[A-Z]/', '-$0', $name );
		return strtolower( (string) $kebab );
	}
}

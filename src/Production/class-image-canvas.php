<?php
/**
 * ページ合成の画像処理（GD・Art Studio 用ラッパー）。
 *
 * 実体は共通ライブラリ `shared/src/Graphics`（Mangatica\Shared\Graphics\Canvas）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\Shared\Graphics\Canvas;
use Mangatica\Storage\PrivateStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 非公開ストレージの画像を読み込み、ページキャンバスへコマを描画する。
 *
 * GD が必要（呼び出し側で関数の有無を確認する）。画像は必ず解放する。
 */
final class ImageCanvas {

	/**
	 * 非公開ストレージの画像を読み込む。
	 *
	 * @param string $key 非公開ストレージキー。
	 * @return array{image:\GdImage,width:int,height:int}|\WP_Error
	 */
	public static function load( string $key ) {
		$path = PrivateStorage::pathForKey( $key );
		if ( null === $path ) {
			return new \WP_Error( 'image_missing', '画像ファイルが見つかりません。' );
		}
		$bytes = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読めない場合は WP_Error にする。
		if ( false === $bytes ) {
			return new \WP_Error( 'image_read_failed', '画像ファイルを読み込めませんでした。' );
		}
		return Canvas::loadBytes( (string) $bytes );
	}

	/**
	 * 白背景のキャンバスを作る。
	 *
	 * @param int $width  幅。
	 * @param int $height 高さ。
	 * @return \GdImage
	 */
	public static function newCanvas( int $width, int $height ) {
		return Canvas::newCanvas( $width, $height );
	}

	/**
	 * ページ内の正規化セル座標をピクセル矩形へ変換する。
	 *
	 * @param array $cell   正規化座標（x / y / w / h）。
	 * @param int   $width  ページ幅。
	 * @param int   $height ページ高。
	 * @return array{x:int,y:int,w:int,h:int}
	 */
	public static function pixelRect( array $cell, int $width, int $height ): array {
		return Canvas::pixelRect( $cell, $width, $height );
	}

	/**
	 * ページ内の全コマのピクセル矩形を返す（コマ番号キー）。
	 *
	 * @param array $page   ページ配置。
	 * @param int   $width  ページ幅。
	 * @param int   $height ページ高。
	 * @return array<int,array{x:int,y:int,w:int,h:int}>
	 */
	public static function pixelRects( array $page, int $width, int $height ): array {
		return Canvas::pixelRects( $page, $width, $height );
	}

	/**
	 * 画像を指定矩形へ「cover」方式で描画する（縦横比を保ち中央で切り抜く）。
	 *
	 * @param \GdImage $canvas 描画先。
	 * @param \GdImage $src    元画像。
	 * @param int      $srcW   元画像の幅。
	 * @param int      $srcH   元画像の高さ。
	 * @param array    $rect   描画先矩形（x / y / w / h）。
	 * @return void
	 */
	public static function drawCover( $canvas, $src, int $srcW, int $srcH, array $rect ): void {
		Canvas::drawCover( $canvas, $src, $srcW, $srcH, $rect );
	}

	/**
	 * コマの枠線を描画する。
	 *
	 * @param \GdImage $canvas キャンバス。
	 * @param array    $rect   矩形（x / y / w / h）。
	 * @return void
	 */
	public static function drawBorder( $canvas, array $rect ): void {
		Canvas::drawBorder( $canvas, $rect, 2 );
	}

	/**
	 * 画像を PNG バイト列へ書き出す。
	 *
	 * @param \GdImage $image 画像。
	 * @return string
	 */
	public static function pngBytes( $image ): string {
		return Canvas::pngBytes( $image, 6 );
	}

	/**
	 * 画像リソースを解放する（GD オブジェクトを渡す）。
	 *
	 * @param mixed $image 画像。
	 * @return void
	 */
	public static function destroy( $image ): void {
		Canvas::destroy( $image );
	}
}

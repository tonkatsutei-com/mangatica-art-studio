<?php
/**
 * ページ合成の画像処理（GD）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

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
		if ( false === $bytes || '' === $bytes ) {
			return new \WP_Error( 'image_read_failed', '画像ファイルを読み込めませんでした。' );
		}
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 不正画像は false で判定する。
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return new \WP_Error( 'invalid_image', '画像として読み込めません。' );
		}
		$image = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読み込めない場合は WP_Error にする。
		if ( false === $image ) {
			return new \WP_Error( 'invalid_image', '画像として読み込めません。' );
		}
		return array(
			'image'  => $image,
			'width'  => (int) $info[0],
			'height' => (int) $info[1],
		);
	}

	/**
	 * 白背景のキャンバスを作る。
	 *
	 * @param int $width  幅。
	 * @param int $height 高さ。
	 * @return \GdImage
	 */
	public static function newCanvas( int $width, int $height ) {
		$canvas = imagecreatetruecolor( max( 1, $width ), max( 1, $height ) );
		$white  = imagecolorallocate( $canvas, 255, 255, 255 );
		imagefilledrectangle( $canvas, 0, 0, $width - 1, $height - 1, $white );
		return $canvas;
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
		$x  = (int) round( (float) ( $cell['x'] ?? 0 ) * $width );
		$y  = (int) round( (float) ( $cell['y'] ?? 0 ) * $height );
		$w  = max( 1, (int) round( (float) ( $cell['w'] ?? 1 ) * $width ) );
		$h  = max( 1, (int) round( (float) ( $cell['h'] ?? 1 ) * $height ) );
		$x  = max( 0, min( $x, $width - 1 ) );
		$y  = max( 0, min( $y, $height - 1 ) );
		$w  = min( $w, $width - $x );
		$h  = min( $h, $height - $y );
		return array(
			'x' => $x,
			'y' => $y,
			'w' => max( 1, $w ),
			'h' => max( 1, $h ),
		);
	}

	/**
	 * ページ内の全コマのピクセル矩形を返す（コマ番号キー）。
	 *
	 * @param array $page   ページ配置。
	 * @param int   $width  ページ幅。
	 * @param int   $height ページ高。
	 * @return array<int, array{x:int,y:int,w:int,h:int}>
	 */
	public static function pixelRects( array $page, int $width, int $height ): array {
		$rects = array();
		$items = isset( $page['panels'] ) && is_array( $page['panels'] ) ? $page['panels'] : array();
		foreach ( $items as $panel ) {
			if ( ! is_array( $panel ) || ! isset( $panel['no'], $panel['cell'] ) ) {
				continue;
			}
			$rects[ (int) $panel['no'] ] = self::pixelRect( (array) $panel['cell'], $width, $height );
		}
		return $rects;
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
		$dw = max( 1, (int) $rect['w'] );
		$dh = max( 1, (int) $rect['h'] );
		$dx = (int) $rect['x'];
		$dy = (int) $rect['y'];
		if ( $srcW <= 0 || $srcH <= 0 ) {
			return;
		}
		$scale = max( $dw / $srcW, $dh / $srcH );
		$cropW = max( 1.0, $dw / $scale );
		$cropH = max( 1.0, $dh / $scale );
		$srcX  = max( 0.0, ( $srcW - $cropW ) / 2 );
		$srcY  = max( 0.0, ( $srcH - $cropH ) / 2 );
		imagecopyresampled(
			$canvas,
			$src,
			$dx,
			$dy,
			(int) round( $srcX ),
			(int) round( $srcY ),
			$dw,
			$dh,
			(int) round( $cropW ),
			(int) round( $cropH )
		);
	}

	/**
	 * コマの枠線を描画する。
	 *
	 * @param \GdImage $canvas キャンバス。
	 * @param array    $rect   矩形（x / y / w / h）。
	 * @return void
	 */
	public static function drawBorder( $canvas, array $rect ): void {
		$black = imagecolorallocate( $canvas, 0, 0, 0 );
		if ( function_exists( 'imagesetthickness' ) ) {
			imagesetthickness( $canvas, 2 );
		}
		imagerectangle(
			$canvas,
			(int) $rect['x'],
			(int) $rect['y'],
			(int) ( $rect['x'] + $rect['w'] - 1 ),
			(int) ( $rect['y'] + $rect['h'] - 1 ),
			$black
		);
		if ( function_exists( 'imagesetthickness' ) ) {
			imagesetthickness( $canvas, 1 );
		}
	}

	/**
	 * 画像を PNG バイト列へ書き出す。
	 *
	 * @param \GdImage $image 画像。
	 * @return string
	 */
	public static function pngBytes( $image ): string {
		ob_start();
		imagepng( $image, null, 6 );
		$bytes = ob_get_clean();
		return is_string( $bytes ) ? $bytes : '';
	}

	/**
	 * 画像リソースを解放する（GD オブジェクトを渡す）。
	 *
	 * @param mixed $image 画像。
	 * @return void
	 */
	public static function destroy( $image ): void {
		if ( is_object( $image ) && function_exists( 'imagedestroy' ) ) {
			@imagedestroy( $image ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- PHP 8 の GdImage は GC が解放する。
		}
	}
}

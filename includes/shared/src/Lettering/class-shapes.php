<?php
/**
 * 吹き出しの形（楕円・角丸の長方形・ギザギザ）の共通部品（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\Lettering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 文字量・感情に応じた吹き出しの形の選択・描画・縁までの距離計算を扱う。
 */
final class Shapes {

	public const ELLIPSE = 'ellipse';
	public const ROUND   = 'round';
	public const BURST   = 'burst';

	/**
	 * 吹き出しの形を文字量と感情から選ぶ。
	 *
	 * - 短い叫び（12 文字以内で「！」を含む）: ギザギザ（burst）
	 * - 短いセリフ（5 文字以内）: 楕円（ellipse）
	 * - それ以外（長いセリフ）: 角丸の長方形（round）
	 *
	 * @param string $text セリフ。
	 * @return string ellipse / round / burst
	 */
	public static function choose( string $text ): string {
		$length = mb_strlen( $text, 'UTF-8' );
		if ( $length <= 12 && preg_match( '/[!！]/u', $text ) ) {
			return self::BURST;
		}
		if ( $length <= 5 ) {
			return self::ELLIPSE;
		}
		return self::ROUND;
	}

	/**
	 * 吹き出しの形を白で塗り、黒で縁取る。
	 *
	 * @param resource|\GdImage $image   画像。
	 * @param string            $shape   形（ellipse / round / burst）。
	 * @param float             $cx      中心 X。
	 * @param float             $cy      中心 Y。
	 * @param float             $halfW   半径 X。
	 * @param float             $halfH   半径 Y。
	 * @param int               $line    縁の太さ（px）。
	 * @param int               $white   白の色番号。
	 * @param int               $black   黒の色番号。
	 * @param array             $options burst_scale（外側の倍率・既定 1.16）/ burst_inner（内側の倍率・既定 0.86）。
	 * @return void
	 */
	public static function draw( $image, string $shape, float $cx, float $cy, float $halfW, float $halfH, int $line, int $white, int $black, array $options = array() ): void {
		if ( self::ROUND === $shape ) {
			$r   = min( max( 8.0, min( $halfW, $halfH ) * 0.45 ), $halfW, $halfH );
			$pts = self::roundRectPoints( $cx, $cy, $halfW, $halfH, $r );
			imagefilledpolygon( $image, self::flattenPoints( $pts ), $white );
			self::strokePolygon( $image, $pts, $line, $black );
			return;
		}
		if ( self::BURST === $shape ) {
			$scale = isset( $options['burst_scale'] ) ? max( 0.5, (float) $options['burst_scale'] ) : 1.16;
			$inner = isset( $options['burst_inner'] ) ? max( 0.4, min( 0.99, (float) $options['burst_inner'] ) ) : 0.86;
			$pts   = array();
			$ax    = $halfW * $scale;
			$ay    = $halfH * $scale;
			$axIn  = $halfW * $inner;
			$ayIn  = $halfH * $inner;
			$n     = 12;
			for ( $i = 0; $i < ( $n * 2 ); $i++ ) {
				$a     = ( -M_PI / 2 ) + ( ( M_PI * $i ) / $n );
				$outer = ( 0 === ( $i % 2 ) );
				$pts[] = array(
					$cx + ( ( $outer ? $ax : $axIn ) * cos( $a ) ),
					$cy + ( ( $outer ? $ay : $ayIn ) * sin( $a ) ),
				);
			}
			imagefilledpolygon( $image, self::flattenPoints( $pts ), $white );
			self::strokePolygon( $image, $pts, $line, $black );
			return;
		}
		$cxInt = (int) round( $cx );
		$cyInt = (int) round( $cy );
		$w     = (int) round( $halfW * 2 );
		$h     = (int) round( $halfH * 2 );
		imagefilledellipse( $image, $cxInt, $cyInt, $w, $h, $white );
		for ( $i = 0; $i < $line; $i++ ) {
			imageellipse( $image, $cxInt, $cyInt, $w + ( 2 * $i ), $h + ( 2 * $i ), $black );
		}
	}

	/**
	 * 吹き出しの中心から、指定した方向の縁までの距離を返す（形ごとに変える）。
	 *
	 * @param string $shape       形（ellipse / round / burst）。
	 * @param float  $halfW       半径 X。
	 * @param float  $halfH       半径 Y。
	 * @param float  $angle       方向（rad）。
	 * @param float  $burst_scale ギザギザの外側の倍率（既定 1.10）。
	 * @return float
	 */
	public static function edgeDistance( string $shape, float $halfW, float $halfH, float $angle, float $burst_scale = 1.10 ): float {
		$cos = cos( $angle );
		$sin = sin( $angle );
		if ( self::ROUND === $shape ) {
			$tx = abs( $cos ) > 1e-6 ? ( $halfW / abs( $cos ) ) : INF;
			$ty = abs( $sin ) > 1e-6 ? ( $halfH / abs( $sin ) ) : INF;
			return min( $tx, $ty );
		}
		$d = 1.0 / sqrt( ( ( $cos * $cos ) / ( $halfW * $halfW ) ) + ( ( $sin * $sin ) / ( $halfH * $halfH ) ) );
		if ( self::BURST === $shape ) {
			$d *= max( 1.0, $burst_scale );
		}
		return $d;
	}

	/**
	 * 角丸の長方形の頂点列（中心と半径指定）を返す。
	 *
	 * @param float $cx    中心 X。
	 * @param float $cy    中心 Y。
	 * @param float $halfW 半径 X。
	 * @param float $halfH 半径 Y。
	 * @param float $r     角の半径。
	 * @return array<int,array{0:float,1:float}>
	 */
	public static function roundRectPoints( float $cx, float $cy, float $halfW, float $halfH, float $r ): array {
		$r       = max( 1.0, min( $r, $halfW, $halfH ) );
		$steps   = 5;
		$points  = array();
		$corners = array(
			array( $cx + $halfW - $r, $cy - $halfH + $r, -M_PI / 2, 0.0 ),
			array( $cx + $halfW - $r, $cy + $halfH - $r, 0.0, M_PI / 2 ),
			array( $cx - $halfW + $r, $cy + $halfH - $r, M_PI / 2, M_PI ),
			array( $cx - $halfW + $r, $cy - $halfH + $r, M_PI, ( 3 * M_PI ) / 2 ),
		);
		foreach ( $corners as $corner ) {
			for ( $i = 0; $i <= $steps; $i++ ) {
				$a        = $corner[2] + ( ( $corner[3] - $corner[2] ) * $i ) / $steps;
				$points[] = array(
					$corner[0] + ( $r * cos( $a ) ),
					$corner[1] + ( $r * sin( $a ) ),
				);
			}
		}
		return $points;
	}

	/**
	 * 頂点列を GD の多角形用の数値配列へ変換する。
	 *
	 * @param array<int,array{0:float,1:float}> $points 頂点列。
	 * @return int[]
	 */
	public static function flattenPoints( array $points ): array {
		$flat = array();
		foreach ( $points as $point ) {
			$flat[] = (int) round( $point[0] );
			$flat[] = (int) round( $point[1] );
		}
		return $flat;
	}

	/**
	 * 頂点列を閉じた多角形として線で描く（縁取り用）。
	 *
	 * @param resource|\GdImage                 $image  画像。
	 * @param array<int,array{0:float,1:float}> $points 頂点列。
	 * @param int                               $line   線の太さ（px）。
	 * @param int                               $black  色番号。
	 * @return void
	 */
	public static function strokePolygon( $image, array $points, int $line, int $black ): void {
		$count = count( $points );
		if ( $count < 3 ) {
			return;
		}
		imagesetthickness( $image, max( 1, $line ) );
		for ( $i = 0; $i < $count; $i++ ) {
			$next = ( $i + 1 ) % $count;
			imageline(
				$image,
				(int) round( $points[ $i ][0] ),
				(int) round( $points[ $i ][1] ),
				(int) round( $points[ $next ][0] ),
				(int) round( $points[ $next ][1] ),
				$black
			);
		}
		imagesetthickness( $image, 1 );
	}
}


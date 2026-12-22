<?php
/**
 * 吹き出しの配置（話者の顔を避ける）共通部品（Mangatica 共通）。
 *
 * @package Mangatica\Shared
 */

namespace Mangatica\Shared\Lettering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 吹き出しが話者（`tail_x` / `tail_y` の位置＝口元の想定位置）に被らないよう配置を調整する。
 */
final class Placement {

	/**
	 * 吹き出しが話者に被っているか（余白を含めて判定）を返す。
	 *
	 * @param float  $cx    吹き出しの中心 X。
	 * @param float  $cy    吹き出しの中心 Y。
	 * @param float  $tx    話者の X。
	 * @param float  $ty    話者の Y。
	 * @param float  $halfW 吹き出しの半径 X。
	 * @param float  $halfH 吹き出しの半径 Y。
	 * @param string $shape 形（ellipse / round / burst）。
	 * @return bool
	 */
	public static function covers( float $cx, float $cy, float $tx, float $ty, float $halfW, float $halfH, string $shape ): bool {
		$mx = max( 6.0, $halfW * 1.18 );
		$my = max( 6.0, $halfH * 1.18 );
		if ( 'round' === $shape ) {
			return abs( $tx - $cx ) < $mx && abs( $ty - $cy ) < $my;
		}
		$nx = ( $tx - $cx ) / $mx;
		$ny = ( $ty - $cy ) / $my;
		return ( ( $nx * $nx ) + ( $ny * $ny ) ) < 1.0;
	}

	/**
	 * 吹き出しが話者に被らないよう、中心を移動した位置を返す。
	 *
	 * まず話者から離れる方向へ押し出し、収まらなければ話者から遠い位置へ移す。
	 *
	 * @param float    $cx    吹き出しの中心 X。
	 * @param float    $cy    吹き出しの中心 Y。
	 * @param float    $tx    話者の X。
	 * @param float    $ty    話者の Y。
	 * @param float    $halfW 吹き出しの半径 X。
	 * @param float    $halfH 吹き出しの半径 Y。
	 * @param string   $shape 形。
	 * @param callable $clamp コマ内へ収める関数（x, y => [x, y]）。
	 * @return array{0:float,1:float}
	 */
	public static function avoid( float $cx, float $cy, float $tx, float $ty, float $halfW, float $halfH, string $shape, callable $clamp ): array {
		if ( ! self::covers( $cx, $cy, $tx, $ty, $halfW, $halfH, $shape ) ) {
			return array( $cx, $cy );
		}
		$original = array( $cx, $cy );
		$dx       = $cx - $tx;
		$dy       = $cy - $ty;
		if ( abs( $dx ) < 0.001 && abs( $dy ) < 0.001 ) {
			$dx = 0.0;
			$dy = -1.0;
		}
		$length = sqrt( ( $dx * $dx ) + ( $dy * $dy ) );
		$ux     = $dx / $length;
		$uy     = $dy / $length;
		$step   = max( 6.0, min( $halfW, $halfH ) * 0.3 );
		for ( $i = 0; $i < 40; $i++ ) {
			$cx = $cx + ( $ux * $step );
			$cy = $cy + ( $uy * $step );
			list( $cx, $cy ) = $clamp( $cx, $cy );
			if ( ! self::covers( $cx, $cy, $tx, $ty, $halfW, $halfH, $shape ) ) {
				return array( $cx, $cy );
			}
		}
		$candidates = array(
			$clamp( 1e9, 1e9 ),
			$clamp( -1e9, 1e9 ),
			$clamp( 1e9, -1e9 ),
			$clamp( -1e9, -1e9 ),
			$clamp( 1e9, $original[1] ),
			$clamp( -1e9, $original[1] ),
			$clamp( $original[0], 1e9 ),
			$clamp( $original[0], -1e9 ),
		);
		foreach ( $candidates as $candidate ) {
			if ( ! self::covers( $candidate[0], $candidate[1], $tx, $ty, $halfW, $halfH, $shape ) ) {
				return $candidate;
			}
		}
		return $original;
	}
}

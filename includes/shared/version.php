<?php
/**
 * Mangatica 共通ライブラリ（shared）のバージョン定義（単一の定義元）。
 *
 * 副作用を持たない定数のみを定義する（require・出力・DB 接続を行わない）。
 *
 * @package Mangatica\Shared
 */

if ( ! defined( 'MANGATICA_SHARED_VERSION' ) ) {
	define( 'MANGATICA_SHARED_VERSION', '1.0.0' );
}

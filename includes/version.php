<?php
/**
 * Mangatica Art Studio バージョン定義（単一の定義元）。
 *
 * 本ファイルは副作用を持たない定数のみを定義する。
 * CLI / Web の双方から安全に読み込めるよう、以下を行わない:
 *   - require / include
 *   - 出力（echo / print 等）
 *   - DB 接続・ディレクトリ作成・フック登録
 *
 * 参照側は本ファイルを require_once し、MANGATICA_ART_STUDIO_VERSION を参照する。
 * バージョン値を参照側へハードコードしないこと。
 *
 * @package Mangatica\ArtStudio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'MANGATICA_ART_STUDIO_VERSION' ) ) {
	define( 'MANGATICA_ART_STUDIO_VERSION', '0.13.6' );
}

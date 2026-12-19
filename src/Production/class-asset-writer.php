<?php
/**
 * Art Studio の画像素材保存（非公開ストレージ＋assets 登録）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\Asset\AssetRepository;
use Mangatica\Storage\PrivateStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 画像バイト列を非公開ストレージへ保存し、`mangatica_assets` に登録する。
 *
 * 保存先は Core の PrivateStorage（Web ルート外）。保存失敗時は書き込んだファイルを削除する。
 */
final class AssetWriter {

	/**
	 * 画像を保存して素材を登録する。
	 *
	 * @param string $bytes   画像バイト列。
	 * @param string $ext     拡張子（jpg / png / webp）。
	 * @param array  $image   mime / width / height / bytes。
	 * @param array  $args    work_id / asset_type / name / description / metadata / source。
	 * @return array|\WP_Error 保存結果（asset_id / storage_key / asset_type / mime / width / height / bytes）。
	 */
	public static function saveImage( string $bytes, string $ext, array $image, array $args ) {
		$stored = PrivateStorage::put( $bytes, $ext );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$metadata = isset( $args['metadata'] ) && is_array( $args['metadata'] ) ? $args['metadata'] : array();
		$metadata = array_merge(
			$metadata,
			array(
				'mime'   => isset( $image['mime'] ) ? (string) $image['mime'] : '',
				'width'  => isset( $image['width'] ) ? (int) $image['width'] : 0,
				'height' => isset( $image['height'] ) ? (int) $image['height'] : 0,
				'bytes'  => isset( $image['bytes'] ) ? (int) $image['bytes'] : strlen( $bytes ),
			)
		);
		$assetType = isset( $args['asset_type'] ) ? (string) $args['asset_type'] : 'image';
		$assetId   = AssetRepository::insert(
			array(
				'work_id'             => isset( $args['work_id'] ) ? (int) $args['work_id'] : 0,
				'asset_type'          => $assetType,
				'name'                => isset( $args['name'] ) ? (string) $args['name'] : '',
				'description'         => isset( $args['description'] ) ? (string) $args['description'] : '',
				'metadata'            => $metadata,
				'source'              => isset( $args['source'] ) ? (string) $args['source'] : 'artstudio',
				'visibility'          => 'private',
				'private_storage_key' => $stored['key'],
			)
		);
		if ( $assetId <= 0 ) {
			PrivateStorage::delete( $stored['key'] );
			return new \WP_Error( 'asset_insert_failed', '作画素材を保存できませんでした。' );
		}
		return array(
			'asset_id'    => $assetId,
			'storage_key' => $stored['key'],
			'asset_type'  => $assetType,
			'mime'        => $metadata['mime'],
			'width'       => $metadata['width'],
			'height'      => $metadata['height'],
			'bytes'       => $metadata['bytes'],
			'metadata'    => $metadata,
		);
	}
}

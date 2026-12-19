<?php
/**
 * Asset Library（素材の一覧・再利用）（Art Studio）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Asset;

use Mangatica\Asset\AssetRepository;
use Mangatica\Character\CharacterRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 作品の素材（基準画像・コマ作画・ページ・表紙など）を一覧し、既存の画像素材を
 * 人物の基準画像（`character_reference`）として再利用する。
 *
 * - 一覧は Core の `AssetRepository::listByWork()` を読むだけで、AI・予算・契約判定は使わない。
 * - 再利用はファイルを複製せず、同じ保存キー（`private_storage_key`）を指す新しい素材行を作る。
 *   メタデータに `character_id` と `reused_from`（元の素材 ID）を記録する。
 * - 削除・アップロード・名称変更は行わない（削除は Core の保持期間・データ管理に委ねる）。
 */
final class AssetLibrary {

	/**
	 * 1 作品あたりの一覧の最大件数。
	 */
	public const MAX_ITEMS = 100;

	/**
	 * 1 画面に表示する作品数。
	 */
	public const MAX_WORKS = 5;

	/**
	 * 素材種別のラベル。
	 */
	private const TYPE_LABELS = array(
		'character_reference' => '基準画像',
		'artstudio_panel'     => 'コマ作画',
		'artstudio_page'      => 'ページ',
		'artstudio_cover'     => '表紙',
	);

	/**
	 * 素材種別のラベルを返す（未知の種別は種別名をそのまま返す）。
	 *
	 * @param string $type 素材種別。
	 * @return string
	 */
	public static function typeLabel( string $type ): string {
		return self::TYPE_LABELS[ $type ] ?? $type;
	}

	/**
	 * 作品の素材を一覧する（新しい順）。
	 *
	 * @param int $workId 作品 ID。
	 * @param int $limit  最大件数（MAX_ITEMS まで）。
	 * @return array[]
	 */
	public static function forWork( int $workId, int $limit = self::MAX_ITEMS ): array {
		if ( $workId <= 0 ) {
			return array();
		}
		$limit  = max( 1, min( self::MAX_ITEMS, $limit ) );
		$assets = AssetRepository::listByWork( $workId );
		$names  = self::characterNames( $workId );
		usort(
			$assets,
			static function ( array $a, array $b ): int {
				return (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 );
			}
		);
		$list = array();
		foreach ( array_slice( $assets, 0, $limit ) as $asset ) {
			$metadata = AssetRepository::metadata( $asset );
			$type     = (string) ( $asset['asset_type'] ?? '' );
			$charId   = isset( $metadata['character_id'] ) ? (int) $metadata['character_id'] : (int) ( $asset['character_id'] ?? 0 );
			$list[]   = array(
				'id'             => (int) ( $asset['id'] ?? 0 ),
				'asset_type'     => $type,
				'type_label'     => self::typeLabel( $type ),
				'name'           => (string) ( $asset['name'] ?? '' ),
				'description'    => (string) ( $asset['description'] ?? '' ),
				'character_id'   => $charId,
				'character_name' => $charId > 0 && isset( $names[ $charId ] ) ? $names[ $charId ] : '',
				'visibility'     => (string) ( $asset['visibility'] ?? 'private' ),
				'source'         => (string) ( $asset['source'] ?? '' ),
				'has_file'       => self::hasFile( $asset ),
				'width'          => isset( $metadata['width'] ) ? (int) $metadata['width'] : 0,
				'height'         => isset( $metadata['height'] ) ? (int) $metadata['height'] : 0,
				'created_at'     => (string) ( $asset['created_at'] ?? '' ),
			);
		}
		return $list;
	}

	/**
	 * 作品の素材の種別ごとの件数を返す。
	 *
	 * @param int $workId 作品 ID。
	 * @return array{total:int,reusable:int,types:array<string,int>}
	 */
	public static function summary( int $workId ): array {
		$summary = array(
			'total'    => 0,
			'reusable' => 0,
			'types'    => array(),
		);
		if ( $workId <= 0 ) {
			return $summary;
		}
		foreach ( AssetRepository::listByWork( $workId ) as $asset ) {
			$type                      = (string) ( $asset['asset_type'] ?? '' );
			$summary['total']         += 1;
			$summary['types'][ $type ] = ( $summary['types'][ $type ] ?? 0 ) + 1;
			if ( self::hasFile( $asset ) ) {
				$summary['reusable'] += 1;
			}
		}
		return $summary;
	}

	/**
	 * 既存の素材を人物の基準画像（character_reference）として参照する。
	 *
	 * ファイルは複製しない。元の素材と同じ保存キー（`private_storage_key`）または添付 ID を指す
	 * 新しい素材行を作り、メタデータに `character_id` と `reused_from` を記録する。
	 *
	 * @param int $workId      作品 ID。
	 * @param int $characterId 人物 ID（同じ作品に属すること）。
	 * @param int $assetId     再利用する素材 ID（同じ作品に属し、ファイルがあること）。
	 * @return int|\WP_Error 新しい素材 ID。失敗時は WP_Error（asset_not_found / asset_unavailable / character_not_found / reference_failed）。
	 */
	public static function reuseAsReference( int $workId, int $characterId, int $assetId ) {
		if ( $workId <= 0 || $assetId <= 0 ) {
			return new \WP_Error( 'asset_not_found', '素材が見つかりません。' );
		}
		$asset = AssetRepository::get( $assetId );
		if ( ! $asset || (int) ( $asset['work_id'] ?? 0 ) !== $workId ) {
			return new \WP_Error( 'asset_not_found', '素材が見つかりません。' );
		}
		if ( ! self::hasFile( $asset ) ) {
			return new \WP_Error( 'asset_unavailable', 'この素材には画像ファイルがありません。' );
		}
		$character = $characterId > 0 ? CharacterRepository::get( $characterId ) : null;
		if ( ! $character || (int) ( $character['work_id'] ?? 0 ) !== $workId ) {
			return new \WP_Error( 'character_not_found', '人物が見つかりません。' );
		}
		$name = trim( (string) ( $asset['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = sprintf( '基準画像（素材 #%d）', $assetId );
		}
		$newId = AssetRepository::insert(
			array(
				'work_id'             => $workId,
				'character_id'        => $characterId,
				'attachment_id'       => (int) ( $asset['attachment_id'] ?? 0 ),
				'private_storage_key' => (string) ( $asset['private_storage_key'] ?? '' ),
				'asset_type'          => 'character_reference',
				'name'                => $name,
				'description'         => (string) ( $asset['description'] ?? '' ),
				'metadata'            => array(
					'character_id' => $characterId,
					'reused_from'  => $assetId,
				),
				'source'              => 'asset_library',
				'visibility'          => 'private',
			)
		);
		if ( $newId <= 0 ) {
			return new \WP_Error( 'reference_failed', '基準画像を登録できませんでした。' );
		}
		return $newId;
	}

	/**
	 * 素材に画像ファイル（非公開ストレージのキーまたは添付 ID）があるか。
	 *
	 * @param array $asset 素材行。
	 * @return bool
	 */
	public static function hasFile( array $asset ): bool {
		return '' !== (string) ( $asset['private_storage_key'] ?? '' ) || (int) ( $asset['attachment_id'] ?? 0 ) > 0;
	}

	/**
	 * 作品の人物名（ID => 名前）。
	 *
	 * @param int $workId 作品 ID。
	 * @return array<int, string>
	 */
	private static function characterNames( int $workId ): array {
		$names = array();
		foreach ( CharacterRepository::listByWork( $workId, '' ) as $character ) {
			$id = (int) ( $character['id'] ?? 0 );
			if ( $id > 0 ) {
				$names[ $id ] = (string) ( $character['name'] ?? '' );
			}
		}
		return $names;
	}
}

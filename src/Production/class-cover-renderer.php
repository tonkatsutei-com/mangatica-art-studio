<?php
/**
 * 表紙（カバー画像）の作画工程（EXT-A02）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Character\CharacterSheet;
use Mangatica\ArtStudio\Layout\PageLayout;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\Core\Settings;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;
use Mangatica\Task\TaskResult;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * エピソードの表紙（カバー画像）を 1 枚生成し、`production_data.artstudio.cover` に保存する。
 *
 * - 画像内に文字・タイトルは描かせない（タイトルは投稿側で表示する）。
 * - 出力は 1 枚で、再実行のたびに新しい表紙へ置き換わる（旧素材は保持する）。
 * - 縦横比は `mangatica_art_studio_cover_aspect_ratio` フィルタで変更できる（既定 1:1）。
 */
final class CoverRenderer {

	/**
	 * タスク ID。
	 */
	public const TASK_ID = 'artstudio.render.cover';

	/**
	 * 表紙の既定の縦横比。
	 */
	public const DEFAULT_ASPECT_RATIO = '1:1';

	/**
	 * 表紙工程のハンドラ。
	 *
	 * @param array $job   ジョブ行。
	 * @param array $input 入力データ。
	 * @return TaskResult
	 */
	public static function render( array $job, array $input ): TaskResult {
		$episodeId = isset( $job['episode_id'] ) ? (int) $job['episode_id'] : 0;
		if ( $episodeId <= 0 ) {
			return TaskResult::failure( self::TASK_ID, 'invalid_job', 'エピソード ID がありません。', array( 'retryable' => false ) );
		}
		if ( ! Capabilities::isActive() ) {
			return self::deny( $episodeId, 'capability_denied', 'Art Studio のライセンスが有効ではありません（期限切れまたは未認証）。' );
		}
		if ( Settings::isProductionPaused() ) {
			return self::deny( $episodeId, 'production_paused', '制作は停止中です。' );
		}

		$episode = EpisodeRepository::get( $episodeId );
		if ( ! $episode ) {
			return TaskResult::failure( self::TASK_ID, 'episode_not_found', 'エピソードが見つかりません。', array( 'retryable' => false ) );
		}
		$work = WorkRepository::get( (int) $episode['work_id'] );
		if ( ! $work ) {
			return TaskResult::failure( self::TASK_ID, 'work_not_found', '作品が見つかりません。', array( 'retryable' => false ) );
		}

		$storyboard = EpisodeRepository::decodeField( $episode, 'storyboard' );
		$rawPanels  = isset( $storyboard['panels'] ) && is_array( $storyboard['panels'] ) ? $storyboard['panels'] : array();
		$panels     = RenderOptions::normalizePanels( $rawPanels );
		$snapshot   = EpisodeRepository::decodeField( $episode, 'settings_snapshot' );
		if ( empty( $snapshot ) ) {
			$snapshot = array(
				'work_name'   => (string) $work['name'],
				'story_bible' => WorkRepository::decodeField( $work, 'story_bible' ),
				'style_bible' => WorkRepository::decodeField( $work, 'style_bible' ),
				'characters'  => array(),
			);
		}
		$sheets     = CharacterSheet::getForWork( (int) $work['id'] );
		$source     = array_merge( ProductionState::options( $episode ), is_array( $input ) ? $input : array() );
		$prompt     = PromptBuilder::cover( $snapshot, $episode, $panels, $sheets, $source );
		$generation = ProductionState::generation( $episode );

		$gatewayOptions = array( 'aspect_ratio' => self::aspectRatio() );
		if ( Settings::areImageDimensionsEnabled() ) {
			$gatewayOptions['dimensions'] = PageLayout::dimensions( PageLayout::LAYOUT_SINGLE, array() );
		}
		// 登場人物の基準画像（image.reference）を参照画像として渡す（該当なし・無効時は元のまま）。
		$referenceNames = ReferenceImages::namesInPanels( $panels );
		$gatewayOptions = ReferenceImages::attach( $gatewayOptions, $sheets, $referenceNames );
		$referenceCount = isset( $gatewayOptions['files'] ) && is_array( $gatewayOptions['files'] ) ? count( $gatewayOptions['files'] ) : 0;
		$writer = static function ( array $read ) use ( $work, $episodeId, $job, $generation, $prompt, $referenceCount ) {
			return AssetWriter::saveImage(
				$read['bytes'],
				$read['ext'],
				$read,
				array(
					'work_id'    => (int) $work['id'],
					'asset_type' => 'artstudio_cover',
					'name'       => sprintf( 'episode-%d-cover', $episodeId ),
					'metadata'   => array(
						'episode_id'      => $episodeId,
						'job_id'          => (int) ( $job['id'] ?? 0 ),
						'generation'      => $generation,
						'layout'          => 'cover',
						'prompt_hash'     => sha1( $prompt ),
						'reference_count' => $referenceCount,
					),
					'source'     => 'ai',
				)
			);
		};

		$result = ImageGateway::generate( self::TASK_ID, $prompt, $gatewayOptions, $job, $writer );
		if ( ! $result->success ) {
			$code      = (string) $result->errorCode;
			$message   = (string) $result->errorMessage;
			$retryable = isset( $result->meta['retryable'] ) ? (bool) $result->meta['retryable'] : false;
			RenderState::failStep( $episodeId, self::TASK_ID, $code, $message, $retryable );
			$meta              = is_array( $result->meta ) ? $result->meta : array();
			$meta['retryable'] = $retryable;
			return TaskResult::failure( self::TASK_ID, $code, $message, $meta );
		}

		$image = is_array( $result->data ) ? $result->data : array();
		if ( empty( $image['asset_id'] ) || empty( $image['storage_key'] ) ) {
			return self::deny( $episodeId, 'image_result_invalid', '作画結果を保存できませんでした。' );
		}
		$image['job_id']      = (int) ( $job['id'] ?? 0 );
		$image['generation']  = $generation;
		$image['prompt_hash'] = sha1( $prompt );
		$image['rendered_at'] = gmdate( 'Y-m-d H:i:s' );
		RenderState::setCover( $episodeId, $image );
		RenderState::markUsed( $episodeId, array( 'used_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		RenderState::completeStep(
			$episodeId,
			self::TASK_ID,
			array(
				'asset_id' => (int) $image['asset_id'],
				'width'    => (int) ( $image['width'] ?? 0 ),
				'height'   => (int) ( $image['height'] ?? 0 ),
			)
		);

		$usage = is_array( $result->usage ) ? $result->usage : array();
		return TaskResult::success(
			self::TASK_ID,
			array(
				'asset_id'    => (int) $image['asset_id'],
				'storage_key' => (string) $image['storage_key'],
				'mime'        => (string) ( $image['mime'] ?? '' ),
				'width'       => (int) ( $image['width'] ?? 0 ),
				'height'      => (int) ( $image['height'] ?? 0 ),
			),
			$usage,
			! empty( $result->meta['model'] ) ? array( 'model' => (string) $result->meta['model'] ) : array()
		);
	}

	/**
	 * 表紙の縦横比（フィルタで変更できる）。
	 *
	 * @return string
	 */
	private static function aspectRatio(): string {
		$ratio = (string) apply_filters( 'mangatica_art_studio_cover_aspect_ratio', self::DEFAULT_ASPECT_RATIO );
		return preg_match( '/^\d+:\d+$/', $ratio ) ? $ratio : self::DEFAULT_ASPECT_RATIO;
	}

	/**
	 * 工程の失敗を記録して失敗結果を返す。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param string $code      エラーコード。
	 * @param string $message   メッセージ。
	 * @return TaskResult
	 */
	private static function deny( int $episodeId, string $code, string $message ): TaskResult {
		RenderState::failStep( $episodeId, self::TASK_ID, $code, $message );
		return TaskResult::failure( self::TASK_ID, $code, $message, array( 'retryable' => false ) );
	}
}

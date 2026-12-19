<?php
/**
 * Art Studio の作画ジョブ登録と連鎖（Pipeline）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\Core\Logger;
use Mangatica\Core\Settings;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;
use Mangatica\Queue\JobRepository;
use Mangatica\Task\TaskResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 作画ジョブ（コマ・ページ・合成）を冪等キー付きで登録する。
 *
 * コマ作画ジョブが成功すると、`mangatica_job_succeeded` を通じて同じページの合成ジョブを
 * 自動で登録する（入力 `compose=false` で抑止できる）。
 */
final class Pipeline {

	/**
	 * コマ作画ジョブを登録する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $options   入力（layout / panel_no / panels / regenerate / compose 等）。
	 * @return int|\WP_Error ジョブ ID。
	 */
	public static function enqueuePanel( int $episodeId, array $options = array() ) {
		$episode = self::guard( $episodeId );
		if ( is_wp_error( $episode ) ) {
			return $episode;
		}
		return self::createJob( $episode, PanelRenderer::TASK_ID, RenderOptions::jobInput( $options ), 'artstudio:panel' );
	}

	/**
	 * ページ作画ジョブを登録する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $options   入力（mode=page|hybrid / layout / pages / regenerate 等）。
	 * @return int|\WP_Error ジョブ ID。
	 */
	public static function enqueuePage( int $episodeId, array $options = array() ) {
		$episode = self::guard( $episodeId );
		if ( is_wp_error( $episode ) ) {
			return $episode;
		}
		$input        = RenderOptions::jobInput( $options );
		$mode         = isset( $options['mode'] ) && 'hybrid' === strtolower( (string) $options['mode'] ) ? 'hybrid' : 'page';
		$input['mode'] = $mode;
		return self::createJob( $episode, PageRenderer::TASK_ID, $input, 'artstudio:page' );
	}

	/**
	 * ページ合成ジョブを登録する。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $options   入力（pages / page_no / layout 等）。
	 * @return int|\WP_Error ジョブ ID。
	 */
	public static function enqueueCompose( int $episodeId, array $options = array() ) {
		$episode = self::guard( $episodeId );
		if ( is_wp_error( $episode ) ) {
			return $episode;
		}
		return self::createJob( $episode, PageComposer::TASK_ID, RenderOptions::jobInput( $options ), 'artstudio:compose' );
	}

	/**
	 * 表紙（カバー画像）の作画ジョブを登録する（EXT-A02）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $options   入力（未使用の予備）。
	 * @return int|\WP_Error ジョブ ID。
	 */
	public static function enqueueCover( int $episodeId, array $options = array() ) {
		$episode = self::guard( $episodeId );
		if ( is_wp_error( $episode ) ) {
			return $episode;
		}
		return self::createJob( $episode, CoverRenderer::TASK_ID, RenderOptions::jobInput( $options ), 'artstudio:cover' );
	}

	/**
	 * AI 品質評価（artstudio.evaluate）のジョブを登録する（EXT-A05）。
	 *
	 * @param int   $episodeId エピソード ID。
	 * @param array $options   入力（未使用の予備）。
	 * @return int|\WP_Error ジョブ ID。
	 */
	public static function enqueueEvaluation( int $episodeId, array $options = array() ) {
		$episode = self::guard( $episodeId );
		if ( is_wp_error( $episode ) ) {
			return $episode;
		}
		return self::createJob( $episode, Evaluation::TASK_ID, RenderOptions::jobInput( $options ), 'artstudio:evaluate' );
	}

	/**
	 * ジョブ成功時の連鎖（コマ作画 → ページ合成、ページ作画・ページ合成 → AI 品質評価）。
	 *
	 * @param int   $jobId  ジョブ ID。
	 * @param array $job    ジョブ行。
	 * @param mixed $result 実行結果。
	 * @return void
	 */
	public static function onJobSucceeded( int $jobId, array $job, $result ): void {
		if ( ! $result instanceof TaskResult || ! $result->success ) {
			return;
		}
		$type  = (string) ( $job['job_type'] ?? '' );
		$input = self::jobInput( $job );
		if ( PanelRenderer::TASK_ID === $type ) {
			self::afterPanelSucceeded( $jobId, $job, $input );
			return;
		}
		if ( PageComposer::TASK_ID === $type || PageRenderer::TASK_ID === $type ) {
			self::afterPagesSucceeded( $jobId, $job, $input, $result );
		}
	}

	/**
	 * ジョブの入力データ（JSON）を配列へ復元する。
	 *
	 * @param array $job ジョブ行。
	 * @return array
	 */
	private static function jobInput( array $job ): array {
		if ( isset( $job['input_data'] ) && is_string( $job['input_data'] ) && '' !== $job['input_data'] ) {
			$decoded = json_decode( $job['input_data'], true );
			return is_array( $decoded ) ? $decoded : array();
		}
		return array();
	}

	/**
	 * コマ作画の成功後に、更新されたページの合成ジョブを自動登録する。
	 *
	 * @param int   $jobId ジョブ ID。
	 * @param array $job   ジョブ行。
	 * @param array $input 入力。
	 * @return void
	 */
	private static function afterPanelSucceeded( int $jobId, array $job, array $input ): void {
		if ( isset( $input['compose'] ) && in_array( $input['compose'], array( false, 0, '0', 'false' ), true ) ) {
			return;
		}
		$episodeId = isset( $job['episode_id'] ) ? (int) $job['episode_id'] : 0;
		if ( $episodeId <= 0 ) {
			return;
		}
		$state = RenderState::get( $episodeId );
		$last  = isset( $state['last_render'] ) && is_array( $state['last_render'] ) ? $state['last_render'] : array();
		if ( (int) ( $last['job_id'] ?? 0 ) !== $jobId ) {
			return;
		}
		$pages = RenderOptions::intList( $last['pages'] ?? array() );
		if ( empty( $pages ) ) {
			return;
		}
		$episode = EpisodeRepository::get( $episodeId );
		if ( ! $episode ) {
			return;
		}
		$composeId = self::createJob(
			$episode,
			PageComposer::TASK_ID,
			array( 'pages' => $pages ),
			sprintf( 'artstudio:compose:job%d', $jobId ),
			$jobId
		);
		if ( is_wp_error( $composeId ) ) {
			Logger::warning( 'production', 'artstudio_compose_enqueue_failed', $composeId->get_error_message(), array(), array( 'episode_id' => $episodeId ) );
			return;
		}
		Logger::info( 'production', 'artstudio_compose_enqueued', 'コマ再生成に伴いページ合成ジョブを登録しました。', array( 'pages' => implode( ',', $pages ) ), array( 'episode_id' => $episodeId, 'job_id' => (int) $composeId ) );
	}

	/**
	 * ページ作画（方式 B）・ページ合成の成功後に、AI 品質評価のジョブを自動登録する。
	 *
	 * - 入力 `evaluate=false`、フィルタ `mangatica_art_studio_auto_evaluate`、設定 `ai_review_enabled` のいずれかで抑止できる。
	 * - ページ作画は方式 B（mode=page）のみ対象。ハイブリッドのベース画像はページ合成の後に評価する。
	 *
	 * @param int        $jobId  ジョブ ID。
	 * @param array      $job    ジョブ行。
	 * @param array      $input  入力。
	 * @param TaskResult $result 実行結果。
	 * @return void
	 */
	private static function afterPagesSucceeded( int $jobId, array $job, array $input, TaskResult $result ): void {
		if ( isset( $input['evaluate'] ) && in_array( $input['evaluate'], array( false, 0, '0', 'false' ), true ) ) {
			return;
		}
		if ( ! Settings::isAiReviewEnabled() ) {
			return;
		}
		if ( ! (bool) apply_filters( 'mangatica_art_studio_auto_evaluate', true, $job, $result ) ) {
			return;
		}
		$data = is_array( $result->data ) ? $result->data : array();
		if ( ! empty( $data['skipped'] ) ) {
			return;
		}
		if ( PageRenderer::TASK_ID === (string) ( $job['job_type'] ?? '' ) && 'page' !== (string) ( $data['mode'] ?? '' ) ) {
			return;
		}
		$pages = RenderOptions::intList( $data['pages'] ?? array() );
		if ( empty( $pages ) ) {
			return;
		}
		$episodeId = isset( $job['episode_id'] ) ? (int) $job['episode_id'] : 0;
		if ( $episodeId <= 0 ) {
			return;
		}
		$episode = EpisodeRepository::get( $episodeId );
		if ( ! $episode ) {
			return;
		}
		$evaluationId = self::createJob(
			$episode,
			Evaluation::TASK_ID,
			array( 'pages' => $pages ),
			sprintf( 'artstudio:evaluate:job%d', $jobId ),
			$jobId
		);
		if ( is_wp_error( $evaluationId ) ) {
			Logger::warning( 'production', 'artstudio_evaluate_enqueue_failed', $evaluationId->get_error_message(), array(), array( 'episode_id' => $episodeId ) );
			return;
		}
		Logger::info( 'production', 'artstudio_evaluate_enqueued', 'ページの作画・合成に伴い AI 品質評価ジョブを登録しました。', array( 'pages' => implode( ',', $pages ) ), array( 'episode_id' => $episodeId, 'job_id' => (int) $evaluationId ) );
	}

	/**
	 * 登録前の確認（エピソード・契約・停止）。
	 *
	 * @param int $episodeId エピソード ID。
	 * @return array|\WP_Error エピソード行。
	 */
	private static function guard( int $episodeId ) {
		$episode = $episodeId > 0 ? EpisodeRepository::get( $episodeId ) : null;
		if ( ! $episode ) {
			return new \WP_Error( 'episode_not_found', 'エピソードが見つかりません。' );
		}
		if ( ! Capabilities::isActive() ) {
			return new \WP_Error( 'capability_denied', 'Art Studio のライセンスが有効ではありません（期限切れまたは未認証）。' );
		}
		if ( Settings::isProductionPaused() ) {
			return new \WP_Error( 'production_paused', '制作は停止中です。' );
		}
		return $episode;
	}

	/**
	 * 作画ジョブを冪等キー付きで登録する。
	 *
	 * 冪等キーはエピソード・世代・入力内容から作る。同じ操作の実行中（pending〜awaiting_provider）は
	 * 既存ジョブを返し（二重送信の防止）、完了・失敗した後の同じ操作は新しいジョブを作る（再実行のため）。
	 *
	 * @param array  $episode   エピソード行。
	 * @param string $jobType   タスク ID。
	 * @param array  $input     入力データ。
	 * @param string $prefix    冪等キーの接頭辞。
	 * @param int    $parentJob 親ジョブ ID（任意）。
	 * @return int|\WP_Error
	 */
	private static function createJob( array $episode, string $jobType, array $input, string $prefix, int $parentJob = 0 ) {
		$episodeId  = (int) $episode['id'];
		$generation = ProductionState::generation( $episode );
		$baseKey    = sprintf(
			'%s:ep%d:g%d:%s',
			$prefix,
			$episodeId,
			$generation,
			substr( md5( (string) wp_json_encode( $input ) ), 0, 12 )
		);
		$key        = $baseKey;
		$existing   = JobRepository::findByIdempotencyKey( $baseKey );
		if ( $existing ) {
			$status = (string) $existing['status'];
			if ( in_array( $status, array( 'pending', 'queued', 'running', 'retry_wait', 'awaiting_provider' ), true ) ) {
				return (int) $existing['id'];
			}
			$key = $baseKey . ':' . time() . ':' . wp_rand( 1000, 9999 );
		}
		$args = array(
			'job_type'        => $jobType,
			'work_id'         => (int) $episode['work_id'],
			'episode_id'      => $episodeId,
			'priority'        => 10,
			'input_data'      => $input,
			'idempotency_key' => $key,
			'max_attempts'    => 2,
		);
		if ( $parentJob > 0 ) {
			$args['parent_id'] = $parentJob;
		}
		$jobId = JobRepository::create( $args );
		if ( $jobId <= 0 ) {
			return new \WP_Error( 'job_create_failed', '作画ジョブを登録できませんでした。' );
		}
		return (int) $jobId;
	}
}

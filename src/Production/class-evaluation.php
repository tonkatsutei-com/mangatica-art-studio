<?php
/**
 * Art Studio の AI 品質評価（artstudio.evaluate）。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\AI\Abilities;
use Mangatica\AI\Gateway;
use Mangatica\ArtStudio\Character\CharacterSheet;
use Mangatica\ArtStudio\Layout\PageLayout;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\Asset\AssetRepository;
use Mangatica\Budget\Budget;
use Mangatica\Core\Logger;
use Mangatica\Core\Settings;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\AiReviewer;
use Mangatica\Storage\PrivateStorage;
use Mangatica\Task\TaskRegistry;
use Mangatica\Task\TaskResult;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 合成済みのページ画像を Core の Vision（image.analyze）で評価し、結果を
 * `production_data.artstudio.evaluation` へ記録する（EXT-A05・§07 品質と修正）。
 *
 * - 観点と重み・合否の判定は Core の AiReviewer を共通利用する（人物一貫性 25・話の整合 20・
 *   セリフ 20・読み順 15・画風 10・画像完成度 10 の重み付き 100 点。critical は不合格）。
 * - 評価できない場合（AI 未接続・予算不足・ページなし・評価無効）は `unverified`（または `skipped`）とし、
 *   失敗ではなく結果として記録する。AI 呼び出し自体の失敗（応答エラー等）はジョブの失敗として扱い、
 *   再試行の対象にする。
 * - フィルタ `mangatica_art_studio_evaluate_result` が配列（構造化出力と同じ形）を返した場合は、
 *   外部 AI を呼ばずにその結果で評価する（自作バックエンド・検証用の差し替え口。課金なし）。
 */
final class Evaluation {

	/**
	 * タスク ID。
	 */
	public const TASK_ID = 'artstudio.evaluate';

	/**
	 * 評価結果を差し替えるフィルタ名。
	 */
	public const FILTER_EVALUATE = 'mangatica_art_studio_evaluate_result';

	/**
	 * 1 回の評価で AI へ渡すページ画像の最大枚数。
	 */
	public const MAX_PAGES = 4;

	/**
	 * タスクのプロンプト（resources/prompts/artstudio.evaluate.md、無ければフォールバック）。
	 *
	 * @return string
	 */
	public static function prompt(): string {
		$base = defined( 'MANGATICA_ART_STUDIO_PLUGIN_DIR' ) ? MANGATICA_ART_STUDIO_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$file = $base . 'resources/prompts/artstudio.evaluate.md';
		if ( is_readable( $file ) ) {
			$content = file_get_contents( $file );
			if ( is_string( $content ) && '' !== trim( $content ) ) {
				return $content;
			}
		}
		return self::promptFallback();
	}

	/**
	 * 出力スキーマ（Core の episode.evaluate と同じ形。点数は 0〜5）。
	 *
	 * @return array
	 */
	public static function schema(): array {
		$score = array(
			'type'    => 'number',
			'minimum' => 0,
			'maximum' => 5,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'summary'          => array(
					'type'        => 'string',
					'description' => '評価の要約',
				),
				'dimension_scores' => array(
					'type'       => 'object',
					'properties' => array(
						'character_consistency' => $score,
						'script_coherence'      => $score,
						'dialogue'              => $score,
						'reading_order'         => $score,
						'art_style'             => $score,
						'image_completeness'    => $score,
					),
					'required'   => array_keys( AiReviewer::WEIGHTS ),
				),
				'issues'           => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'severity' => array(
								'type' => 'string',
								'enum' => array( 'critical', 'error', 'warning', 'suggestion' ),
							),
							'code'     => array( 'type' => 'string' ),
							'message'  => array( 'type' => 'string' ),
							'panel_no' => array( 'type' => 'integer' ),
						),
						'required'   => array( 'severity', 'code', 'message' ),
					),
				),
			),
			'required'   => array( 'summary', 'dimension_scores', 'issues' ),
		);
	}

	/**
	 * AI 品質評価の工程ハンドラ（artstudio.evaluate）。
	 *
	 * @param array $job   ジョブ行。
	 * @param array $input 入力データ（未使用）。
	 * @return TaskResult
	 */
	public static function evaluate( array $job, array $input ): TaskResult {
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

		$state   = RenderState::get( $episodeId );
		$targets = self::pageTargets( $state );
		if ( empty( $targets ) ) {
			return self::recordUnverified( $episodeId, $state, 'skipped', 'no_pages', '評価できる合成済みページがありません。', array() );
		}
		if ( ! Settings::isAiReviewEnabled() ) {
			return self::recordUnverified( $episodeId, $state, 'skipped', 'disabled', 'AI 品質評価は無効です。', $targets );
		}
		if ( ! Abilities::isAiAvailable() ) {
			return self::recordUnverified( $episodeId, $state, 'unverified', 'ai_unavailable', 'AI Client が利用できません。Connectors を設定してください。', $targets );
		}
		if ( ! class_exists( '\WordPress\AiClient\Files\DTO\File' ) ) {
			return self::recordUnverified( $episodeId, $state, 'unverified', 'vision_unavailable', '画像分析に対応した AI Client がありません。', $targets );
		}
		$task = TaskRegistry::get( self::TASK_ID );
		if ( ! $task ) {
			return TaskResult::failure( self::TASK_ID, 'task_missing', 'AI 品質評価のタスクが登録されていません。', array( 'retryable' => false ) );
		}

		$files = array();
		foreach ( $targets as $target ) {
			try {
				$files[] = \WordPress\AiClient\Files\DTO\File::fromLocalPath( (string) $target['path'], (string) $target['mime'] );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		if ( empty( $files ) ) {
			return self::recordUnverified( $episodeId, $state, 'unverified', 'image_unavailable', '評価に使えるページ画像がありません。', $targets );
		}

		$context  = self::context( $episode, $work, $state );
		$override = apply_filters( self::FILTER_EVALUATE, null, $context, $files, $job, $targets );
		if ( is_wp_error( $override ) ) {
			return self::recordUnverified( $episodeId, $state, 'unverified', (string) $override->get_error_code(), (string) $override->get_error_message(), $targets );
		}
		if ( is_array( $override ) ) {
			$evaluation = self::finalize( $episodeId, $state, $override, 'override', $targets );
			return TaskResult::success( self::TASK_ID, $evaluation, array(), array( 'model' => 'override' ) );
		}

		$estimate = Budget::estimate( self::TASK_ID );
		$reserved = Budget::reserve(
			array(
				'task_type'  => self::TASK_ID,
				'work_id'    => (int) $work['id'],
				'episode_id' => $episodeId,
				'job_id'     => isset( $job['id'] ) ? (int) $job['id'] : 0,
				'estimate'   => $estimate,
			)
		);
		if ( is_wp_error( $reserved ) ) {
			return self::recordUnverified( $episodeId, $state, 'unverified', (string) $reserved->get_error_code(), (string) $reserved->get_error_message(), $targets );
		}

		$options = array(
			'usage_refs' => array(
				'work_id'        => (int) $work['id'],
				'episode_id'     => $episodeId,
				'job_id'         => isset( $job['id'] ) ? (int) $job['id'] : 0,
				'reservation_id' => (int) $reserved['id'],
				'estimated_cost' => $estimate,
			),
			'files'      => $files,
			'attempts'   => isset( $job['attempts'] ) ? (int) $job['attempts'] : 0,
			'max_tokens' => 4096,
		);
		try {
			$result = ( new Gateway() )->run( $task, $context, $options );
		} catch ( \Throwable $e ) {
			$result = TaskResult::failure( self::TASK_ID, 'exception', $e->getMessage() );
		}
		Budget::settleByResult( (int) $reserved['id'], $result, $estimate );

		if ( ! $result->success ) {
			$code    = (string) $result->errorCode;
			$message = (string) $result->errorMessage;
			$meta    = is_array( $result->meta ) ? $result->meta : array();
			self::storeUnverified( $episodeId, $state, 'unverified', $code, $message, $targets, true );
			RenderState::failStep( $episodeId, self::TASK_ID, $code, $message, ! empty( $meta['retryable'] ) );
			$meta['retryable'] = ! empty( $meta['retryable'] );
			return TaskResult::failure( self::TASK_ID, $code, $message, $meta );
		}

		$data       = is_array( $result->data ) ? $result->data : array();
		$model      = isset( $result->meta['model'] ) ? (string) $result->meta['model'] : '';
		$evaluation = self::finalize( $episodeId, $state, $data, $model, $targets );
		return TaskResult::success(
			self::TASK_ID,
			$evaluation,
			is_array( $result->usage ) ? $result->usage : array(),
			'' !== $model ? array( 'model' => $model ) : array()
		);
	}

	/**
	 * AI の評価結果を判定して保存する（Core の AiReviewer と同じ基準）。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param array  $state     Art Studio 状態。
	 * @param array  $data      AI の構造化出力。
	 * @param string $model     使用モデル。
	 * @param array  $targets   評価したページ（page_no キー）。
	 * @return array 評価結果。
	 */
	private static function finalize( int $episodeId, array $state, array $data, string $model, array $targets ): array {
		$evaluation                = AiReviewer::evaluateResponse( $data, $model );
		$evaluation['task']        = self::TASK_ID;
		$evaluation['pages']       = array_map( 'intval', array_keys( $targets ) );
		$evaluation['page_assets'] = self::pageAssets( $state );
		$evaluation['layout']      = isset( $state['layout'] ) ? (string) $state['layout'] : '';
		RenderState::setEvaluation( $episodeId, $evaluation );
		RenderState::completeStep(
			$episodeId,
			self::TASK_ID,
			array(
				'status' => (string) ( $evaluation['status'] ?? '' ),
				'score'  => $evaluation['score'] ?? null,
				'pages'  => $evaluation['pages'],
			)
		);
		Logger::info(
			'production',
			'artstudio_evaluated',
			'AI 品質評価を記録しました。',
			array(
				'status' => (string) ( $evaluation['status'] ?? '' ),
				'score'  => $evaluation['score'] ?? null,
			),
			array( 'episode_id' => $episodeId )
		);
		return $evaluation;
	}

	/**
	 * 評価できない場合（無効・未接続・予算不足・ページなし）を結果として記録する。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param array  $state     Art Studio 状態。
	 * @param string $status    unverified / skipped。
	 * @param string $reason    理由コード。
	 * @param string $message   説明。
	 * @param array  $targets   対象ページ（page_no キー。無ければ空）。
	 * @return TaskResult
	 */
	private static function recordUnverified( int $episodeId, array $state, string $status, string $reason, string $message, array $targets ): TaskResult {
		$evaluation = self::evaluationState( $state, $status, $reason, $message, $targets );
		RenderState::setEvaluation( $episodeId, $evaluation );
		RenderState::completeStep(
			$episodeId,
			self::TASK_ID,
			array(
				'status' => $status,
				'reason' => $reason,
				'pages'  => $evaluation['pages'],
			)
		);
		return TaskResult::success( self::TASK_ID, $evaluation );
	}

	/**
	 * 未確認の状態だけを保存する（AI 呼び出しの失敗時に使う。工程の状態は failStep が記録する）。
	 *
	 * @param int    $episodeId エピソード ID。
	 * @param array  $state     Art Studio 状態。
	 * @param string $status    状態。
	 * @param string $reason    理由コード。
	 * @param string $message   説明。
	 * @param array  $targets   対象ページ（page_no キー）。
	 * @return void
	 */
	private static function storeUnverified( int $episodeId, array $state, string $status, string $reason, string $message, array $targets ): void {
		RenderState::setEvaluation( $episodeId, self::evaluationState( $state, $status, $reason, $message, $targets ) );
	}

	/**
	 * 未確認・スキップの評価結果を組み立てる。
	 *
	 * @param array  $state   Art Studio 状態。
	 * @param string $status  状態。
	 * @param string $reason  理由コード。
	 * @param string $message 説明。
	 * @param array  $targets 対象ページ（page_no キー）。
	 * @return array
	 */
	private static function evaluationState( array $state, string $status, string $reason, string $message, array $targets ): array {
		return array(
			'status'      => $status,
			'reason'      => $reason,
			'message'     => $message,
			'score'       => null,
			'threshold'   => Settings::aiReviewThreshold(),
			'weights'     => AiReviewer::WEIGHTS,
			'dimensions'  => array(),
			'issues'      => array(),
			'model'       => '',
			'summary'     => '',
			'checked_at'  => gmdate( 'Y-m-d H:i:s' ),
			'task'        => self::TASK_ID,
			'pages'       => array_map( 'intval', array_keys( $targets ) ),
			'page_assets' => self::pageAssets( $state ),
			'layout'      => isset( $state['layout'] ) ? (string) $state['layout'] : '',
		);
	}

	/**
	 * 評価の対象ページ（合成済みでファイルが読めるもの・最大 MAX_PAGES 枚）を返す。
	 *
	 * @param array $state Art Studio 状態。
	 * @return array<int, array> page_no キーで path / mime / asset_id。
	 */
	private static function pageTargets( array $state ): array {
		$pages = isset( $state['pages'] ) && is_array( $state['pages'] ) ? $state['pages'] : array();
		ksort( $pages, SORT_NUMERIC );
		$allowed = array( 'image/jpeg', 'image/png', 'image/webp' );
		$targets = array();
		foreach ( $pages as $pageNo => $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}
			$pageNo  = (int) $pageNo;
			$assetId = isset( $page['asset_id'] ) ? (int) $page['asset_id'] : 0;
			$key     = isset( $page['storage_key'] ) ? (string) $page['storage_key'] : '';
			if ( $pageNo <= 0 || $assetId <= 0 || '' === $key ) {
				continue;
			}
			$path = PrivateStorage::pathForKey( $key );
			if ( null === $path || ! is_readable( $path ) ) {
				continue;
			}
			$mime  = '';
			$asset = AssetRepository::get( $assetId );
			if ( $asset ) {
				$meta = AssetRepository::metadata( $asset );
				$mime = isset( $meta['mime'] ) ? (string) $meta['mime'] : '';
			}
			if ( ! in_array( $mime, $allowed, true ) ) {
				$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 画像以外は false で判定する。
				$mime = ( is_array( $info ) && ! empty( $info['mime'] ) ) ? (string) $info['mime'] : '';
			}
			if ( ! in_array( $mime, $allowed, true ) ) {
				continue;
			}
			$targets[ $pageNo ] = array(
				'page_no'  => $pageNo,
				'path'     => $path,
				'mime'     => $mime,
				'asset_id' => $assetId,
			);
			if ( count( $targets ) >= self::MAX_PAGES ) {
				break;
			}
		}
		return $targets;
	}

	/**
	 * 現在の合成済みページの素材 ID 一覧（ページ番号 => 素材 ID）を返す。
	 *
	 * @param array $state Art Studio 状態。
	 * @return array<string, int>
	 */
	private static function pageAssets( array $state ): array {
		$pages = isset( $state['pages'] ) && is_array( $state['pages'] ) ? $state['pages'] : array();
		$out   = array();
		foreach ( $pages as $pageNo => $page ) {
			$assetId = is_array( $page ) && isset( $page['asset_id'] ) ? (int) $page['asset_id'] : 0;
			if ( $assetId > 0 ) {
				$out[ (string) (int) $pageNo ] = $assetId;
			}
		}
		ksort( $out, SORT_NUMERIC );
		return $out;
	}

	/**
	 * 保存済みの評価結果が現在のページと一致するか（ページ更新後の再評価の要否）。
	 *
	 * @param array $state Art Studio 状態。
	 * @return bool
	 */
	public static function isCurrent( array $state ): bool {
		$evaluation = isset( $state['evaluation'] ) && is_array( $state['evaluation'] ) ? $state['evaluation'] : array();
		if ( empty( $evaluation ) || ! isset( $evaluation['page_assets'] ) || ! is_array( $evaluation['page_assets'] ) ) {
			return false;
		}
		$saved = array();
		foreach ( $evaluation['page_assets'] as $pageNo => $assetId ) {
			$saved[ (string) (int) $pageNo ] = (int) $assetId;
		}
		ksort( $saved, SORT_NUMERIC );
		return $saved === self::pageAssets( $state );
	}

	/**
	 * プロンプト変数を組み立てる（InputBuilder は文字列化するため JSON は文字列にしておく）。
	 *
	 * @param array $episode エピソード行。
	 * @param array $work    作品行。
	 * @param array $state   Art Studio 状態。
	 * @return array<string, string>
	 */
	private static function context( array $episode, array $work, array $state ): array {
		$storyboard = EpisodeRepository::decodeField( $episode, 'storyboard' );
		$rawPanels  = isset( $storyboard['panels'] ) && is_array( $storyboard['panels'] ) ? $storyboard['panels'] : array();
		$panels     = RenderOptions::normalizePanels( $rawPanels );
		$snapshot   = EpisodeRepository::decodeField( $episode, 'settings_snapshot' );
		$storyBible = isset( $snapshot['story_bible'] ) && is_array( $snapshot['story_bible'] ) ? $snapshot['story_bible'] : EpisodeRepository::decodeField( $work, 'story_bible' );
		$styleBible = isset( $snapshot['style_bible'] ) && is_array( $snapshot['style_bible'] ) ? $snapshot['style_bible'] : EpisodeRepository::decodeField( $work, 'style_bible' );
		$sheets     = CharacterSheet::getForWork( (int) $work['id'] );
		$layout     = isset( $state['layout'] ) ? (string) $state['layout'] : PageLayout::LAYOUT_4KOMA;
		$lettering  = isset( $state['lettering'] ) && is_array( $state['lettering'] ) ? $state['lettering'] : array();
		$letterData = isset( $lettering['panels'] ) && is_array( $lettering['panels'] ) ? $lettering['panels'] : array();
		$summaries  = array();
		$pages      = isset( $state['pages'] ) && is_array( $state['pages'] ) ? $state['pages'] : array();
		foreach ( $pages as $pageNo => $page ) {
			if ( ! is_array( $page ) || empty( $page['asset_id'] ) ) {
				continue;
			}
			$summaries[] = array(
				'page_no'          => (int) $pageNo,
				'render_mode'      => (string) ( $page['render_mode'] ?? '' ),
				'panel_numbers'    => isset( $page['panel_numbers'] ) && is_array( $page['panel_numbers'] ) ? array_map( 'intval', $page['panel_numbers'] ) : array(),
				'lettering_status' => (string) ( $page['lettering']['status'] ?? '' ),
			);
		}
		usort(
			$summaries,
			static function ( array $a, array $b ): int {
				return (int) $a['page_no'] <=> (int) $b['page_no'];
			}
		);
		$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		return array(
			'work_title'      => (string) $work['name'],
			'story_bible'     => self::storyText( $storyBible ),
			'style'           => self::styleText( $styleBible ),
			'characters'      => self::characterLines( $panels, $sheets, $snapshot ),
			'layout'          => PageLayout::layoutLabel( $layout ),
			'page_count'      => (string) count( $summaries ),
			'pages_json'      => (string) wp_json_encode( $summaries, $jsonFlags ),
			'storyboard_json' => (string) wp_json_encode( array( 'panels' => array_values( $panels ) ), $jsonFlags ),
			'lettering_json'  => (string) wp_json_encode( $letterData, $jsonFlags ),
		);
	}

	/**
	 * 登場人物の説明行を組み立てる（Character Sheet を優先し、最大 12 行）。
	 *
	 * @param array $panels   正規化済みのコマ。
	 * @param array $sheets   Character Sheet（名前キー）。
	 * @param array $snapshot 設定スナップショット。
	 * @return string
	 */
	private static function characterLines( array $panels, array $sheets, array $snapshot ): string {
		$names = array();
		foreach ( $panels as $panel ) {
			$characters = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
			foreach ( $characters as $name ) {
				$name = trim( (string) $name );
				if ( '' !== $name ) {
					$names[ $name ] = $name;
				}
			}
		}
		if ( empty( $names ) && ! empty( $sheets ) ) {
			foreach ( array_keys( $sheets ) as $key ) {
				$names[ (string) $key ] = (string) $key;
			}
		}
		$snapshotChars = array();
		$characters    = isset( $snapshot['characters'] ) && is_array( $snapshot['characters'] ) ? $snapshot['characters'] : array();
		foreach ( $characters as $character ) {
			$name = isset( $character['name'] ) ? trim( (string) $character['name'] ) : '';
			if ( '' !== $name ) {
				$snapshotChars[ $name ] = $character;
			}
		}
		$lines = array();
		foreach ( $names as $name ) {
			if ( isset( $sheets[ $name ] ) && is_array( $sheets[ $name ] ) ) {
				$line = CharacterSheet::describe( $sheets[ $name ] );
				if ( '' !== $line ) {
					$lines[] = '- ' . $line;
					if ( count( $lines ) >= 12 ) {
						break;
					}
					continue;
				}
			}
			if ( isset( $snapshotChars[ $name ] ) ) {
				$character = $snapshotChars[ $name ];
				$role      = isset( $character['role'] ) ? (string) $character['role'] : '';
				$look      = isset( $character['appearance'] ) ? (string) $character['appearance'] : '';
				$lines[]   = '- ' . $name . ( '' !== $role ? '（' . $role . '）' : '' ) . ( '' !== $look ? ': ' . $look : '' );
			} else {
				$lines[] = '- ' . $name;
			}
			if ( count( $lines ) >= 12 ) {
				break;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * 公式設定をテキスト化する。
	 *
	 * @param array $story 公式設定。
	 * @return string
	 */
	private static function storyText( array $story ): string {
		$lines = array();
		if ( ! empty( $story['genre'] ) && is_array( $story['genre'] ) ) {
			$lines[] = 'ジャンル: ' . implode( '、', array_map( 'strval', $story['genre'] ) );
		}
		if ( ! empty( $story['setting'] ) ) {
			$lines[] = '設定: ' . (string) $story['setting'];
		}
		if ( ! empty( $story['theme'] ) ) {
			$lines[] = 'テーマ: ' . (string) $story['theme'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * 画風をテキスト化する。
	 *
	 * @param array $style 画風。
	 * @return string
	 */
	private static function styleText( array $style ): string {
		$lines = array();
		if ( ! empty( $style['art_style'] ) ) {
			$lines[] = '画風: ' . (string) $style['art_style'];
		}
		if ( ! empty( $style['format'] ) ) {
			$lines[] = '形式: ' . (string) $style['format'];
		}
		return implode( "\n", $lines );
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

	/**
	 * artstudio.evaluate のフォールバックプロンプト（resources/prompts が読めない場合）。
	 *
	 * @return string
	 */
	private static function promptFallback(): string {
		return "作品「{{work_title}}」の1話分のマンガページ（Art Studio で作画・合成したページ画像）を評価してください。\n\n"
			. "公式設定:\n{{story_bible}}\n\n"
			. "画風:\n{{style}}\n\n"
			. "人物:\n{{characters}}\n\n"
			. "レイアウト: {{layout}}（全{{page_count}}ページ）\n\n"
			. "ネーム（JSON）:\n{{storyboard_json}}\n\n"
			. "セリフ（吹き出しの独立データ）:\n{{lettering_json}}\n\n"
			. "ページ情報:\n{{pages_json}}\n\n"
			. "## 評価の観点（各 0〜5 点）\n\n"
			. "- character_consistency: 人物の一貫性（外見・性格・関係）\n"
			. "- script_coherence: 話の整合（起承転結・矛盾の有無）\n"
			. "- dialogue: セリフの自然さ・読みやすさ\n"
			. "- reading_order: 読み順・コマ構成・視線誘導\n"
			. "- art_style: 画風の一致（線・陰影・色）\n"
			. "- image_completeness: 画像の完成度（破綻・欠損・不要な文字の混入）\n\n"
			. "## 問題の報告\n\n"
			. "- 重大な問題（作品として公開できない）は `critical`、修正が必要な問題は `error`、\n"
			. "  改善推奨は `warning`、提案は `suggestion` とする。\n"
			. "- 日本語で、指定の JSON スキーマに厳密に従って返してください。\n\n"
			. "## 前提（Art Studio の制作方式）\n\n"
			. "- Art Studio のページ画像には、フォントが設定されていない場合に吹き出しやセリフを描画しません\n"
			. "  （セリフは独立データとして保持し、投稿本文へ記します）。画像内に吹き出しや文字が無いことは\n"
			. "  問題として扱わず、`missing_dialogue` のような指摘をしないでください。`dialogue` は与えられた\n"
			. "  セリフの自然さ・読みやすさで評価してください。\n"
			. "- 画像内に不要な文字・記号・吹き出しが混入している場合は `image_completeness` を下げ、\n"
			. "  問題として報告してください（セリフと画像の文字が食い違う場合も含む）。\n"
			. '- コマ割りはアプリが計算したレイアウトです。ページ画像・ネーム・セリフを照合して評価してください。';
	}
}

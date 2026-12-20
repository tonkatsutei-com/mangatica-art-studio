<?php
/**
 * コマ単位作画（方式 C・部分再生成）の工程。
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
 * ネームのコマごとに画像を生成し、コマ素材として保存する（EXT-A01 方式 C・EXT-A05 部分再生成）。
 *
 * - 入力 `panel_no`（または `panels`）で対象コマを限定できる。指定コマだけを再生成し、他のコマは保持する。
 * - 未指定・`regenerate` なしの場合は未作画のコマだけを対象にする（冪等）。
 * - 生成したコマの所属ページを `pages_stale` に記録する（PageComposer がそのページだけを再合成する）。
 * - 成功後、`mangatica_job_succeeded` を通じて Pipeline が `artstudio.compose.page` を自動登録する（`compose=false` で抑止可）。
 */
final class PanelRenderer {

	/**
	 * タスク ID。
	 */
	public const TASK_ID = 'artstudio.render.panel';

	/**
	 * コマ作画工程のハンドラ。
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
		if ( empty( $rawPanels ) ) {
			return self::deny( $episodeId, 'storyboard_missing', 'ネームがありません。先にネームを生成してください。' );
		}
		$panels     = RenderOptions::normalizePanels( $rawPanels );
		$panelTotal = count( $panels );

		$source        = array_merge( ProductionState::options( $episode ), is_array( $input ) ? $input : array() );
		$layoutOptions = RenderOptions::layoutOptions( $source );
		$targetsOpt    = RenderOptions::targetOptions( $source );

		$plan = PageLayout::plan( $panelTotal, $layoutOptions );
		if ( is_wp_error( $plan ) ) {
			return self::deny( $episodeId, $plan->get_error_code(), $plan->get_error_message() );
		}

		$state     = RenderState::get( $episodeId );
		$stateMode = ( 'hybrid' === (string) ( $state['mode'] ?? '' ) ) ? 'hybrid' : 'panel';
		$existing  = isset( $state['panels'] ) && is_array( $state['panels'] ) ? $state['panels'] : array();
		$targets   = self::targets( $targetsOpt, $existing, $panelTotal );

		if ( empty( $targets ) ) {
			RenderState::setLayout( $episodeId, $stateMode, $layoutOptions, $plan );
			RenderState::setLettering( $episodeId, Lettering::build( $rawPanels, $source ) );
			RenderState::completeStep(
				$episodeId,
				self::TASK_ID,
				array(
					'panels'     => array(),
					'skipped'    => true,
					'layout'     => $plan['layout'],
					'page_count' => $plan['page_count'],
				)
			);
			return TaskResult::success(
				self::TASK_ID,
				array(
					'panels'      => array(),
					'skipped'     => true,
					'layout'      => $plan['layout'],
					'page_count'  => $plan['page_count'],
					'panel_total' => $panelTotal,
				)
			);
		}

		$snapshot = EpisodeRepository::decodeField( $episode, 'settings_snapshot' );
		if ( empty( $snapshot ) ) {
			$snapshot = array(
				'work_name'   => (string) $work['name'],
				'story_bible' => WorkRepository::decodeField( $work, 'story_bible' ),
				'style_bible' => WorkRepository::decodeField( $work, 'style_bible' ),
				'characters'  => array(),
			);
		}
		$sheets     = CharacterSheet::getForWork( (int) $work['id'] );
		$generation = ProductionState::generation( $episode );
		$lettering  = Lettering::build( $rawPanels, $source );
		RenderState::setLayout( $episodeId, $stateMode, $layoutOptions, $plan );
		RenderState::setLettering( $episodeId, $lettering );

		$rendered   = array();
		$stalePages = array();
		$usage      = array();
		$lastModel  = '';

		foreach ( $targets as $no ) {
			$panel       = isset( $panels[ $no ] ) ? $panels[ $no ] : array();
			$panel['no'] = $no;
			$pageNo      = isset( $plan['panel_pages'][ $no ] ) ? (int) $plan['panel_pages'][ $no ] : 1;
			$pageData    = RenderOptions::findPage( $plan, $pageNo );
			if ( ! is_array( $pageData ) ) {
				$pageData = array(
					'page_no'       => $pageNo,
					'layout'        => $plan['layout'],
					'reading'       => $plan['reading'],
					'panel_numbers' => array( $no ),
				);
			}

			$prompt         = PromptBuilder::panel( $snapshot, $panel, $pageData, $sheets, $source );
			$gatewayOptions = self::gatewayOptions( $layoutOptions );
			// 登場人物の基準画像（image.reference）を参照画像として渡す（該当なし・無効時は元のまま）。
			$panelNames     = isset( $panel['characters'] ) && is_array( $panel['characters'] ) ? $panel['characters'] : array();
			$gatewayOptions = ReferenceImages::attach( $gatewayOptions, $sheets, $panelNames );
			$referenceCount = isset( $gatewayOptions['files'] ) && is_array( $gatewayOptions['files'] ) ? count( $gatewayOptions['files'] ) : 0;
			$writer         = static function ( array $read ) use ( $work, $episodeId, $job, $generation, $prompt, $no, $pageNo, $plan, $referenceCount ) {
				return AssetWriter::saveImage(
					$read['bytes'],
					$read['ext'],
					$read,
					array(
						'work_id'    => (int) $work['id'],
						'asset_type' => 'artstudio_panel',
						'name'       => sprintf( 'episode-%d-panel-%d', $episodeId, $no ),
						'metadata'   => array(
							'episode_id'      => $episodeId,
							'job_id'          => (int) ( $job['id'] ?? 0 ),
							'generation'      => $generation,
							'panel_no'        => $no,
							'page_no'         => $pageNo,
							'layout'          => (string) $plan['layout'],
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
				$meta['rendered']  = array_keys( $rendered );
				return TaskResult::failure( self::TASK_ID, $code, $message, $meta );
			}

			$image = is_array( $result->data ) ? $result->data : array();
			if ( empty( $image['asset_id'] ) || empty( $image['storage_key'] ) ) {
				return self::deny( $episodeId, 'image_result_invalid', '作画結果を保存できませんでした。' );
			}
			$image['job_id']      = (int) ( $job['id'] ?? 0 );
			$image['panel_no']    = $no;
			$image['page_no']     = $pageNo;
			$image['generation']  = $generation;
			$image['prompt_hash'] = sha1( $prompt );
			$image['rendered_at'] = gmdate( 'Y-m-d H:i:s' );
			RenderState::setPanel( $episodeId, $no, $image );
			RenderState::addStalePages( $episodeId, array( $pageNo ) );
			RenderState::addPendingPanels( $episodeId, $pageNo, array( $no ) );
			$rendered[ $no ]       = (int) $image['asset_id'];
			$stalePages[ $pageNo ] = $pageNo;
			if ( ! empty( $result->meta['model'] ) ) {
				$lastModel = (string) $result->meta['model'];
			}
			if ( is_array( $result->usage ) ) {
				$usage = self::mergeUsage( $usage, $result->usage );
			}
		}

		RenderState::markUsed( $episodeId, array( 'mode' => $stateMode, 'layout' => $plan['layout'], 'used_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		RenderState::setLastRender(
			$episodeId,
			array(
				'job_id' => (int) ( $job['id'] ?? 0 ),
				'task'   => self::TASK_ID,
				'panels' => array_keys( $rendered ),
				'pages'  => array_values( $stalePages ),
			)
		);
		RenderState::completeStep(
			$episodeId,
			self::TASK_ID,
			array(
				'panels'     => array_keys( $rendered ),
				'pages'      => array_values( $stalePages ),
				'layout'     => $plan['layout'],
				'page_count' => $plan['page_count'],
			)
		);

		return TaskResult::success(
			self::TASK_ID,
			array(
				'panels'      => array_keys( $rendered ),
				'assets'      => $rendered,
				'pages'       => array_values( $stalePages ),
				'layout'      => $plan['layout'],
				'page_count'  => $plan['page_count'],
				'panel_total' => $panelTotal,
			),
			$usage,
			'' !== $lastModel ? array( 'model' => $lastModel ) : array()
		);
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
	 * 描画対象のコマ番号を決める。
	 *
	 * @param array $targetsOpt 対象指定（panel_no / panels / regenerate）。
	 * @param array $existing   既存のコマ状態。
	 * @param int   $panelTotal コマ総数。
	 * @return int[]
	 */
	private static function targets( array $targetsOpt, array $existing, int $panelTotal ): array {
		$explicit = null;
		if ( isset( $targetsOpt['panel_no'] ) && '' !== $targetsOpt['panel_no'] ) {
			$explicit = RenderOptions::intList( $targetsOpt['panel_no'] );
		} elseif ( isset( $targetsOpt['panels'] ) && '' !== $targetsOpt['panels'] ) {
			$explicit = RenderOptions::intList( $targetsOpt['panels'] );
		}
		if ( null !== $explicit ) {
			$list = array();
			foreach ( $explicit as $no ) {
				if ( $no >= 1 && $no <= $panelTotal ) {
					$list[] = $no;
				}
			}
			return $list;
		}
		$regenerate = ! empty( $targetsOpt['regenerate'] );
		$list       = array();
		for ( $no = 1; $no <= $panelTotal; $no++ ) {
			$panel = $existing[ (string) $no ] ?? $existing[ $no ] ?? null;
			$has   = is_array( $panel ) && ! empty( $panel['asset_id'] ) && ! empty( $panel['storage_key'] );
			if ( $regenerate || ! $has ) {
				$list[] = $no;
			}
		}
		return $list;
	}

	/**
	 * コマ画像生成のオプションを組み立てる（寸法指定が有効なら panelDimensions を使う）。
	 *
	 * @param array $layoutOptions レイアウト指定。
	 * @return array
	 */
	private static function gatewayOptions( array $layoutOptions ): array {
		$layout  = isset( $layoutOptions['layout'] ) ? (string) $layoutOptions['layout'] : '';
		$options = array( 'aspect_ratio' => PageLayout::panelAspectRatio( $layout ) );
		if ( Settings::areImageDimensionsEnabled() ) {
			$options['dimensions'] = PageLayout::panelDimensions( $layoutOptions );
		}
		return $options;
	}

	/**
	 * 利用量の集計を加算する。
	 *
	 * @param array $base 集計。
	 * @param array $add  追加分。
	 * @return array
	 */
	private static function mergeUsage( array $base, array $add ): array {
		foreach ( $add as $key => $value ) {
			if ( is_numeric( $value ) ) {
				$base[ $key ] = ( isset( $base[ $key ] ) && is_numeric( $base[ $key ] ) ? (float) $base[ $key ] : 0.0 ) + (float) $value;
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}
}

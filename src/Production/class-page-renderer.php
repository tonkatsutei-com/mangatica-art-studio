<?php
/**
 * ページ単位作画（方式 B・ハイブリッドのベース）の工程。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Character\CharacterSheet;
use Mangatica\ArtStudio\Layout\PageLayout;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\ArtStudio\System\Settings as ArtStudioSettings;
use Mangatica\Core\Settings;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;
use Mangatica\Task\TaskResult;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ページごとに 1 枚の画像を生成する（EXT-A01 方式 B）。
 *
 * - `mode=page`（既定）: ページ一括作画。生成したページ画像をページ素材として保存する。
 * - `mode=hybrid`: ハイブリッド作画（方式 D）のベース画像を作る。後から `artstudio.render.panel` で
 *   指定コマだけを再生成し、`artstudio.compose.page` がベース画像の上へそのコマだけを上書きする。
 * - 明示指定（pages / page_no）で一部のページだけを再生成できる。指定しない場合は未作画のページ
 *   （page モードはページ一括作画が未実施のページ、hybrid モードはベース未作画のページ）が対象。
 * - `regenerate=true` で全ページを強制的に再生成する。
 */
final class PageRenderer {

	/**
	 * タスク ID（版 2: 骨格から実作画へ）。
	 */
	public const TASK_ID = 'artstudio.render.page';

	/**
	 * ページ作画工程のハンドラ。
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
		$panels = RenderOptions::normalizePanels( $rawPanels );

		$source        = array_merge( ProductionState::options( $episode ), is_array( $input ) ? $input : array() );
		$layoutOptions = RenderOptions::layoutOptions( $source );
		$targetsOpt    = RenderOptions::targetOptions( $source );
		$mode          = isset( $source['mode'] ) && 'hybrid' === strtolower( (string) $source['mode'] ) ? 'hybrid' : 'page';

		$plan = PageLayout::plan( count( $panels ), $layoutOptions );
		if ( is_wp_error( $plan ) ) {
			return self::deny( $episodeId, $plan->get_error_code(), $plan->get_error_message() );
		}

		$state   = RenderState::get( $episodeId );
		$targets = self::targetPages( $targetsOpt, $state, $plan, $mode );
		if ( is_wp_error( $targets ) ) {
			return self::deny( $episodeId, $targets->get_error_code(), $targets->get_error_message() );
		}
		if ( empty( $targets ) ) {
			RenderState::setLayout( $episodeId, $mode, $layoutOptions, $plan );
			RenderState::setLettering( $episodeId, Lettering::build( $rawPanels, $source ) );
			RenderState::completeStep( $episodeId, self::TASK_ID, array( 'pages' => array(), 'skipped' => true, 'mode' => $mode, 'layout' => $plan['layout'], 'page_count' => $plan['page_count'] ) );
			return TaskResult::success(
				self::TASK_ID,
				array(
					'pages'      => array(),
					'skipped'    => true,
					'mode'       => $mode,
					'layout'     => $plan['layout'],
					'page_count' => $plan['page_count'],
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
		RenderState::setLayout( $episodeId, $mode, $layoutOptions, $plan );
		RenderState::setLettering( $episodeId, $lettering );

		$rendered  = array();
		$usage     = array();
		$lastModel = '';
		$baseMode  = ( 'hybrid' === $mode ) ? 'hybrid_base' : 'page_direct';

		foreach ( $targets as $pageNo ) {
			$pageData = RenderOptions::findPage( $plan, $pageNo );
			if ( ! is_array( $pageData ) ) {
				continue;
			}
			$prompt         = PromptBuilder::page( $snapshot, $pageData, $panels, $sheets, $source );
			$gatewayOptions = self::gatewayOptions( $layoutOptions, (string) $plan['layout'] );
			$panelNumbers   = isset( $pageData['panel_numbers'] ) && is_array( $pageData['panel_numbers'] ) ? array_map( 'intval', $pageData['panel_numbers'] ) : array();
			// ページに登場する人物の基準画像（image.reference）を参照画像として渡す（該当なし・無効時は元のまま）。
			$referenceNames = ReferenceImages::namesInPanels( $panels, $panelNumbers );
			$gatewayOptions = ReferenceImages::attach( $gatewayOptions, $sheets, $referenceNames );
			$referenceCount = isset( $gatewayOptions['files'] ) && is_array( $gatewayOptions['files'] ) ? count( $gatewayOptions['files'] ) : 0;
			$writer         = static function ( array $read ) use ( $work, $episodeId, $job, $generation, $prompt, $pageNo, $plan, $panelNumbers, $baseMode, $referenceCount ) {
				return AssetWriter::saveImage(
					$read['bytes'],
					$read['ext'],
					$read,
					array(
						'work_id'    => (int) $work['id'],
						'asset_type' => 'artstudio_page',
						'name'       => sprintf( 'episode-%d-page-%d', $episodeId, $pageNo ),
						'metadata'   => array(
							'episode_id'      => $episodeId,
							'job_id'          => (int) ( $job['id'] ?? 0 ),
							'generation'      => $generation,
							'page_no'         => $pageNo,
							'layout'          => (string) $plan['layout'],
							'reading'         => (string) $plan['reading'],
							'render_mode'     => $baseMode,
							'panel_numbers'   => $panelNumbers,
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

			$base = is_array( $result->data ) ? $result->data : array();
			if ( empty( $base['asset_id'] ) || empty( $base['storage_key'] ) ) {
				return self::deny( $episodeId, 'image_result_invalid', '作画結果を保存できませんでした。' );
			}
			$final = self::finalizePage( $work, $job, $episodeId, $pageNo, $pageData, $plan, $base, $lettering, $generation, $mode );
			if ( is_wp_error( $final ) ) {
				return self::deny( $episodeId, $final->get_error_code(), $final->get_error_message() );
			}
			$pageState = array_merge(
				array(
					'page_no'         => $pageNo,
					'mode'            => $mode,
					'layout'          => (string) $plan['layout'],
					'reading'         => (string) $plan['reading'],
					'panel_numbers'   => $panelNumbers,
					'panel_asset_ids' => array(),
					'overlay_panels'  => array(),
					'generation'      => $generation,
					'job_id'          => (int) ( $job['id'] ?? 0 ),
					'rendered_at'     => gmdate( 'Y-m-d H:i:s' ),
				),
				$final
			);
			RenderState::setPage( $episodeId, $pageNo, $pageState );
			$rendered[ $pageNo ] = (int) $final['asset_id'];
			if ( ! empty( $result->meta['model'] ) ) {
				$lastModel = (string) $result->meta['model'];
			}
			if ( is_array( $result->usage ) ) {
				$usage = self::mergeUsage( $usage, $result->usage );
			}
		}

		RenderState::markUsed( $episodeId, array( 'mode' => $mode, 'layout' => $plan['layout'], 'used_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		RenderState::setLastRender(
			$episodeId,
			array(
				'job_id' => (int) ( $job['id'] ?? 0 ),
				'task'   => self::TASK_ID,
				'panels' => array(),
				'pages'  => array_keys( $rendered ),
			)
		);
		RenderState::completeStep(
			$episodeId,
			self::TASK_ID,
			array(
				'pages'      => array_keys( $rendered ),
				'mode'       => $mode,
				'layout'     => $plan['layout'],
				'page_count' => $plan['page_count'],
			)
		);

		return TaskResult::success(
			self::TASK_ID,
			array(
				'pages'      => array_keys( $rendered ),
				'assets'     => $rendered,
				'mode'       => $mode,
				'layout'     => $plan['layout'],
				'page_count' => $plan['page_count'],
			),
			$usage,
			'' !== $lastModel ? array( 'model' => $lastModel ) : array()
		);
	}

	/**
	 * ベース画像に文字を合成し、ページの最終状態を組み立てる。
	 *
	 * フォントが未設定（または文字なし）の場合はベース画像をそのまま最終画像とする。
	 * フォントが設定され文字を描画できた場合だけ、文字入りの最終画像を新しい素材として保存する
	 * （ベース画像はハイブリッド合成のために保持する）。
	 *
	 * @param array  $work       作品行。
	 * @param array  $job        ジョブ行。
	 * @param int    $episodeId  エピソード ID。
	 * @param int    $pageNo     ページ番号。
	 * @param array  $pageData   ページ配置。
	 * @param array  $plan       計画。
	 * @param array  $base       ベース画像の保存結果。
	 * @param array  $lettering  文字データ。
	 * @param int    $generation 世代。
	 * @param string $mode       page / hybrid。
	 * @return array|\WP_Error
	 */
	private static function finalizePage( array $work, array $job, int $episodeId, int $pageNo, array $pageData, array $plan, array $base, array $lettering, int $generation, string $mode ) {
		$baseMode   = ( 'hybrid' === $mode ) ? 'hybrid_base' : 'page_direct';
		$finalMode  = $baseMode;
		$letter     = self::letteringPreview( $pageData, $lettering );
		$asset      = array(
			'asset_id'    => (int) $base['asset_id'],
			'storage_key' => (string) $base['storage_key'],
			'mime'        => (string) ( $base['mime'] ?? 'image/png' ),
			'width'       => (int) ( $base['width'] ?? 0 ),
			'height'      => (int) ( $base['height'] ?? 0 ),
			'bytes'       => (int) ( $base['bytes'] ?? 0 ),
		);

		if ( Lettering::STATUS_APPLIED === self::shouldApplyLettering( $letter ) ) {
			$loaded = ImageCanvas::load( $asset['storage_key'] );
			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}
			$rects = ImageCanvas::pixelRects( $pageData, (int) $loaded['width'], (int) $loaded['height'] );
			$drawn = Lettering::apply( $loaded['image'], $pageData, $lettering, $rects );
			$bytes = ImageCanvas::pngBytes( $loaded['image'] );
			$w     = (int) $loaded['width'];
			$h     = (int) $loaded['height'];
			ImageCanvas::destroy( $loaded['image'] );
			if ( '' !== $bytes ) {
				$letter = $drawn;
				if ( ! empty( $drawn['applied'] ) ) {
					$saved = AssetWriter::saveImage(
						$bytes,
						'png',
						array(
							'mime'   => 'image/png',
							'width'  => $w,
							'height' => $h,
							'bytes'  => strlen( $bytes ),
						),
						array(
							'work_id'    => (int) $work['id'],
							'asset_type' => 'artstudio_page',
							'name'       => sprintf( 'episode-%d-page-%d-lettered', $episodeId, $pageNo ),
							'metadata'   => array(
								'episode_id'      => $episodeId,
								'job_id'          => (int) ( $job['id'] ?? 0 ),
								'generation'      => $generation,
								'page_no'         => $pageNo,
								'layout'          => (string) $plan['layout'],
								'reading'         => (string) $plan['reading'],
								'render_mode'     => $baseMode . '_lettered',
								'source_asset_id' => $asset['asset_id'],
								'lettering'       => $drawn,
							),
							'source'     => 'compose',
						)
					);
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
					$finalMode            = $baseMode . '_lettered';
					$asset['asset_id']    = (int) $saved['asset_id'];
					$asset['storage_key'] = (string) $saved['storage_key'];
					$asset['mime']        = 'image/png';
					$asset['bytes']       = strlen( $bytes );
				}
			} else {
				$letter['status'] = Lettering::STATUS_FONT_FAILED;
			}
		}

		return array_merge(
			$asset,
			array(
				'render_mode'      => $finalMode,
				'base_asset_id'    => (int) $base['asset_id'],
				'base_storage_key' => (string) $base['storage_key'],
				'lettering'        => $letter,
				'generated_at'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * 文字合成の事前判定（文字なし・フォント未設定・合成可能）を行う。
	 *
	 * @param array $pageData  ページ配置。
	 * @param array $lettering 文字データ。
	 * @return array{applied:bool,status:string,bubbles:int,texts:int,direction:string}
	 */
	private static function letteringPreview( array $pageData, array $lettering ): array {
		$direction = isset( $lettering['direction'] ) ? (string) $lettering['direction'] : Lettering::DIRECTION_VERTICAL;
		$entries   = isset( $lettering['panels'] ) && is_array( $lettering['panels'] ) ? $lettering['panels'] : array();
		$items     = isset( $pageData['panel_numbers'] ) && is_array( $pageData['panel_numbers'] ) ? array_map( 'intval', $pageData['panel_numbers'] ) : array();
		$texts     = 0;
		foreach ( $items as $panelNo ) {
			$entry = $entries[ (string) $panelNo ] ?? $entries[ $panelNo ] ?? null;
			if ( is_array( $entry ) && '' !== trim( (string) ( $entry['text'] ?? '' ) ) ) {
				++$texts;
			}
		}
		$base = array(
			'applied'   => false,
			'status'    => Lettering::STATUS_NO_TEXT,
			'bubbles'   => 0,
			'texts'     => $texts,
			'direction' => $direction,
		);
		if ( 0 === $texts ) {
			return $base;
		}
		if ( ! ArtStudioSettings::isLetteringEnabled() ) {
			$base['status'] = Lettering::STATUS_DISABLED;
			return $base;
		}
		if ( '' === Lettering::fontPath() ) {
			$base['status'] = Lettering::STATUS_FONT_MISSING;
			return $base;
		}
		if ( ! function_exists( 'imagettftext' ) || ! function_exists( 'imagettfbbox' ) ) {
			$base['status'] = Lettering::STATUS_FONT_FAILED;
			return $base;
		}
		// 描画可能。実際の描画結果で上書きする前提の状態を返す。
		$base['status'] = Lettering::STATUS_APPLIED;
		return $base;
	}

	/**
	 * 文字合成を実行すべきか（フォント設定済み・文字あり）。
	 *
	 * @param array $letteringPreview 事前判定の結果。
	 * @return string
	 */
	private static function shouldApplyLettering( array $letteringPreview ): string {
		return isset( $letteringPreview['status'] ) ? (string) $letteringPreview['status'] : '';
	}

	/**
	 * 対象ページ番号を決める。
	 *
	 * @param array  $targetsOpt 対象指定（pages / page_no / regenerate）。
	 * @param array  $state      状態。
	 * @param array  $plan       計画。
	 * @param string $mode       page / hybrid。
	 * @return int[]|\WP_Error
	 */
	private static function targetPages( array $targetsOpt, array $state, array $plan, string $mode ) {
		$pageCount = (int) $plan['page_count'];
		$explicit  = null;
		if ( isset( $targetsOpt['pages'] ) && '' !== $targetsOpt['pages'] ) {
			$explicit = RenderOptions::intList( $targetsOpt['pages'] );
		} elseif ( isset( $targetsOpt['page_no'] ) && '' !== $targetsOpt['page_no'] ) {
			$explicit = RenderOptions::intList( $targetsOpt['page_no'] );
		}
		if ( null !== $explicit ) {
			$list = array();
			foreach ( $explicit as $no ) {
				if ( $no >= 1 && $no <= $pageCount ) {
					$list[] = $no;
				}
			}
			if ( empty( $list ) ) {
				return new \WP_Error( 'invalid_page_no', '対象のページ番号が不正です。' );
			}
			return $list;
		}
		$regenerate = ! empty( $targetsOpt['regenerate'] );
		$list       = array();
		$pages      = isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array();
		foreach ( $pages as $page ) {
			$no  = (int) ( $page['page_no'] ?? 0 );
			$row = isset( $state['pages'][ $no ] ) && is_array( $state['pages'][ $no ] ) ? $state['pages'][ $no ] : null;
			if ( $regenerate ) {
				$list[] = $no;
				continue;
			}
			if ( 'hybrid' === $mode ) {
				if ( null === $row || empty( $row['base_storage_key'] ) ) {
					$list[] = $no;
				}
				continue;
			}
			$renderMode = is_array( $row ) ? (string) ( $row['render_mode'] ?? '' ) : '';
			if ( null === $row || empty( $row['asset_id'] ) || ! in_array( $renderMode, array( 'page_direct', 'page_direct_lettered' ), true ) ) {
				$list[] = $no;
			}
		}
		return $list;
	}

	/**
	 * ページ画像生成のオプションを組み立てる。
	 *
	 * @param array  $layoutOptions レイアウト指定。
	 * @param string $layout        確定レイアウト。
	 * @return array
	 */
	private static function gatewayOptions( array $layoutOptions, string $layout ): array {
		$options = array( 'aspect_ratio' => PageLayout::aspectRatio( $layout, $layoutOptions ) );
		if ( Settings::areImageDimensionsEnabled() ) {
			$options['dimensions'] = PageLayout::dimensions( $layout, $layoutOptions );
		}
		return $options;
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

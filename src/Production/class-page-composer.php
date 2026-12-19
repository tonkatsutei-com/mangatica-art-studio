<?php
/**
 * ページ合成（コマ合成・ハイブリッド上書き・文字合成）の工程。
 *
 * @package Mangatica\ArtStudio
 */

namespace Mangatica\ArtStudio\Production;

use Mangatica\ArtStudio\Layout\LayoutOverrides;
use Mangatica\ArtStudio\Layout\PageLayout;
use Mangatica\ArtStudio\License\Capabilities;
use Mangatica\Core\Settings;
use Mangatica\Episode\EpisodeRepository;
use Mangatica\Production\ProductionState;
use Mangatica\Storage\PrivateStorage;
use Mangatica\Task\TaskResult;
use Mangatica\Work\WorkRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * コマ画像をページへ合成する（EXT-A01 方式 C・EXT-A05 ページ合成／部分修正・ハイブリッド）。
 *
 * - ベース画像（`artstudio.render.page` のハイブリッド作画）がある場合は、その上に作画済みコマだけを上書きする（方式 D）。
 * - ベース画像がない場合は、ページの全コマが作画済みであることを確認してから GD で 1 ページへ合成する（方式 C）。
 * - セリフは Lettering で独立管理し、フォントが設定されている場合だけ吹き出しへ描画する。
 * - 再合成の対象は、①明示指定（pages / page_no）②`pages_stale`（コマ再生成で更新されたページ）③未合成ページ の順で決める。
 *   合成したページだけを更新し、他のページの画像は保持する。
 */
final class PageComposer {

	/**
	 * タスク ID。
	 */
	public const TASK_ID = 'artstudio.compose.page';

	/**
	 * ページ合成工程のハンドラ。
	 *
	 * @param array $job   ジョブ行。
	 * @param array $input 入力データ（pages / page_no / layout 等）。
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
		$panels    = RenderOptions::normalizePanels( $rawPanels );
		$state     = RenderState::get( $episodeId );
		$overrides = isset( $state['overrides'] ) && is_array( $state['overrides'] ) ? LayoutOverrides::normalize( $state['overrides'] ) : array(
			'panels'    => array(),
			'lettering' => array(),
		);
		$source    = array_merge( ProductionState::options( $episode ), is_array( $input ) ? $input : array() );

		$inputLayout   = RenderOptions::layoutOptions( $source );
		$layoutOptions = ! empty( $state['layout_options'] ) ? $state['layout_options'] : $inputLayout;
		if ( ! empty( $inputLayout ) && ! empty( $state['layout_options'] ) ) {
			$layoutOptions = array_merge( $state['layout_options'], $inputLayout );
		}

		$plan = null;
		if ( empty( $inputLayout ) && ! empty( $state['plan'] ) && is_array( $state['plan'] ) && (int) ( $state['plan']['panel_total'] ?? 0 ) === count( $panels ) ) {
			$plan = $state['plan'];
		} else {
			$plan = PageLayout::plan( count( $panels ), $layoutOptions );
		}
		if ( is_wp_error( $plan ) ) {
			return self::deny( $episodeId, $plan->get_error_code(), $plan->get_error_message() );
		}
		// 視覚的編集の上書き（コマの位置・大きさ）を計画へ重ねる（既定レイアウトは plan に保持）。
		$plan = LayoutOverrides::applyToPlan( $plan, $overrides );

		$pageCount = (int) $plan['page_count'];
		$targets   = self::targetPages( $source, $state, $plan, $pageCount );
		if ( is_wp_error( $targets ) ) {
			return self::deny( $episodeId, $targets->get_error_code(), $targets->get_error_message() );
		}
		if ( empty( $targets ) ) {
			RenderState::completeStep( $episodeId, self::TASK_ID, array( 'pages' => array(), 'skipped' => true, 'layout' => $plan['layout'] ) );
			return TaskResult::success( self::TASK_ID, array( 'pages' => array(), 'skipped' => true, 'layout' => $plan['layout'] ) );
		}
		if ( ! self::gdAvailable() ) {
			return self::deny( $episodeId, 'gd_unavailable', 'GD 拡張が利用できないためページを合成できません。' );
		}

		$lettering = ! empty( $state['lettering'] ) && is_array( $state['lettering'] ) ? $state['lettering'] : Lettering::build( $rawPanels, $source );
		RenderState::setLettering( $episodeId, $lettering );
		$generation      = ProductionState::generation( $episode );
		$composed        = array();
		$forceOverlay    = ( isset( $source['pages'] ) && '' !== $source['pages'] ) || ( isset( $source['page_no'] ) && '' !== $source['page_no'] );

		foreach ( $targets as $pageNo ) {
			$pageData = RenderOptions::findPage( $plan, $pageNo );
			if ( ! is_array( $pageData ) ) {
				continue;
			}
			$state  = RenderState::get( $episodeId );
			$result = self::composePage( $work, $job, $episodeId, $pageData, $plan, $layoutOptions, $state, $lettering, $generation, $forceOverlay, $overrides );
			if ( is_wp_error( $result ) ) {
				RenderState::failStep( $episodeId, self::TASK_ID, $result->get_error_code(), $result->get_error_message() );
				return TaskResult::failure(
					self::TASK_ID,
					$result->get_error_code(),
					$result->get_error_message(),
					array(
						'retryable' => false,
						'pages'     => array_keys( $composed ),
					)
				);
			}
			RenderState::setPage( $episodeId, $pageNo, $result );
			RenderState::clearStalePages( $episodeId, array( $pageNo ) );
			RenderState::clearPendingPanels( $episodeId, array( $pageNo ) );
			$composed[ $pageNo ] = (int) $result['asset_id'];
		}

		$mode = 'hybrid' === (string) ( $state['mode'] ?? '' ) ? 'hybrid' : 'panel';
		RenderState::markUsed( $episodeId, array( 'mode' => $mode, 'layout' => $plan['layout'], 'used_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		RenderState::completeStep(
			$episodeId,
			self::TASK_ID,
			array(
				'pages'     => array_keys( $composed ),
				'layout'    => $plan['layout'],
				'page_count' => $pageCount,
			)
		);
		return TaskResult::success(
			self::TASK_ID,
			array(
				'pages'      => array_keys( $composed ),
				'assets'     => $composed,
				'layout'     => $plan['layout'],
				'page_count' => $pageCount,
			)
		);
	}

	/**
	 * 1 ページを合成する（ベース画像があればハイブリッド、なければコマ合成）。
	 *
	 * @param array  $work          作品行。
	 * @param array  $job           ジョブ行。
	 * @param int    $episodeId     エピソード ID。
	 * @param array  $pageData      ページ配置。
	 * @param array  $plan          計画。
	 * @param array  $layoutOptions レイアウト指定。
	 * @param array  $state         Art Studio 状態。
	 * @param array  $lettering     文字データ。
	 * @param int    $generation    世代。
	 * @param bool   $forceOverlay  明示指定時は待機コマがなくても全コマを上書きする。
	 * @param array  $overrides     視覚的編集の上書き（吹き出し位置）。
	 * @return array|\WP_Error 保存したページ状態。
	 */
	private static function composePage( array $work, array $job, int $episodeId, array $pageData, array $plan, array $layoutOptions, array $state, array $lettering, int $generation, bool $forceOverlay = false, array $overrides = array() ) {
		$pageNo     = (int) $pageData['page_no'];
		$pageState  = isset( $state['pages'][ $pageNo ] ) && is_array( $state['pages'][ $pageNo ] ) ? $state['pages'][ $pageNo ] : array();
		$panelNos   = isset( $pageData['panel_numbers'] ) && is_array( $pageData['panel_numbers'] ) ? array_map( 'intval', $pageData['panel_numbers'] ) : array();
		$panelState = isset( $state['panels'] ) && is_array( $state['panels'] ) ? $state['panels'] : array();

		$panels = array();
		foreach ( $panelNos as $no ) {
			$entry = $panelState[ (string) $no ] ?? $panelState[ $no ] ?? null;
			if ( is_array( $entry ) && ! empty( $entry['asset_id'] ) && ! empty( $entry['storage_key'] ) && null !== PrivateStorage::pathForKey( (string) $entry['storage_key'] ) ) {
				$panels[ $no ] = array(
					'asset_id'    => (int) $entry['asset_id'],
					'storage_key' => (string) $entry['storage_key'],
				);
			}
		}

		$baseKey = isset( $pageState['base_storage_key'] ) ? (string) $pageState['base_storage_key'] : '';
		$baseId  = isset( $pageState['base_asset_id'] ) ? (int) $pageState['base_asset_id'] : 0;

		if ( '' !== $baseKey && null !== PrivateStorage::pathForKey( $baseKey ) ) {
			if ( empty( $panels ) ) {
				return new \WP_Error( 'panel_missing', '上書きするコマ画像がありません。' );
			}
			$pending    = isset( $state['pending_panels'][ $pageNo ] ) && is_array( $state['pending_panels'][ $pageNo ] ) ? array_map( 'intval', $state['pending_panels'][ $pageNo ] ) : array();
			$overlayNos = array_values( array_intersect( $pending, array_keys( $panels ) ) );
			if ( empty( $overlayNos ) && $forceOverlay ) {
				$overlayNos = array_keys( $panels );
			}
			if ( empty( $overlayNos ) ) {
				return new \WP_Error( 'panel_missing', '上書きするコマ画像がありません。' );
			}
			return self::composeHybrid( $work, $job, $episodeId, $pageNo, $pageData, $plan, $state, $lettering, $generation, $pageState, $panels, $overlayNos, $baseKey, $baseId, $overrides );
		}

		$missing = array();
		foreach ( $panelNos as $no ) {
			if ( ! isset( $panels[ $no ] ) ) {
				$missing[] = (string) $no;
			}
		}
		if ( ! empty( $missing ) ) {
			return new \WP_Error( 'panel_missing', sprintf( '未作画のコマがあります: %s', implode( '、', $missing ) ) );
		}
		return self::composePanelPage( $work, $job, $episodeId, $pageNo, $pageData, $plan, $layoutOptions, $lettering, $generation, $panels, $overrides );
	}

	/**
	 * ハイブリッド合成: ベース画像の上に作画済みコマだけを上書きする（方式 D）。
	 *
	 * @param array  $work         作品行。
	 * @param array  $job          ジョブ行。
	 * @param int    $episodeId    エピソード ID。
	 * @param int    $pageNo       ページ番号。
	 * @param array  $pageData     ページ配置。
	 * @param array  $plan         計画。
	 * @param array  $state        状態。
	 * @param array  $lettering    文字データ。
	 * @param int    $generation   世代。
	 * @param array  $pageState    既存のページ状態。
	 * @param array  $panels       利用可能なコマ（panel_no => asset_id / storage_key）。
	 * @param int[]  $overlayNos   上書きするコマ番号。
	 * @param string $baseKey      ベース画像のキー。
	 * @param int    $baseId       ベース画像の素材 ID。
	 * @param array  $overrides    視覚的編集の上書き（吹き出し位置）。
	 * @return array|\WP_Error
	 */
	private static function composeHybrid( array $work, array $job, int $episodeId, int $pageNo, array $pageData, array $plan, array $state, array $lettering, int $generation, array $pageState, array $panels, array $overlayNos, string $baseKey, int $baseId, array $overrides = array() ) {
		$base = ImageCanvas::load( $baseKey );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$canvas = $base['image'];
		$width  = (int) $base['width'];
		$height = (int) $base['height'];
		$rects  = ImageCanvas::pixelRects( $pageData, $width, $height );

		foreach ( $overlayNos as $no ) {
			if ( ! isset( $panels[ $no ], $rects[ $no ] ) ) {
				continue;
			}
			$panel  = $panels[ $no ];
			$loaded = ImageCanvas::load( $panel['storage_key'] );
			if ( is_wp_error( $loaded ) ) {
				ImageCanvas::destroy( $canvas );
				return $loaded;
			}
			ImageCanvas::drawCover( $canvas, $loaded['image'], $loaded['width'], $loaded['height'], $rects[ $no ] );
			ImageCanvas::drawBorder( $canvas, $rects[ $no ] );
			ImageCanvas::destroy( $loaded['image'] );
		}
		$letter = Lettering::apply( $canvas, $pageData, $lettering, $rects, $overrides );
		$bytes  = ImageCanvas::pngBytes( $canvas );
		ImageCanvas::destroy( $canvas );
		if ( '' === $bytes ) {
			return new \WP_Error( 'compose_failed', 'ページ画像を生成できませんでした。' );
		}

		$panelIds = array();
		foreach ( $panels as $no => $panel ) {
			$panelIds[ (string) $no ] = $panel['asset_id'];
		}
		$saved = AssetWriter::saveImage(
			$bytes,
			'png',
			array(
				'mime'   => 'image/png',
				'width'  => $width,
				'height' => $height,
				'bytes'  => strlen( $bytes ),
			),
			array(
				'work_id'    => (int) $work['id'],
				'asset_type' => 'artstudio_page',
				'name'       => sprintf( 'episode-%d-page-%d', $episodeId, $pageNo ),
				'metadata'   => array(
					'episode_id'       => $episodeId,
					'job_id'           => (int) ( $job['id'] ?? 0 ),
					'generation'       => $generation,
					'page_no'          => $pageNo,
					'layout'           => (string) $plan['layout'],
					'reading'          => (string) $plan['reading'],
					'render_mode'      => 'hybrid_composed',
					'base_asset_id'    => $baseId,
					'base_storage_key' => $baseKey,
					'overlay_panels'   => array_values( $overlayNos ),
					'panel_asset_ids'  => $panelIds,
					'lettering'        => $letter,
					'prompt_hash'      => sha1( wp_json_encode( array( $baseId, $panelIds, $plan['layout'], $width, $height ) ) ),
				),
				'source'     => 'compose',
			)
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array_merge(
			$pageState,
			array(
				'page_no'          => $pageNo,
				'mode'             => 'hybrid',
				'render_mode'      => 'hybrid_composed',
				'asset_id'         => (int) $saved['asset_id'],
				'storage_key'      => (string) $saved['storage_key'],
				'mime'             => 'image/png',
				'width'            => $width,
				'height'           => $height,
				'bytes'            => strlen( $bytes ),
				'layout'           => (string) $plan['layout'],
				'reading'          => (string) $plan['reading'],
				'base_asset_id'    => $baseId,
				'base_storage_key' => $baseKey,
				'overlay_panels'   => array_values( $overlayNos ),
				'panel_asset_ids'  => $panelIds,
				'lettering'        => $letter,
				'composed_at'      => gmdate( 'Y-m-d H:i:s' ),
				'generation'       => $generation,
				'job_id'           => (int) ( $job['id'] ?? 0 ),
			)
		);
	}

	/**
	 * コマ合成（方式 C）: 全コマを GD で 1 ページへ合成する。
	 *
	 * @param array  $work          作品行。
	 * @param array  $job           ジョブ行。
	 * @param int    $episodeId     エピソード ID。
	 * @param int    $pageNo        ページ番号。
	 * @param array  $pageData      ページ配置。
	 * @param array  $plan          計画。
	 * @param array  $layoutOptions レイアウト指定。
	 * @param array  $lettering     文字データ。
	 * @param int    $generation    世代。
	 * @param array  $panels        コマ（panel_no => asset_id / storage_key）。
	 * @param array  $overrides     視覚的編集の上書き（吹き出し位置）。
	 * @return array|\WP_Error
	 */
	private static function composePanelPage( array $work, array $job, int $episodeId, int $pageNo, array $pageData, array $plan, array $layoutOptions, array $lettering, int $generation, array $panels, array $overrides = array() ) {
		$dimensions = PageLayout::dimensions( (string) $plan['layout'], $layoutOptions );
		$width      = (int) $dimensions['width'];
		$height     = (int) $dimensions['height'];
		$canvas     = ImageCanvas::newCanvas( $width, $height );
		$rects      = ImageCanvas::pixelRects( $pageData, $width, $height );
		$panelNos   = isset( $pageData['panel_numbers'] ) && is_array( $pageData['panel_numbers'] ) ? array_map( 'intval', $pageData['panel_numbers'] ) : array();

		foreach ( $panelNos as $no ) {
			if ( ! isset( $panels[ $no ], $rects[ $no ] ) ) {
				continue;
			}
			$loaded = ImageCanvas::load( $panels[ $no ]['storage_key'] );
			if ( is_wp_error( $loaded ) ) {
				ImageCanvas::destroy( $canvas );
				return $loaded;
			}
			ImageCanvas::drawCover( $canvas, $loaded['image'], $loaded['width'], $loaded['height'], $rects[ $no ] );
			ImageCanvas::drawBorder( $canvas, $rects[ $no ] );
			ImageCanvas::destroy( $loaded['image'] );
		}
		$letter = Lettering::apply( $canvas, $pageData, $lettering, $rects, $overrides );
		$bytes  = ImageCanvas::pngBytes( $canvas );
		ImageCanvas::destroy( $canvas );
		if ( '' === $bytes ) {
			return new \WP_Error( 'compose_failed', 'ページ画像を生成できませんでした。' );
		}

		$panelIds = array();
		foreach ( $panelNos as $no ) {
			if ( isset( $panels[ $no ] ) ) {
				$panelIds[ (string) $no ] = $panels[ $no ]['asset_id'];
			}
		}
		$saved = AssetWriter::saveImage(
			$bytes,
			'png',
			array(
				'mime'   => 'image/png',
				'width'  => $width,
				'height' => $height,
				'bytes'  => strlen( $bytes ),
			),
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
					'render_mode'     => 'panel_composed',
					'panel_numbers'   => $panelNos,
					'panel_asset_ids' => $panelIds,
					'lettering'       => $letter,
					'prompt_hash'     => sha1( wp_json_encode( array( $panelIds, $plan['layout'], $width, $height ) ) ),
				),
				'source'     => 'compose',
			)
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'page_no'         => $pageNo,
			'mode'            => 'panel',
			'render_mode'     => 'panel_composed',
			'asset_id'        => (int) $saved['asset_id'],
			'storage_key'     => (string) $saved['storage_key'],
			'mime'            => 'image/png',
			'width'           => $width,
			'height'          => $height,
			'bytes'           => strlen( $bytes ),
			'layout'          => (string) $plan['layout'],
			'reading'         => (string) $plan['reading'],
			'panel_numbers'   => $panelNos,
			'panel_asset_ids' => $panelIds,
			'lettering'       => $letter,
			'composed_at'     => gmdate( 'Y-m-d H:i:s' ),
			'generation'      => $generation,
			'job_id'          => (int) ( $job['id'] ?? 0 ),
		);
	}

	/**
	 * 合成対象のページ番号を決める（明示指定 → pages_stale → 未合成ページ）。
	 *
	 * @param array $source    入力・オプション。
	 * @param array $state     Art Studio 状態。
	 * @param array $plan      計画。
	 * @param int   $pageCount ページ数。
	 * @return int[]|\WP_Error
	 */
	private static function targetPages( array $source, array $state, array $plan, int $pageCount ) {
		$explicit = null;
		if ( isset( $source['pages'] ) && '' !== $source['pages'] ) {
			$explicit = RenderOptions::intList( $source['pages'] );
		} elseif ( isset( $source['page_no'] ) && '' !== $source['page_no'] ) {
			$explicit = RenderOptions::intList( $source['page_no'] );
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
		$stale = isset( $state['pages_stale'] ) && is_array( $state['pages_stale'] ) ? array_map( 'intval', $state['pages_stale'] ) : array();
		$list  = array();
		foreach ( $stale as $no ) {
			if ( $no >= 1 && $no <= $pageCount ) {
				$list[] = $no;
			}
		}
		if ( ! empty( $list ) ) {
			return array_values( array_unique( $list ) );
		}
		$pages = isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array();
		foreach ( $pages as $page ) {
			$no  = (int) ( $page['page_no'] ?? 0 );
			$row = isset( $state['pages'][ $no ] ) && is_array( $state['pages'][ $no ] ) ? $state['pages'][ $no ] : null;
			if ( null === $row || empty( $row['asset_id'] ) ) {
				$list[] = $no;
			}
		}
		return $list;
	}

	/**
	 * GD がページ合成に必要な関数を備えているか。
	 *
	 * @return bool
	 */
	private static function gdAvailable(): bool {
		foreach ( array( 'imagecreatetruecolor', 'imagecopyresampled', 'imagecreatefromstring', 'imagepng', 'imagefilledellipse', 'imageellipse' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}
		return true;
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
